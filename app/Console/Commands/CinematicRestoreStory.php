<?php

namespace App\Console\Commands;

use App\Models\Cinematic\CinematicRevision;
use App\Models\Cinematic\CinematicScene;
use App\Models\Cinematic\CinematicStage;
use App\Models\Cinematic\CinematicStory;
use App\Services\Cinematic\CinematicException;
use App\Services\Cinematic\Demo\Stage1DemoInstaller;
use App\Services\Cinematic\Demo\Stage2ContentInstaller;
use App\Services\Cinematic\Demo\StageAddonInstaller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * PLM-5 - استعادة آمنة لقصة «الصفحة التي لم تُكتب» (ياسمين) بمراحلها السبع بعد أي فقدان بيانات.
 *
 * حدود صارمة (مصمَّمة لتُشغَّل على بيانات حقيقية بأمان):
 *  - المعاينة هي الافتراضي: بلا --apply لا يُكتب شيء إطلاقًا. الأمر يفحص الجداول والقصة والمراحل الموجودة ويعرض خطة مرتّبة.
 *  - لا حذف إطلاقًا: لا migrate:fresh ولا db:wipe ولا reset/refresh ولا TRUNCATE؛ الاستعادة «إضافة الناقص فقط» عبر المثبّتات القائمة نفسها.
 *  - يتوقف عند أول تعارض (مرحلة موجودة جزئية أو مختلفة عن قالبها) بدل البناء فوق بيانات مختلفة، ولا يكمل ما بعده.
 *  - idempotent: المرحلة المطابقة لقالبها تُعلَّم already_applied وتُتخطّى؛ إعادة التشغيل بعد النجاح لا تغيّر شيئًا.
 *  - يحافظ على المسودات: يكتب في المسودة المفتوحة إن وُجدت، ولا ينشئ مسودة إلا بـ --create-draft الصريح، ولا يلمس المنشورة إطلاقًا.
 *  - لا ينشر ولا يربط وسائط ولا يمس الاقتصاد ولا تقدّم اللاعبين. الإنتاج يتطلب --yes-production.
 *  - قالب مرحلة لم يُسلَّم بعد (no_template) لا يمنع استعادة ما قبله؛ يُذكر صراحة وتُستكمل السلسلة عند تسليم ملفه.
 *  - كل مفتاح --link يجب أن يكون مفتاح ربط معلّقًا معرَّفًا في قالب متاح (حماية من الخطأ المطبعي)، وكل مرحلة تستلم مفاتيحها فقط.
 *  - إنشاء القصة من الصفر (المرحلة الأولى) متاح في بيئات local/testing فقط وللقصة الافتراضية حصرًا؛ في الإنتاج تُنشأ القصة
 *    من لوحة الإدارة ثم يُستكمل الباقي بهذا الأمر.
 */
class CinematicRestoreStory extends Command
{
    protected $signature = 'cinematic:restore-story
        {--apply : تنفيذ الاستعادة فعليًا (بدونه: معاينة فقط بلا أي كتابة)}
        {--create-draft : إنشاء مسودة جديدة إن لم توجد مسودة مفتوحة}
        {--story= : slug القصة المستهدفة (الافتراضي: unwritten-page)}
        {--link=* : ربط مفتاح معلّق بمشهد حقيقي، بصيغة pending_key=real_scene_key (يتكرر)}
        {--yes-production : تأكيد صريح للتشغيل في بيئة الإنتاج}';

    protected $description = 'PLM-5: استعادة قصة ياسمين بمراحلها السبع بأمان بعد فقدان بيانات: معاينة افتراضية، إضافة الناقص فقط، إيقاف عند أي تعارض، بلا حذف ولا نشر.';

    private const DEFAULT_SLUG = 'unwritten-page';

    private const TABLES = [
        'cinematic_stories', 'cinematic_revisions', 'cinematic_stages',
        'cinematic_chapters', 'cinematic_scenes', 'cinematic_scene_solutions',
    ];

    /** أرقام المراحل ⇒ [عنوانها، نوع مثبّتها] */
    private const STAGES = [
        1 => ['title' => 'الأولى: المكتبة الغامضة', 'kind' => 'demo'],
        2 => ['title' => 'الثانية: الصورة المفقودة', 'kind' => 'stage2'],
        3 => ['title' => 'الثالثة: الساعة المتوقفة', 'kind' => 'addon'],
        4 => ['title' => 'الرابعة: الأبواب الثلاثة', 'kind' => 'addon'],
        5 => ['title' => 'الخامسة: ساعة الظل', 'kind' => 'addon'],
        6 => ['title' => 'السادسة: الكتاب الذي يحمل اسمه', 'kind' => 'addon'],
        7 => ['title' => 'السابعة: الكشف الأخير', 'kind' => 'addon'],
    ];

    public function handle(
        Stage1DemoInstaller $stage1,
        Stage2ContentInstaller $stage2,
        StageAddonInstaller $addon,
    ): int {
        if (! (bool) config('cinematic_stories.enabled')) {
            $this->error('السلاسل السينمائية معطّلة (cinematic_stories.enabled).');

            return self::FAILURE;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("جدول {$table} غير موجود. نفّذ «php artisan migrate» أولًا (هذا الأمر لا يشغّل هجرات ولا يحذف شيئًا).");

                return self::FAILURE;
            }
        }

        $slug = (string) ($this->option('story') ?: self::DEFAULT_SLUG);
        $links = [];

        foreach ((array) $this->option('link') as $pair) {
            if (! is_string($pair) || substr_count($pair, '=') !== 1 || str_starts_with($pair, '=') || str_ends_with($pair, '=')) {
                $this->error("صيغة --link غير صالحة: «{$pair}». المطلوب pending_key=real_scene_key.");

                return self::FAILURE;
            }

            [$k, $v] = explode('=', $pair, 2);
            $links[trim($k)] = trim($v);
        }

        $story = CinematicStory::query()->where('slug', $slug)->first();
        $canCreateStory = app()->environment(Stage1DemoInstaller::ALLOWED_ENVIRONMENTS);

        // نسخة الفحص: المسودة المفتوحة إن وُجدت (هي وجهة الكتابة)، ثم المنشورة، ثم الأحدث.
        $inspect = null;

        if ($story !== null) {
            $inspect = CinematicRevision::query()->where('story_id', $story->id)->whereIn('status', CinematicRevision::EDITABLE)->orderByDesc('id')->first()
                ?? CinematicRevision::query()->where('story_id', $story->id)->where('status', CinematicRevision::STATUS_PUBLISHED)->first()
                ?? CinematicRevision::query()->where('story_id', $story->id)->orderByDesc('revision_number')->first();
        }

        // ── بناء خطة المراحل مرتّبة مع الإيقاف عند أول مانع ──
        $rows = [];
        $chainStopped = false;
        $stagePending = [];

        foreach (self::STAGES as $number => $meta) {
            $row = ['stage' => $number, 'title' => $meta['title'], 'status' => 'pending', 'note' => ''];

            if ($chainStopped) {
                $row['status'] = 'skipped';
                $row['note'] = 'متوقفة لأن مرحلة سابقة متعذّرة.';
                $rows[] = $row;

                continue;
            }

            $path = $this->definitionPath($number, $meta['kind']);

            if ($path === null || ! File::isFile($path)) {
                $row['status'] = 'no_template';
                $row['note'] = 'ملف القالب غير موجود بعد في database/demo/cinematic.';
                $rows[] = $row;
                $chainStopped = true;

                continue;
            }

            $definition = $this->definition($number, $meta['kind'], $path);

            if ($definition === null) {
                $row['status'] = 'no_template';
                $row['note'] = 'تعذّرت قراءة القالب (بنية غير صالحة).';
                $rows[] = $row;
                $chainStopped = true;

                continue;
            }

            $templateKeys = $this->templateSceneKeys($definition);
            $stageKey = (string) ($definition['stage']['stable_key'] ?? '');
            $stagePending[$number] = [];

            foreach ((array) ($definition['pending_links'] ?? []) as $pending) {
                if (is_string($pending['key'] ?? null) && $pending['key'] !== '') {
                    $stagePending[$number][] = $pending['key'];
                }
            }

            if ($story === null) {
                if ($number === 1) {
                    if (! $canCreateStory) {
                        $row['status'] = 'blocked';
                        $row['note'] = 'القصة غير موجودة وإنشاؤها من الصفر متاح في بيئات local/testing فقط. في الإنتاج: أنشئ القصة من لوحة الإدارة (الأحجيات ← السلاسل السينمائية) ثم أعد تشغيل هذا الأمر.';
                        $chainStopped = true;
                    } elseif ($slug !== self::DEFAULT_SLUG) {
                        // مثبّت المرحلة الأولى ينشئ قصة القالب الافتراضية حصرًا؛ لا ينشئ قصة بعنوان آخر نيابة عن المالك.
                        $row['status'] = 'blocked';
                        $row['note'] = 'القصة '.$slug.' غير موجودة؛ إنشاء قصة من الصفر متاح للقصة الافتراضية ('.self::DEFAULT_SLUG.') فقط.';
                        $chainStopped = true;
                    } else {
                        $row['status'] = 'planned';
                        $row['note'] = 'ستُنشأ القصة «'.$definition['story']['title'].'» مع هذه المرحلة كمسودة.';
                    }
                } else {
                    $row['status'] = 'planned';
                    $row['note'] = 'ستُضاف بعد إنشاء القصة وما قبلها.';
                }

                $rows[] = $row;

                continue;
            }

            if ($inspect === null) {
                $row['status'] = 'blocked';
                $row['note'] = 'القصة موجودة بلا أي نسخة؛ أنشئ مسودة من لوحة الإدارة أولًا.';
                $rows[] = $row;
                $chainStopped = true;

                continue;
            }

            $existing = CinematicStage::query()->where('revision_id', $inspect->id)->where('stable_key', $stageKey)->first();

            if ($existing !== null) {
                $have = CinematicScene::query()->where('revision_id', $inspect->id)->where('stage_id', $existing->id)->pluck('stable_key')->all();

                if (array_diff($templateKeys, $have) === [] && array_diff($have, $templateKeys) === []) {
                    $row['status'] = 'applied';
                    $row['note'] = 'موجودة ومطابقة للقالب؛ ستُتخطّى.';
                } else {
                    $row['status'] = 'conflict';
                    $row['note'] = 'موجودة لكن مشاهدها لا تطابق القالب (جزئية أو مُعدَّلة). لن يُغيَّر شيء — عالجها يدويًا من لوحة الإدارة ثم أعد التشغيل.';
                    $chainStopped = true;
                }
            } else {
                $clash = $templateKeys === [] ? [] : CinematicScene::query()->where('revision_id', $inspect->id)->whereIn('stable_key', $templateKeys)->pluck('stable_key')->all();

                if ($clash !== []) {
                    $row['status'] = 'conflict';
                    $row['note'] = 'مفاتيح مشاهدها موجودة خارجها: '.implode(', ', array_slice($clash, 0, 5)).(count($clash) > 5 ? '…' : '');
                    $chainStopped = true;
                } elseif ($number === 1) {
                    // حالة شاذة: القصة موجودة بلا مرحلتها الأولى، ومثبّت المرحلة الأولى لا يعمل إلا عند إنشاء القصة.
                    $row['status'] = 'conflict';
                    $row['note'] = 'القصة موجودة لكن مرحلتها الأولى غائبة؛ لن يُعاد بناء شيء فوق بيانات مختلفة — راجع القصة من لوحة الإدارة.';
                    $chainStopped = true;
                } else {
                    $row['status'] = 'planned';
                    $row['note'] = 'ستُضاف ('.count($templateKeys).' مشهدًا).';
                }
            }

            $rows[] = $row;
        }

        // كل مفتاح --link يجب أن يكون مفتاح ربط معلّقًا معرَّفًا في قالب مرحلة متاحة؛ الخطأ المطبعي يُرفض قبل أي كتابة.
        $knownPending = $stagePending === [] ? [] : array_merge(...array_values($stagePending));
        $unknownLinks = array_diff(array_keys($links), $knownPending);

        if ($unknownLinks !== []) {
            $this->error('مفاتيح --link غير معرَّفة في أي قالب متاح: '.implode(', ', $unknownLinks).'. المفاتيح المعرَّفة حاليًا: '.($knownPending === [] ? 'لا شيء' : implode(', ', $knownPending)).'.');

            return self::FAILURE;
        }

        // ── عرض الخطة ──
        $this->info($this->option('apply') ? 'وضع التطبيق الفعلي (--apply).' : 'معاينة فقط — لم ولن يُكتب شيء بلا --apply.');
        $this->line('القصة: '.$slug.' — '.($story !== null ? 'موجودة ('.$story->title.')' : 'غير موجودة'));

        if ($story !== null && $inspect !== null) {
            $this->line('نسخة الفحص: '.($inspect->isEditable() ? 'مسودة مفتوحة' : $inspect->status).' رقم '.$inspect->revision_number);
        }

        if ($story !== null && $inspect !== null && ! $inspect->isEditable()) {
            $this->line($this->option('create-draft')
                ? 'لا مسودة مفتوحة: عند التطبيق ستُنشأ مسودة من النسخة الحالية (--create-draft).'
                : 'لا مسودة مفتوحة: التطبيق سيتوقف ما لم تمرّر --create-draft أو تفتح مسودة من لوحة الإدارة.');
        }

        foreach ($rows as $row) {
            $badge = [
                'applied' => '[موجودة]', 'planned' => '[ستُضاف]', 'conflict' => '[تعارض — توقف]',
                'no_template' => '[لا قالب بعد]', 'blocked' => '[متعذّرة]', 'skipped' => '[مؤجلة]',
            ][$row['status']] ?? '[؟]';
            $this->line("  {$badge} المرحلة {$row['stage']} ({$row['title']}): {$row['note']}");
        }

        $hardBlocked = collect($rows)->contains(fn ($r) => in_array($r['status'], ['conflict', 'blocked'], true));
        $missingTemplates = collect($rows)->where('status', 'no_template')->pluck('stage')->all();
        $planned = collect($rows)->where('status', 'planned')->pluck('stage')->all();

        if ($missingTemplates !== []) {
            $this->line('قوالب لم تُسلَّم بعد: المراحل '.implode(', ', $missingTemplates).'. لا تمنع استعادة ما قبلها؛ تُستكمل عند تسليم ملفاتها.');
        }

        if (! $this->option('apply')) {
            $this->line($planned === []
                ? ($hardBlocked ? 'لا يمكن الاستعادة قبل معالجة ما سبق.' : 'لا شيء ناقصًا؛ القصة مكتملة المراحل المتاحة.')
                : 'للتطبيق أعد التشغيل مع --apply'.($this->option('create-draft') ? '' : ' (و--create-draft إن لم توجد مسودة مفتوحة)').'.');

            return $hardBlocked ? self::FAILURE : self::SUCCESS;
        }

        // ── التطبيق ──
        if (app()->environment('production') && ! $this->option('yes-production')) {
            $this->error('بيئة الإنتاج تتطلب تأكيدًا صريحًا (--yes-production).');

            return self::FAILURE;
        }

        if ($hardBlocked) {
            $this->error('الخطة متوقفة عند تعارض؛ لم يُكتب شيء. عالج السبب ثم أعد التشغيل.');

            return self::FAILURE;
        }

        $createDraft = (bool) $this->option('create-draft');
        $allowProduction = (bool) $this->option('yes-production');
        $appliedStages = [];

        foreach ($planned as $number) {
            // كل مرحلة تستلم مفاتيح الربط المعلّقة الخاصة بقالبها فقط (تمرير ربط مرحلة أخرى كان سيُرفض كمفتاح غير معرَّف).
            $stageLinks = array_intersect_key($links, array_flip($stagePending[$number] ?? []));

            try {
                $result = match (self::STAGES[$number]['kind']) {
                    'demo' => $stage1->install(),
                    'stage2' => $stage2->install($slug, $createDraft, $allowProduction),
                    default => $addon->install($number, $slug, $createDraft, $allowProduction, $stageLinks),
                };
            } catch (CinematicException $e) {
                $this->error("توقفت الاستعادة عند المرحلة {$number}: {$e->getMessage()}");

                if ($appliedStages !== []) {
                    $this->warn('طُبّقت قبل التوقف: المراحل '.implode(', ', $appliedStages).'. كل مرحلة مطبَّقة مكتملة وسليمة (معاملة مستقلة)، وأعد التشغيل بعد المعالجة — المطبَّق يُتخطّى تلقائيًا.');
                }

                return self::FAILURE;
            }

            $appliedStages[] = $number;
            $this->info("المرحلة {$number}: ".($result['created'] ? 'أُضيفت كمسودة.' : 'موجودة مسبقًا.'));
        }

        $this->info('اكتملت الاستعادة: لا شيء ناقص من المراحل ذات القوالب المتاحة.');
        $this->line('لم يُنشر شيء ولم تُربط وسائط ولم تُمسّ المراجعات المنشورة. راجع الجاهزية من لوحة الإدارة ثم اربط الوسائط (cinematic:link-media) قبل النشر.');

        return self::SUCCESS;
    }

    /** مسار ملف قالب المرحلة، أو null إن كان رقمها غير معروف لمثبّتها. */
    private function definitionPath(int $stage, string $kind): ?string
    {
        return match ($kind) {
            'demo' => Stage1DemoInstaller::definitionPath(),
            'stage2' => Stage2ContentInstaller::definitionPath(),
            default => rescue(fn () => StageAddonInstaller::definitionPath($stage), null, false),
        };
    }

    /** تعريف القالب كمصفوفة، أو null عند فساده (بلا رمي استثناء — هذا مسار فحص). */
    private function definition(int $stage, string $kind, string $path): ?array
    {
        try {
            return match ($kind) {
                'demo' => Stage1DemoInstaller::definition(),
                'stage2' => Stage2ContentInstaller::definition(),
                default => StageAddonInstaller::definition($stage),
            };
        } catch (CinematicException) {
            return null;
        }
    }

    /** @return list<string> مفاتيح مشاهد القالب */
    private function templateSceneKeys(array $definition): array
    {
        $keys = [];

        foreach ((array) ($definition['chapters'] ?? []) as $chapter) {
            foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
                if (is_string($scene['stable_key'] ?? null)) {
                    $keys[] = $scene['stable_key'];
                }
            }
        }

        return $keys;
    }
}

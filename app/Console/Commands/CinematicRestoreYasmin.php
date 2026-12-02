<?php

namespace App\Console\Commands;

use App\Models\Cinematic\CinematicMediaAsset;
use App\Models\Cinematic\CinematicRevision;
use App\Models\Cinematic\CinematicScene;
use App\Models\Cinematic\CinematicStory;
use App\Services\Cinematic\CinematicAuthoringService;
use App\Services\Cinematic\Demo\Stage1DemoInstaller;
use App\Services\Cinematic\Demo\Stage2ContentInstaller;
use App\Services\Cinematic\Demo\StageAddonInstaller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Restore the cinematic Yasmine story from the existing, committed stage
 * definitions, then attach only verified uniquely-named media records.
 * This command deliberately never creates a new media asset or publishes.
 */
final class CinematicRestoreYasmin extends Command
{
    protected $signature = 'cinematic:restore-yasmin
        {--apply : تنفيذ التثبيت والربط (الافتراضي معاينة للقراءة فقط)}
        {--through=4 : آخر مرحلة: 1 إلى 4}
        {--media-only : ربط وسائط القصة الموجودة فقط، دون تثبيت مراحل}
        {--skip-media : إعادة المحتوى فقط دون محاولة ربط الوسائط}';

    protected $description = 'استعادة مسودة قصة ياسمين بأمان من قوالب 1–4 وربط الوسائط بالأسماء المتطابقة دون تغيير بيانات أخرى.';

    private const SLUG = 'unwritten-page';

    public function handle(
        Stage1DemoInstaller $first,
        Stage2ContentInstaller $second,
        StageAddonInstaller $addon,
        CinematicAuthoringService $authoring,
    ): int {
        // The first-stage installer itself prohibits staging/production.  This
        // whole recovery workflow is consequently limited to local/testing.
        if (! app()->environment(['local', 'testing'])) {
            $this->error('هذه الأداة مخصصة لـ APP_ENV=local أو testing فقط. لا تغيّر APP_ENV للتحايل على حماية الإنتاج.');

            return self::FAILURE;
        }

        $throughRaw = (string) $this->option('through');
        if (! in_array($throughRaw, ['1', '2', '3', '4'], true)) {
            $this->error('--through يجب أن تكون 1 أو 2 أو 3 أو 4.');

            return self::FAILURE;
        }
        $through = (int) $throughRaw;
        if ($this->option('media-only') && $this->option('skip-media')) {
            $this->error('لا تجمع --media-only مع --skip-media.');

            return self::FAILURE;
        }

        foreach (['cinematic_stories', 'cinematic_revisions', 'cinematic_stages', 'cinematic_scenes', 'cinematic_media_assets'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("الجدول {$table} غير موجود. افحص الاتصال ثم شغّل migrations بالطريقة المعتادة أولاً؛ لا تشغّل migrate:fresh.");

                return self::FAILURE;
            }
        }

        $path = database_path('demo/cinematic/yasmin-media-map.json');
        if (! File::isFile($path)) {
            $this->error('ملف خارطة الوسائط غير موجود: '.$path);

            return self::FAILURE;
        }
        $document = File::json($path);
        if (! is_array($document) || ! is_array($document['bindings'] ?? null)) {
            $this->error('صيغة خارطة الوسائط غير صالحة.');

            return self::FAILURE;
        }
        $bindings = $document['bindings'];
        foreach ($bindings as $row) {
            if (! is_array($row) || ! isset($row['scene'], $row['role'], $row['filename'])
                || ! in_array($row['role'], ['video', 'poster', 'subtitle', 'audio'], true)
                || ! is_string($row['scene']) || ! is_string($row['filename'])
                || trim($row['filename']) === '') {
                $this->error('خارطة الوسائط تحتوي على سطر غير صالح.');

                return self::FAILURE;
            }
        }

        $story = CinematicStory::query()->where('slug', self::SLUG)->first();
        $revision = $story ? $this->editableRevision($story) : null;
        if (! $this->option('apply')) {
            $this->info('DRY RUN — لم تُكتب أي بيانات.');
            $this->line('القصة: '.($story ? 'موجودة #'.$story->id : 'غير موجودة — ستُنشأ كمسودة'));
            $this->line('المسودة: '.($revision ? $revision->public_id : 'غير موجودة'));
            $this->line('المراحل المطلوبة: 1–'.$through.' | وسائط محددة في الخارطة: '.count($bindings));
            $this->line('تنبيه: الاستعادة من القوالب لا تعيد تغييراتك اليدوية القديمة ما لم توجد نسخة احتياطية.');
            if ($story !== null && $revision === null) {
                $this->warn('القصة موجودة لكن لا توجد مسودة مفتوحة: التطبيق سيتوقف حمايةً للنسخ المنشورة.');
            }
            if ($revision !== null) {
                $this->describeStages($revision);
            }
            if (! $this->option('skip-media')) {
                $this->inspectMedia($bindings, $revision, null, false);
            }
            $this->line('لتنفيذ الاستعادة بعد أخذ نسخة احتياطية: أعد الأمر مع --apply.');

            return self::SUCCESS;
        }

        try {
            $report = DB::transaction(function () use ($first, $second, $addon, $authoring, $through, $bindings) {
                if (! $this->option('media-only')) {
                    $story = CinematicStory::query()->where('slug', self::SLUG)->first();
                    if ($story === null) {
                        $result = $first->install();
                        $this->line('المرحلة 1: تم إنشاء القصة كمسودة (#'.$result['story']->id.').');
                    } else {
                        $revision = $this->editableRevision($story);
                        if ($revision === null) {
                            throw new \RuntimeException('القصة موجودة بلا مسودة مفتوحة؛ افتح مسودة من لوحة التحكم أولًا، ثم أعد التنفيذ.');
                        }
                        $hasStage1 = $revision->stages()->where('stable_key', 'stage_1')->exists();
                        $hasEnd1 = $revision->scenes()->where('stable_key', 'stage_1_end')->exists();
                        if (! $hasStage1 || ! $hasEnd1) {
                            throw new \RuntimeException('القصة موجودة لكن المرحلة الأولى أو نهايتها ناقصة؛ لن تُنشئ الأداة نسخة مكررة ولن تعدّل المشاهد الموجودة.');
                        }
                        $this->line('المرحلة 1: موجودة مسبقًا، لم تُعدل.');
                    }

                    if ($through >= 2) {
                        $r = $second->install(self::SLUG, false, false);
                        $this->line('المرحلة 2: '.($r['created'] ? 'أُضيفت' : 'موجودة مسبقًا').'.');
                    }
                    for ($i = 3; $i <= $through; $i++) {
                        $r = $addon->install($i, self::SLUG, false, false, []);
                        $this->line('المرحلة '.$i.': '.($r['created'] ? 'أُضيفت' : 'موجودة مسبقًا').' — قد تبقى وصلات قصصية معلّقة.');
                    }
                }

                $story = CinematicStory::query()->where('slug', self::SLUG)->first();
                if ($story === null) {
                    throw new \RuntimeException('القصة غير موجودة: --media-only يتطلب تثبيت القصة أولًا.');
                }
                $revision = $this->editableRevision($story);
                if ($revision === null) {
                    throw new \RuntimeException('الربط إلى نسخة منشورة ممنوع؛ يجب وجود مسودة مفتوحة.');
                }

                $stats = ['linked' => 0, 'same' => 0, 'missing' => 0, 'ambiguous' => 0, 'occupied' => 0, 'missing_scene' => 0];
                if (! $this->option('skip-media')) {
                    $stats = $this->inspectMedia($bindings, $revision, $authoring, true);
                }

                return ['revision' => $revision, 'stats' => $stats];
            }, 1);
            $this->info('اكتمل التنفيذ الآمن في قاعدة التطوير. لم يُنشر شيء ولم تُغيَّر بيانات الاقتصاد.');
            $this->describeStages($report['revision']);
            $this->table(['الوسائط', 'العدد'], array_map(static fn ($k, $v) => [$k, $v], array_keys($report['stats']), array_values($report['stats'])));
            if ($report['stats']['missing'] > 0 || $report['stats']['ambiguous'] > 0 || $report['stats']['missing_scene'] > 0) {
                $this->warn('بعض الوسائط لم تُربط. افحص الأسماء والمكتبة، ثم أعد الأمر؛ لن يكرر الروابط السليمة.');
            }
            $this->warn('مهم: وصلات المراحل الثالثة والرابعة المرجعية معلّقة في القوالب. لا تنشر قبل حلها وفحص الجاهزية.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('توقفت الاستعادة ورُجعت تعديلات هذه العملية داخل المعاملة: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function editableRevision(CinematicStory $story): ?CinematicRevision
    {
        return $story->revisions()->whereIn('status', CinematicRevision::EDITABLE)->orderByDesc('id')->first();
    }

    private function describeStages(CinematicRevision $revision): void
    {
        $stages = $revision->stages()->get();
        foreach ($stages as $stage) {
            $n = $revision->scenes()->where('stage_id', $stage->id)->count();
            $this->line("  {$stage->stable_key}: {$stage->title} | {$n} مشهدًا");
        }
    }

    /** @return array<string, int> */
    private function inspectMedia(array $bindings, ?CinematicRevision $revision, ?CinematicAuthoringService $authoring, bool $apply): array
    {
        $stats = ['linked' => 0, 'same' => 0, 'missing' => 0, 'ambiguous' => 0, 'occupied' => 0, 'missing_scene' => 0];
        $scenes = $revision
            ? $revision->scenes()->get()->keyBy('stable_key')
            : collect();
        $columns = ['video' => 'video_asset_id', 'poster' => 'poster_asset_id', 'audio' => 'audio_asset_id', 'subtitle' => 'subtitle_asset_id'];

        foreach ($bindings as $row) {
            $key = (string) $row['scene'];
            $role = (string) $row['role'];
            $filename = (string) $row['filename'];
            /** @var CinematicScene|null $scene */
            $scene = $scenes->get($key);
            $matches = CinematicMediaAsset::query()
                ->where('role', $role)
                ->where('original_name', $filename)
                ->where('status', CinematicMediaAsset::STATUS_READY)
                ->get();
            if ($matches->count() === 0) {
                $stats['missing']++;
                $this->warn("لا يوجد سجل وسيط جاهز: {$key} ← {$filename}");
                continue;
            }
            if ($matches->count() > 1) {
                $stats['ambiguous']++;
                $this->warn("اسم مكرر، يحتاج تحقق البصمة: {$key} ← {$filename} ({$matches->count()} نسخ)");
                continue;
            }
            /** @var CinematicMediaAsset $asset */
            $asset = $matches->first();
            try {
                if (! Storage::disk($asset->disk)->exists($asset->path)) {
                    $stats['missing']++;
                    $this->warn("سجل الوسيط موجود لكن ملفه غير موجود على القرص: {$filename}");
                    continue;
                }
            } catch (Throwable $e) {
                $stats['missing']++;
                $this->warn("تعذّر فحص تخزين {$filename}: {$e->getMessage()}");
                continue;
            }
            if ($scene === null) {
                $stats['missing_scene']++;
                $this->line("لا يوجد مشهد مطابق بعد: {$key} ← {$filename}");
                continue;
            }
            if ($role === 'video' && $scene->type !== CinematicScene::TYPE_VIDEO) {
                throw new \RuntimeException("الخارطة تطلب فيديو لمشهد ليس فيديو: {$key}");
            }
            $current = $scene->{$columns[$role]};
            if ($current !== null && (int) $current !== (int) $asset->id) {
                $stats['occupied']++;
                $this->warn("المشهد لديه وسيط آخر؛ لن يُستبدل: {$key} ({$filename})");
                continue;
            }
            if ($current !== null) {
                $stats['same']++;
                continue;
            }
            if (! $apply) {
                $this->line("قابل للربط: {$key} ← {$filename}");
                continue;
            }
            if ($authoring === null) {
                throw new \LogicException('خدمة ربط الوسائط غير متاحة.');
            }
            // Only use the application's validated authoring path. Never
            // bypass it with direct update on cinematic_scenes.
            $authoring->replaceMedia($scene, $role, $asset);
            $stats['linked']++;
            $this->info("تم ربط: {$key} ← {$filename}");
        }

        return $stats;
    }
}

<?php

namespace App\Services\Cinematic\Media;

use App\Models\Cinematic\CinematicMediaAsset;
use App\Models\Cinematic\CinematicRevision;
use App\Models\Cinematic\CinematicScene;
use App\Models\Cinematic\CinematicStory;
use App\Services\Cinematic\CinematicAuthoringService;
use App\Services\Cinematic\CinematicException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * PLM-7 - مطابقة وربط وسائط القصة: يقارن جدول التسليم (yasmin-media-manifest.json) بملفات المكتبة التي رفعها المالك
 * من لوحة الإدارة، ويقترح الربط بقواعد صارمة ثم يطبّق المقترح فقط بعد اعتماد المستخدم (أو --apply في الأمر).
 *
 * قواعد لا تُخترق:
 *  - المطابقة بالاسم الأصلي المطابق تمامًا + الدور (video/poster/subtitle/audio). لا تخمين ولا «أقرب اسم».
 *  - لا اختيار عشوائي بين مكررات: تعدد الملفات ببصمات sha256 مختلفة لاسم واحد = ambiguous يُترك للمراجعة اليدوية؛
 *    تعدد ببصمة واحدة (رفع مكرر للملف نفسه) يُحسم حتميًا بأقدم ملف (أصغر id) ويُذكر في التقرير.
 *  - صف الجدول يحدد المشهد بالمفتاح الثابت: لا يُربط ملف بمشهد غير مشهده المصرَّح (وهذا هو الحاجز العملي لقاعدة
 *    «وسائط بعد-النجاح لا تُربط بمشاهد قبل-الحل»؛ عمود timing يوثّق التوقيت ويُعرض للمراجع).
 *  - ربط قائم وصحيح (الاسم يطابق) لا يُمسّ (already_ok). ربط قائم بملف مختلف الاسم = conflict يُترك للمالك — لا استبدال آلي أبدًا.
 *  - ملف واحد لا يُقترح لمشهدين في التشغيلة نفسها (لا ازدواج عرض للفيديو خصوصًا).
 *  - ملف مسحوب (retired) لا يُقترح أبدًا.
 *  - plan لا يكتب شيئًا؛ apply يكتب المقترحات فقط داخل معاملة واحدة، وعبر CinematicAuthoringService (فحوص الدور/الجاهزية نفسها).
 */
final class CinematicMediaMatcher
{
    public const FORMAT = 'yasmin-media-manifest/1';

    public const ROLES = ['video', 'poster', 'subtitle', 'audio'];

    public const SLOTS = ['main', 'right', 'left'];

    public const TIMINGS = ['before', 'after', 'any'];

    public function __construct(
        protected CinematicAuthoringService $authoring,
    ) {}

    public static function manifestPath(): string
    {
        return database_path('demo'.DIRECTORY_SEPARATOR.'cinematic'.DIRECTORY_SEPARATOR.'yasmin-media-manifest.json');
    }

    /**
     * جدول التسليم. الجدول الفارغ (rows: []) صالح: يعني «لم تُسلَّم الوسائط بعد» لا خطأ.
     *
     * @return array{rows: list<array<string, mixed>>, story_slug: string}
     */
    public static function manifest(?string $path = null): array
    {
        $path ??= self::manifestPath();

        if (! File::isFile($path)) {
            throw CinematicException::make('media_manifest_missing', 'جدول وسائط القصة (yasmin-media-manifest.json) غير موجود.', 500);
        }

        $manifest = File::json($path);

        if (! is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT || ! is_array($manifest['rows'] ?? null)) {
            throw CinematicException::make('media_manifest_invalid', 'جدول وسائط القصة غير صالح البنية.', 500);
        }

        $rows = [];

        foreach ($manifest['rows'] as $i => $row) {
            if (! is_array($row)) {
                throw CinematicException::make('media_manifest_invalid', 'صف جدول الوسائط رقم '.($i + 1).' غير صالح.', 500);
            }

            $rows[] = [
                'stage' => (int) ($row['stage'] ?? 0),
                'chapter' => (int) ($row['chapter'] ?? 0),
                'scene' => trim((string) ($row['scene'] ?? '')),
                'role' => (string) ($row['role'] ?? ''),
                'slot' => in_array($row['slot'] ?? 'main', self::SLOTS, true) ? (string) ($row['slot'] ?? 'main') : 'main',
                'name' => trim((string) ($row['name'] ?? '')),
                'timing' => in_array($row['timing'] ?? 'any', self::TIMINGS, true) ? (string) ($row['timing'] ?? 'any') : 'any',
                'sha256' => is_string($row['sha256'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $row['sha256']) === 1 ? $row['sha256'] : null,
                'note' => trim((string) ($row['note'] ?? '')),
            ];
        }

        return ['rows' => $rows, 'story_slug' => trim((string) ($manifest['story_slug'] ?? 'unwritten-page'))];
    }

    /**
     * معاينة المطابقة بلا أي كتابة.
     *
     * @return array{story: ?CinematicStory, revision: ?CinematicRevision, rows: list<array<string, mixed>>, counts: array<string, int>, problems: list<string>}
     */
    public function plan(?string $slug = null, ?string $manifestPath = null): array
    {
        $manifest = self::manifest($manifestPath);
        $slug ??= $manifest['story_slug'];
        $problems = [];
        $story = CinematicStory::query()->where('slug', $slug)->first();

        if ($story === null) {
            $problems[] = "القصة {$slug} غير موجودة.";
        }

        $revision = $story === null ? null : $this->targetRevision($story);

        if ($story !== null && $revision === null) {
            $problems[] = 'لا توجد أي نسخة للقصة.';
        }

        $rows = [];
        $proposedAssetIds = [];
        $scenesCache = [];

        foreach ($manifest['rows'] as $i => $row) {
            $result = $row + ['status' => 'pending', 'matched' => null, 'current' => null, 'action' => 'none', 'note' => $row['note']];

            if ($row['name'] === '' || ! in_array($row['role'], self::ROLES, true)) {
                $result['status'] = 'invalid_row';
                $result['note'] = trim($result['note'].' صف ناقص: اسم الملف أو الدور غير صالح.');
                $rows[] = $result;

                continue;
            }

            if (in_array($row['slot'], ['right', 'left'], true) && $row['role'] !== 'poster') {
                $result['status'] = 'invalid_row';
                $result['note'] = trim($result['note'].' خانتا المقارنة (right/left) لصور (poster) فقط.');
                $rows[] = $result;

                continue;
            }

            if ($revision === null) {
                $result['status'] = 'scene_missing';
                $rows[] = $result;

                continue;
            }

            $scene = $scenesCache[$row['scene']] ??= CinematicScene::query()->where('revision_id', $revision->id)->where('stable_key', $row['scene'])->first();

            if ($scene === null) {
                $result['status'] = 'scene_missing';
                $result['note'] = trim($result['note'].' المشهد غير موجود في النسخة المستهدفة.');
                $rows[] = $result;

                continue;
            }

            $result['scene_title'] = $scene->title;

            // خانتا المقارنة تتطلبان مشهد compare فعلًا (لا ربط صامت على نوع آخر).
            if (in_array($row['slot'], ['right', 'left'], true) && (string) ($scene->config['interaction']['kind'] ?? '') !== 'compare') {
                $result['status'] = 'invalid_row';
                $result['note'] = trim($result['note'].' المشهد المستهدف ليس تفاعل مقارنة.');
                $rows[] = $result;

                continue;
            }

            $current = $this->linkedAsset($scene, $row['role'], $row['slot']);
            $result['current'] = $current?->original_name;

            if ($current !== null) {
                if ($current->original_name === $row['name']) {
                    $result['status'] = 'already_ok';
                    $result['matched'] = $this->describe($current);
                } else {
                    $result['status'] = 'conflict';
                    $result['action'] = 'review_manually';
                    $result['note'] = trim($result['note'].' مربوط حاليًا بملف مختلف («'.$current->original_name.'»)؛ لا استبدال آلي — راجعه من محرّر المشهد.');
                }

                $rows[] = $result;

                continue;
            }

            $candidates = CinematicMediaAsset::query()
                ->where('role', $row['role'])->where('status', CinematicMediaAsset::STATUS_READY)
                ->where('original_name', $row['name'])
                ->orderBy('id')->get();

            if ($row['sha256'] !== null) {
                $candidates = $candidates->where('sha256', $row['sha256'])->values();
            }

            if ($candidates->isEmpty()) {
                $result['status'] = 'missing';
                $result['note'] = trim($result['note'].' '.($row['sha256'] !== null ? 'لا ملف جاهزًا بهذا الاسم وهذه البصمة.' : 'لم يُرفع بعد (أو مسحوب).'));
                $rows[] = $result;

                continue;
            }

            $hashes = $candidates->pluck('sha256')->unique();

            if ($hashes->count() > 1) {
                $result['status'] = 'ambiguous';
                $result['action'] = 'review_manually';
                $result['note'] = trim($result['note'].' '.$candidates->count().' ملفات بالاسم نفسه ببصمات مختلفة ('.$hashes->map(fn ($h) => mb_substr((string) $h, 0, 8))->implode('، ').')؛ لا اختيار عشوائي — حدّد المقصود من محرّر المشهد أو أضف sha256 للصف.');
                $rows[] = $result;

                continue;
            }

            $asset = $candidates->first();
            $result['matched'] = $this->describe($asset);

            if ($candidates->count() > 1) {
                $result['note'] = trim($result['note'].' '.$candidates->count().' نسخ متماثلة البصمة؛ اختيرت أقدمها حتميًا.');
            }

            if (isset($proposedAssetIds[$asset->id])) {
                $result['status'] = 'duplicate_use';
                $result['action'] = 'review_manually';
                $result['note'] = trim($result['note'].' الملف نفسه مقترح أيضًا للمشهد '.$proposedAssetIds[$asset->id].'؛ ملف واحد لا يُربط بمشهدين في التشغيلة نفسها.');
                $rows[] = $result;

                continue;
            }

            $proposedAssetIds[$asset->id] = $row['scene'];
            $result['status'] = 'proposed';
            $result['action'] = 'link';
            $rows[] = $result;
        }

        $counts = [];

        foreach ($rows as $row) {
            $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
        }

        return ['story' => $story, 'revision' => $revision, 'rows' => $rows, 'counts' => $counts + ['total' => count($rows)], 'problems' => $problems];
    }

    /**
     * يطبّق صفوف «proposed» فقط داخل معاملة واحدة عبر خدمة التأليف (فحوص الدور/الجاهزية/قفل النسخة نفسها).
     * conflict/ambiguous/missing تبقى للمالك كما هي — لا استبدال ولا تخمين.
     *
     * @return array{applied: int, rows: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function apply(?string $slug = null, bool $allowProduction = false, ?string $manifestPath = null): array
    {
        if (app()->environment('production') && ! $allowProduction) {
            throw CinematicException::make('link_production_confirm', 'بيئة الإنتاج تتطلب تأكيدًا صريحًا (--yes-production).', 403);
        }

        $plan = $this->plan($slug, $manifestPath);

        if ($plan['revision'] === null) {
            throw CinematicException::make('link_media_no_revision', 'لا نسخة مستهدفة للقصة؛ لا شيء للربط.', 404);
        }

        $proposed = array_values(array_filter($plan['rows'], fn ($r) => $r['status'] === 'proposed'));

        DB::transaction(function () use ($proposed, $plan) {
            $revisionId = $plan['revision']->id;

            foreach ($proposed as $row) {
                $scene = CinematicScene::query()->where('revision_id', $revisionId)->where('stable_key', $row['scene'])->firstOrFail();
                $asset = CinematicMediaAsset::query()->where('public_id', $row['matched']['public_id'])->firstOrFail();

                if ($row['slot'] === 'main') {
                    $this->authoring->replaceMedia($scene, $row['role'], $asset);
                } else {
                    $this->authoring->setCompareImage($scene, $row['slot'], $asset);
                }
            }
        });

        return ['applied' => count($proposed), 'rows' => $plan['rows'], 'counts' => $plan['counts']];
    }

    /** النسخة المستهدفة: المسودة المفتوحة أولًا ثم المنشورة ثم الأحدث (تبديل الوسائط مسموح عليها جميعًا عدا المستبدلة/المسحوبة). */
    protected function targetRevision(CinematicStory $story): ?CinematicRevision
    {
        return CinematicRevision::query()->where('story_id', $story->id)->whereIn('status', CinematicRevision::EDITABLE)->orderByDesc('id')->first()
            ?? CinematicRevision::query()->where('story_id', $story->id)->where('status', CinematicRevision::STATUS_PUBLISHED)->first()
            ?? CinematicRevision::query()->where('story_id', $story->id)->orderByDesc('revision_number')->first();
    }

    /** الوسيط المربوط حاليًا بالخانة المعنية من المشهد. */
    protected function linkedAsset(CinematicScene $scene, string $role, string $slot): ?CinematicMediaAsset
    {
        if ($slot === 'right') {
            return $scene->compareRight;
        }

        if ($slot === 'left') {
            return $scene->compareLeft;
        }

        return $scene->{$role};
    }

    /** وصف آمن للملف المطابَق: معرّف عام واسم وبصمة مختصرة — لا مسار تخزين ولا معرّف داخلي. */
    protected function describe(CinematicMediaAsset $asset): array
    {
        return [
            'public_id' => $asset->public_id,
            'original_name' => $asset->original_name,
            'sha256_short' => mb_substr((string) $asset->sha256, 0, 12),
            'size_bytes' => (int) $asset->size_bytes,
        ];
    }
}

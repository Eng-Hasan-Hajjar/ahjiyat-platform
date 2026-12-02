<?php

namespace App\Services\Cinematic;

use App\Models\Cinematic\CinematicChapter;
use App\Models\Cinematic\CinematicRevision;
use App\Models\Cinematic\CinematicScene;
use App\Models\Cinematic\CinematicSceneSolution;
use App\Models\Cinematic\CinematicStage;
use App\Services\Cinematic\Interactions\InteractionEngine;
use App\Services\Cinematic\Media\CinematicMediaService;

/**
 * CIN-1 - فحص جاهزية النسخة للنشر («مراجعة الوسائط الناقصة» وغيرها). blockers تمنع النشر؛ warnings تنبيهات لا تمنعه (ملصق/ترجمة/نص بديل).
 * لا يُنشر شيء إن كانت وسائط مطلوبة أو تفاعلات غير جاهزة: هذا هو الحاجز الذي يختبره CIN بعدم النشر الناقص.
 */
class CinematicReadinessChecker
{
    public function __construct(
        protected InteractionEngine $engine,
        protected CinematicPuzzleBridge $puzzles,
        protected CinematicMediaService $media,
    ) {}

    /**
     * @return array{ok: bool, blockers: list<array<string, mixed>>, warnings: list<array<string, mixed>>, counts: array<string, int>, checked_at: string}
     */
    public function check(CinematicRevision $revision): array
    {
        $blockers = [];
        $warnings = [];
        $add = function (string $severity, string $code, string $message, ?string $scene = null) use (&$blockers, &$warnings) {
            $row = ['code' => $code, 'message' => $message, 'scene' => $scene];
            $severity === 'blocker' ? $blockers[] = $row : $warnings[] = $row;
        };

        $story = $revision->story;
        $limits = (array) config('cinematic_stories.limits');
        $stages = CinematicStage::query()->where('revision_id', $revision->id)->orderBy('position')->get();
        $chapters = CinematicChapter::query()->where('revision_id', $revision->id)->get()->groupBy('stage_id');
        $scenes = CinematicStructure::scenes($revision);
        $scenesByChapter = $scenes->groupBy('chapter_id');
        $solutions = CinematicSceneSolution::query()->whereIn('scene_id', $scenes->pluck('id'))->get()->keyBy('scene_id');

        if ($story->isPremium() && ($story->creator_series_id === null || $story->series === null)) {
            $add('blocker', 'premium_series_missing', 'القصة مميزة بلا سلسلة مرتبطة؛ ملكية الوصول تُقرأ من السلسلة.');
        }

        if ($stages->isEmpty()) {
            $add('blocker', 'no_stages', 'لا توجد أي مرحلة.');
        }

        if ($stages->count() > (int) $limits['max_stages']) {
            $add('blocker', 'limit_stages', 'عدد المراحل يتجاوز الحد المضبوط.');
        }

        if ($scenes->count() > (int) $limits['max_scenes_per_revision']) {
            $add('blocker', 'limit_scenes', 'عدد المشاهد يتجاوز الحد المضبوط.');
        }

        foreach ($stages as $stage) {
            $stageChapters = $chapters->get($stage->id, collect());

            if ($stageChapters->isEmpty()) {
                $add('blocker', 'stage_empty', "المرحلة «{$stage->title}» بلا فصول.");
            }

            foreach ($stageChapters as $chapter) {
                if ($scenesByChapter->get($chapter->id, collect())->isEmpty()) {
                    $add('blocker', 'chapter_empty', "الفصل «{$chapter->title}» بلا مشاهد.");
                }
            }
        }

        if ($scenes->isNotEmpty() && $scenes->every(fn (CinematicScene $s) => $s->is_optional)) {
            $add('blocker', 'no_required_scene', 'كل المشاهد اختيارية؛ يلزم مشهد واحد إلزامي على الأقل.');
        }

        $seenKeys = [];
        $clues = [];

        foreach ($scenes as $scene) {
            $key = $scene->stable_key;

            foreach ((array) ($scene->unlock_rule['requires'] ?? []) as $required) {
                if (! in_array($required, $seenKeys, true)) {
                    $add('blocker', 'unlock_rule_invalid', "شرط الفتح في «{$scene->title}» يشير إلى مشهد غير موجود أو متأخر عنه ({$required}).", $key);
                }
            }

            $seenKeys[] = $key;

            match ($scene->type) {
                CinematicScene::TYPE_VIDEO => $this->checkVideo($scene, $add),
                CinematicScene::TYPE_NARRATIVE => $this->checkNarrative($scene, $add),
                CinematicScene::TYPE_TRANSITION => $this->checkTransition($scene, $add),
                CinematicScene::TYPE_PUZZLE => $this->checkPuzzle($scene, $add),
                default => $this->checkInteraction($scene, $solutions->get($scene->id), $add),
            };

            $this->checkContent($scene, $solutions->get($scene->id), $clues, $add);
        }

        // PLM-6: فحوص بنيوية على الترتيب الخطي الكامل (بعد اكتمال seenKeys):
        //  - انتقال في غير آخر مرحلته (التفاف خاطئ) أو انتقال أخير يَعِد بمرحلة تالية غير موجودة.
        //  - مشهد يشترط مشهدًا اختياريًا (ثغرة قابلية إكمال: الاختياري قد لا يُنجَز).
        //  - خطر ظهور نتيجة مبكرًا: قيم حساسة من حلول مشاهد متأخرة ظاهرة في نصوص عامة لمشاهد أسبق.
        $sceneList = $scenes->values();
        $byKey = $sceneList->keyBy('stable_key');
        $lastOfStage = [];

        foreach ($sceneList as $scene) {
            $lastOfStage[$scene->stage_id] = $scene->stable_key;
        }

        $lastStageId = $stages->last()?->id;

        foreach ($sceneList as $i => $scene) {
            $key = $scene->stable_key;

            if ($scene->type === CinematicScene::TYPE_TRANSITION) {
                if (($lastOfStage[$scene->stage_id] ?? null) !== $key) {
                    $add('warning', 'transition_misplaced', "شاشة الانتقال «{$scene->title}» ليست آخر مشاهد مرحلتها؛ الانتقال يُنهي المرحلة بصريًا وسرديًا.", $key);
                } elseif ($scene->stage_id === $lastStageId && trim((string) ($scene->config['next_stage_title'] ?? '')) !== '') {
                    $add('warning', 'transition_to_nowhere', "انتقال «{$scene->title}» في المرحلة الأخيرة يَعِد بمرحلة تالية غير موجودة في هذه النسخة.", $key);
                } elseif ($scene->stage_id !== $lastStageId && trim((string) ($scene->config['next_stage_title'] ?? '')) === '') {
                    $add('warning', 'transition_no_target', "انتقال «{$scene->title}» بلا اسم للمرحلة التالية رغم وجود مراحل بعده.", $key);
                }
            }

            if (! $scene->is_optional) {
                foreach ((array) ($scene->unlock_rule['requires'] ?? []) as $required) {
                    $target = $byKey->get($required);

                    if ($target !== null && $target->is_optional) {
                        $add('warning', 'requires_optional', "المشهد الإلزامي «{$scene->title}» يشترط مشهدًا اختياريًا ({$required})؛ من لا ينجز الاختياري يتعذّر عليه الإكمال.", $key);
                    }
                }
            }
        }

        $this->checkEarlySolutionLeaks($sceneList, $solutions, $add);

        // ثغرات أرقام القرائن: رقم متأخر بلا أرقام سابقة (تنبيه ترتيب سجل الأدلة؛ الأرقام 1–9 تصاعدية دلاليًا).
        if ($clues !== []) {
            $numbers = array_keys($clues);
            $gaps = array_diff(range(min($numbers), max($numbers)), $numbers);

            if ($gaps !== []) {
                $add('warning', 'evidence_clue_gap', 'أرقام قرائن غير مكتملة التسلسل؛ غائبة: '.implode(', ', $gaps).'.');
            }
        }

        // CIN-2: كل مرحلة ليست الأخيرة يُفضَّل أن تنتهي بمشهد انتقال (تنبيه لا يمنع النشر).
        if ($stages->count() > 1) {
            foreach ($stages as $stage) {
                $last = $scenes->where('stage_id', $stage->id)->last();

                if ($last !== null && $last->type !== CinematicScene::TYPE_TRANSITION) {
                    $add('warning', 'stage_transition_missing', "المرحلة «{$stage->title}» لا تنتهي بمشهد انتقال.", $last->stable_key);
                }
            }
        }

        return [
            'ok' => $blockers === [],
            'blockers' => $blockers,
            'warnings' => $warnings,
            'counts' => ['stages' => $stages->count(), 'chapters' => $chapters->flatten()->count(), 'scenes' => $scenes->count()],
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * CIN-2 - فحوص عامة لكل المشاهد: نصوص مؤقتة بانتظار النص المرجعي (تمنع النشر)، حالة المراجعة التحريرية (تنبيه)، تعريف الدليل، وصورة المشهد للأنواع التي تحتاجها.
     *
     * @param  array<int, int>  $clues  رقم القرينة ⇒ مفتاح المشهد (لكشف التكرار)
     */
    protected function checkContent(CinematicScene $scene, ?CinematicSceneSolution $solution, array &$clues, \Closure $add): void
    {
        $config = (array) $scene->config;
        $key = $scene->stable_key;

        // نص مؤقت [[...]]: يُفحص في كل النصوص (الإعداد العام) وفي نصوص الحل الخادمية (الكشف والتلميحات).
        $found = false;
        $this->walkStrings($config, function (string $text) use (&$found) {
            $found = $found || preg_match('/\[\[[^\]]{1,200}\]\]/u', $text) === 1;
        });
        $this->walkStrings((array) ($solution?->payload ?? []), function (string $text) use (&$found) {
            $found = $found || preg_match('/\[\[[^\]]{1,200}\]\]/u', $text) === 1;
        });

        if ($found) {
            $add('blocker', 'placeholder_text', "مشهد «{$scene->title}» يحتوي نصًا مؤقتًا بين [[ ]] بانتظار النص المرجعي المعتمد؛ استبدله قبل النشر.", $key);
        }

        if (($config['editorial'] ?? null) === 'proposal') {
            $add('warning', 'editorial_pending', "مشهد «{$scene->title}»: محتوى مقترح يحتاج اعتماد مؤلفة القصة والمالك.", $key);
        }

        if (isset($config['evidence'])) {
            $ev = (array) $config['evidence'];

            if (trim((string) ($ev['title'] ?? '')) === '' || trim((string) ($ev['summary'] ?? '')) === '') {
                $add('blocker', 'evidence_incomplete', "دليل مشهد «{$scene->title}» بلا عنوان أو ملخص.", $key);
            }

            if (($ev['show_image'] ?? false) && $scene->poster === null) {
                $add('warning', 'evidence_image_missing', "دليل مشهد «{$scene->title}» يعرض صورة المشهد لكن لا توجد صورة مربوطة.", $key);
            }

            if (isset($ev['clue'])) {
                if (isset($clues[(int) $ev['clue']])) {
                    $add('warning', 'evidence_clue_duplicate', "رقم القرينة {$ev['clue']} مكرر بين «{$clues[(int) $ev['clue']]}» و«{$key}».", $key);
                }

                $clues[(int) $ev['clue']] = $key;
            }
        }

        $kind = (string) ($config['interaction']['kind'] ?? '');

        if (in_array($scene->type, [CinematicScene::TYPE_INTERACTION, CinematicScene::TYPE_EXPLORATION], true) && in_array($kind, ['inspect', 'answer', 'multi_lock'], true)) {
            if ($scene->poster === null) {
                $add($kind === 'inspect' ? 'blocker' : 'warning', 'scene_image_missing', "مشهد «{$scene->title}» ({$kind}) بلا صورة مشهد مربوطة.", $key);
            } elseif ($scene->poster->width && $scene->poster->height && $scene->poster->width / $scene->poster->height > 2.4) {
                $add('warning', 'image_aspect_wide', "صورة مشهد «{$scene->title}» عريضة جدًا (أكثر من 2.4:1)؛ على الجوال العمودي ستظهر صغيرة (يبقى التكبير متاحًا).", $key);
            }
        }

        // PLM-6: مشهد المقارنة المزدوج — إن استُعمل وضع الصورتين فيجب اكتمالهما وجاهزيتهما؛ وضع الصورة المفردة (poster) يبقى مدعومًا.
        if ($kind === 'compare') {
            $right = $scene->compareRight;
            $left = $scene->compareLeft;

            if (($right === null) !== ($left === null)) {
                $add('blocker', 'compare_image_incomplete', "مشهد المقارنة «{$scene->title}» رُبطت إحدى صورتيه فقط؛ وضع الصورتين يتطلب يمينًا ويسارًا معًا (أو اتركاهما واعتمد صورة المشهد المفردة).", $key);
            }

            foreach (['right' => [$right, 'اليمنى'], 'left' => [$left, 'اليسرى']] as [$asset, $sideLabel]) {
                if ($asset !== null && ! $asset->isReady()) {
                    $add('blocker', 'compare_image_retired', "صورة المقارنة {$sideLabel} لمشهد «{$scene->title}» مسحوبة من المكتبة.", $key);
                }
            }

            if ($right === null && $left === null && $scene->poster === null) {
                $add('warning', 'scene_image_missing', "مشهد المقارنة «{$scene->title}» بلا أي صورة (لا زوج مقارنة ولا صورة مشهد).", $key);
            }
        }
    }

    /**
     * PLM-6 - خطر ظهور نتيجة مبكرًا: قيم حساسة من حلول المشاهد (رموز أقفال، أرقام كشف، إجابات مقبولة) يجب ألّا تظهر
     * حرفيًا في أي نص عام يصل اللاعب قبل مشهدها (عناوين، سرد، حوارات، تفريغات، تعليمات، أدلة). حل المشهد نفسه وكشفه مستثنيان —
     * يظهران بعد النجاح فقط. الرموز (codes/code وأرقام 3+ خانات) حاجز مانع؛ أصداء الإجابات النصية تنبيه (قد تكون ذكرًا سرديًا مشروعًا).
     *
     * @param  \Illuminate\Support\Collection<int, CinematicScene>  $sceneList
     * @param  \Illuminate\Support\Collection<int, CinematicSceneSolution>  $solutions
     */
    protected function checkEarlySolutionLeaks(\Illuminate\Support\Collection $sceneList, \Illuminate\Support\Collection $solutions, \Closure $add): void
    {
        $publicTexts = [];

        foreach ($sceneList as $scene) {
            $texts = [$scene->title];
            $this->walkStrings((array) $scene->config, function (string $text) use (&$texts) {
                $texts[] = $text;
            });
            $publicTexts[] = implode("\n", $texts);
        }

        // مفاتيح حلّية تُعرَض بعد النجاح فقط أو لا تُعرَض كنص عام: لا تُفحص قيمها (ليست تسرّبًا).
        // ومفاتيح هندسية/عددية بنيوية (إحداثيات وأبعاد وأطوال رقعة): أرقامها ليست «قيم حل» دلالية.
        $skipKeys = ['reveal', 'hint', 'hints', 'message', 'messages', 'wrong_message', 'success_message', 'locked_message', 'requires_scenes', 'units', 'required', 'required_count',
            'x', 'y', 'w', 'h', 'row', 'col', 'rows', 'cols', 'length', 'light_radius', 'position'];

        foreach ($sceneList as $i => $scene) {
            $solution = $solutions->get($scene->id);

            if ($solution === null) {
                continue;
            }

            $hard = [];
            $soft = [];
            $this->collectSensitiveValues((array) $solution->payload, $skipKeys, $hard, $soft);

            if ($hard === [] && $soft === []) {
                continue;
            }

            for ($j = 0; $j < $i; $j++) {
                $earlier = $sceneList->get($j);

                foreach (array_keys($hard) as $value) {
                    if (mb_strpos($publicTexts[$j], $value) !== false) {
                        $add('blocker', 'early_solution_leak', "قيمة من حل «{$scene->title}» ({$value}) ظاهرة في نصوص مشهد أسبق «{$earlier->title}»؛ قِس الأدلة بحيث تُفضي للحل دون لفظه حرفيًا.", $earlier->stable_key);
                    }
                }

                foreach (array_keys($soft) as $value) {
                    if (mb_strpos($publicTexts[$j], $value) !== false) {
                        $add('warning', 'early_answer_echo', "إجابة «{$scene->title}» ({$value}) مذكورة حرفيًا في مشهد أسبق «{$earlier->title}»؛ تأكد أنه ذكر سردي لا كشف مبكر.", $earlier->stable_key);
                    }
                }
            }
        }
    }

    /**
     * يجمع القيم الحساسة من حل مشهد: $hard = رموز وأرقام (codes/code وأي رقم 3+ خانات)، $soft = إجابات نصية مقبولة ومعرّفات صحيحة (4+ أحرف).
     *
     * @param  list<string>  $skipKeys
     * @param  array<string, bool>  $hard
     * @param  array<string, bool>  $soft
     */
    protected function collectSensitiveValues(array $payload, array $skipKeys, array &$hard, array &$soft, string $parentKey = ''): void
    {
        foreach ($payload as $key => $value) {
            $key = is_string($key) ? $key : $parentKey;

            if (in_array($key, $skipKeys, true)) {
                continue;
            }

            if (is_array($value)) {
                $this->collectSensitiveValues($value, $skipKeys, $hard, $soft, $key);

                continue;
            }

            if (! is_string($value) && ! is_numeric($value)) {
                continue;
            }

            $text = trim((string) $value);

            if ($text === '') {
                continue;
            }

            if (in_array($key, ['codes', 'code'], true) || in_array($parentKey, ['codes'], true)) {
                if (mb_strlen($text) >= 3 && mb_strlen($text) <= 40) {
                    $hard[$text] = true;
                }
            } elseif (preg_match('/\A\d{3,12}\z/', $text) === 1) {
                $hard[$text] = true;
            } elseif (in_array($key, ['accepted', 'correct', 'conclusion'], true) || in_array($parentKey, ['accepted'], true)) {
                // النصية البشرية فقط: معرّفات آلية (snake_case لاتيني) تظهر في الإعدادات العامة مشروعًا كمعرّفات عناصر.
                if (mb_strlen($text) >= 4 && mb_strlen($text) <= 60 && preg_match('/[^\x00-\x7F]|\s/u', $text) === 1) {
                    $soft[$text] = true;
                }
            }
        }
    }

    /** @param array<mixed> $data @param \Closure(string): void $visit */
    protected function walkStrings(array $data, \Closure $visit): void
    {
        foreach ($data as $value) {
            if (is_string($value)) {
                $visit($value);
            } elseif (is_array($value)) {
                $this->walkStrings($value, $visit);
            }
        }
    }

    protected function checkVideo(CinematicScene $scene, \Closure $add): void
    {
        $video = $scene->video;

        if ($video === null) {
            $add('blocker', 'video_missing', $scene->awaiting_media
                ? "مشهد «{$scene->title}» ينتظر إنتاج الفيديو."
                : "مشهد «{$scene->title}» بلا ملف فيديو.", $scene->stable_key);
        } elseif (! $video->isReady()) {
            $add('blocker', 'video_retired', "فيديو مشهد «{$scene->title}» مسحوب من المكتبة.", $scene->stable_key);
        } elseif ($this->media->absolutePath($video) === null) {
            $add('blocker', 'video_file_missing', "ملف فيديو «{$scene->title}» غير موجود على المخزن.", $scene->stable_key);
        }

        foreach (['poster' => 'ملصق', 'subtitle' => 'ترجمة', 'audio' => 'صوت'] as $role => $label) {
            $asset = $scene->{$role};

            if ($asset !== null && ! $asset->isReady()) {
                $add('blocker', "{$role}_retired", "{$label} مشهد «{$scene->title}» مسحوب من المكتبة.", $scene->stable_key);
            }
        }

        if ($scene->poster === null) {
            $add('warning', 'poster_missing', "مشهد «{$scene->title}» بلا ملصق (صورة مصغّرة).", $scene->stable_key);
        }

        if ($scene->subtitle === null) {
            $add('warning', 'subtitle_missing', "مشهد «{$scene->title}» بلا ترجمة WebVTT.", $scene->stable_key);
        }

        if (($scene->config['transcript'] ?? []) === []) {
            $add('warning', 'transcript_missing', "مشهد «{$scene->title}» بلا نص/حوار بديل للفيديو (إتاحة).", $scene->stable_key);
        }
    }

    protected function checkNarrative(CinematicScene $scene, \Closure $add): void
    {
        if (($scene->config['lines'] ?? []) === []) {
            $add('blocker', 'narrative_empty', "المشهد السردي «{$scene->title}» بلا نص.", $scene->stable_key);
        }
    }

    protected function checkTransition(CinematicScene $scene, \Closure $add): void
    {
        if (trim((string) ($scene->config['title'] ?? '')) === '') {
            $add('blocker', 'transition_empty', "شاشة الانتقال «{$scene->title}» بلا عنوان.", $scene->stable_key);
        }
    }

    protected function checkPuzzle(CinematicScene $scene, \Closure $add): void
    {
        $reason = $this->puzzles->ineligibleReason($scene->puzzle);

        if ($reason !== null) {
            $add('blocker', 'puzzle_invalid', "مشهد الأحجية «{$scene->title}»: {$reason}", $scene->stable_key);
        }
    }

    protected function checkInteraction(CinematicScene $scene, ?CinematicSceneSolution $solution, \Closure $add): void
    {
        $public = (array) ($scene->config['interaction'] ?? []);
        $kind = (string) ($public['kind'] ?? '');

        if ($kind === '') {
            $add('blocker', 'interaction_missing', "مشهد «{$scene->title}» بلا تعريف تفاعل.", $scene->stable_key);

            return;
        }

        if ($solution === null) {
            $add('blocker', 'solution_missing', "مشهد «{$scene->title}» بلا حل محفوظ.", $scene->stable_key);

            return;
        }

        foreach ($this->engine->validate($kind, $public, (array) $solution->payload) as $error) {
            $add('blocker', 'interaction_invalid', "مشهد «{$scene->title}»: {$error}", $scene->stable_key);
        }

        foreach ((array) ($solution->payload['requires_scenes'] ?? []) as $required) {
            if (! CinematicScene::query()->where('revision_id', $scene->revision_id)->where('stable_key', $required)->exists()) {
                $add('blocker', 'interaction_requires_unknown', "مشهد «{$scene->title}» يشترط مشهدًا غير موجود ({$required}).", $scene->stable_key);
            }
        }
    }
}

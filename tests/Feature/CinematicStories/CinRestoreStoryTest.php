<?php

use App\Models\Cinematic\CinematicRevision;
use App\Models\Cinematic\CinematicScene;
use App\Models\Cinematic\CinematicStage;
use App\Models\Cinematic\CinematicStory;
use App\Services\Cinematic\CinematicStructure;
use App\Services\Cinematic\Demo\Stage1DemoInstaller;
use App\Services\Cinematic\Demo\Stage2ContentInstaller;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/_support.php';

/*
| PLM-5 - أمر الاستعادة الآمنة cinematic:restore-story لقصة «الصفحة التي لم تُكتب».
|  - RST-01: المعاينة الافتراضية لا تكتب شيئًا إطلاقًا (لا قصة ولا مراحل)، وتُعلن القوالب غير المسلَّمة دون أن تمنع، ومفتاح --link غير معرَّف يُرفض قبل أي كتابة.
|  - RST-02: التطبيق يبني المراحل 1-4 عبر المثبّتات القائمة، ويمرّر لكل مرحلة مفاتيح --link الخاصة بها فقط، ولا ينشر ولا يمس الاقتصاد.
|  - RST-03: إعادة التشغيل بعد النجاح idempotent: كل مرحلة مطابقة لقالبها تُتخطّى ولا يتغير أي صف.
|  - RST-04: مرحلة موجودة جزئية/مختلفة = تعارض يوقف السلسلة قبل أي كتابة (معاينة وتطبيقًا).
|  - RST-05: حالات شاذة: قصة بلا مرحلتها الأولى، قصة غير موجودة بعنوان غير افتراضي، إنتاج بلا تأكيد، علم مغلق، جدول غائب، --link بصيغة خاطئة.
|  - RST-06: قصة ناقصة المراحل 3-4: الاستئناف من النقص بالضبط، بلا مساس بما قبله.
*/

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(fn () => cin_seed());

test('RST-01: the default dry-run writes nothing at all, announces the not-yet-delivered templates without blocking on them, rejects an unknown --link key, and keeps the economy untouched', function () {
    $economy = cin_economy_snapshot();

    $this->artisan('cinematic:restore-story')
        ->expectsOutputToContain('معاينة فقط')
        ->expectsOutputToContain('قوالب لم تُسلَّم بعد: المراحل 5')
        ->assertExitCode(0);

    // مفتاح --link غير معرَّف في أي قالب متاح يُرفض قبل أي كتابة (حماية من الخطأ المطبعي).
    $this->artisan('cinematic:restore-story', ['--apply' => true, '--link' => ['typo_key=stage2_end']])->assertExitCode(1);

    expect(CinematicStory::query()->count())->toBe(0)->and(CinematicStage::query()->count())->toBe(0)
        ->and(CinematicScene::query()->count())->toBe(0)->and(cin_economy_snapshot())->toBe($economy);
});

test('RST-02: apply builds stages 1-4 through the existing installers, forwards each stage only its own --link keys, publishes nothing and touches no economy table', function () {
    $economy = cin_economy_snapshot();

    $this->artisan('cinematic:restore-story', ['--apply' => true, '--link' => ['seam_pending_stage2_end_approval=stage2_end', 'seam_pending_stage2_photo_card=stage2_photo_inspect']])
        ->expectsOutputToContain('وضع التطبيق الفعلي')
        ->assertExitCode(0);

    $story = CinematicStory::query()->where('slug', 'unwritten-page')->firstOrFail();
    $revision = $story->revisions()->firstOrFail();
    $keys = CinematicStage::query()->where('revision_id', $revision->id)->orderBy('position')->pluck('stable_key')->all();

    expect($keys)->toBe(['stage_1', 'stage_2', 'stage_3', 'stage_4'])
        ->and($revision->isEditable())->toBeTrue()
        ->and(CinematicRevision::query()->where('status', CinematicRevision::STATUS_PUBLISHED)->count())->toBe(0)
        ->and(cin_economy_snapshot())->toBe($economy);

    // الوصلة المعلّقة رُبطت بالمشهد الحقيقي الذي مُرّر بـ --link (لا مشهد وهمي).
    $gate = CinematicScene::query()->where('revision_id', $revision->id)->where('stable_key', 'stage3_corridor_video')->firstOrFail();
    expect($gate->unlock_rule['requires'] ?? [])->toBe(['stage2_end']);

    // لا وسائط مرتبطة (الربط مسار مستقل: cinematic:link-media).
    expect(CinematicStructure::scenes($revision)->filter(fn ($s) => $s->video_asset_id !== null || $s->poster_asset_id !== null)->count())->toBe(0);
});

test('RST-03: re-running after success is a no-op - every applied stage is skipped and not one row changes', function () {
    $this->artisan('cinematic:restore-story', ['--apply' => true, '--link' => ['seam_pending_stage2_end_approval=stage2_end', 'seam_pending_stage2_photo_card=stage2_photo_inspect']])->assertExitCode(0);

    $snapshot = [
        CinematicStory::query()->count(), CinematicRevision::query()->count(), CinematicStage::query()->count(),
        CinematicScene::query()->count(),
        md5((string) CinematicScene::query()->orderBy('id')->get()->toJson()),
    ];

    $this->artisan('cinematic:restore-story', ['--apply' => true, '--link' => ['seam_pending_stage2_end_approval=stage2_end', 'seam_pending_stage2_photo_card=stage2_photo_inspect']])
        ->expectsOutputToContain('موجودة ومطابقة للقالب')
        ->assertExitCode(0);

    expect([
        CinematicStory::query()->count(), CinematicRevision::query()->count(), CinematicStage::query()->count(),
        CinematicScene::query()->count(),
        md5((string) CinematicScene::query()->orderBy('id')->get()->toJson()),
    ])->toBe($snapshot);
});

test('RST-04: a half-present or altered stage is a conflict that stops the chain before any write - in preview and in apply', function () {
    app(Stage1DemoInstaller::class)->install();
    app(Stage2ContentInstaller::class)->install();
    $revision = CinematicStory::query()->where('slug', 'unwritten-page')->firstOrFail()->revisions()->firstOrFail();

    // مرحلة ثالثة يدوية بمشاهد لا تطابق القالب.
    $stub = cin_authoring()->addStage($revision, ['stable_key' => 'stage_3', 'title' => 'يدوية']);
    $chapter = cin_authoring()->addChapter($stub, ['stable_key' => 'ch_manual', 'title' => 'فصل يدوي']);
    cin_narrative($chapter, 'manual_scene');

    $before = [CinematicStage::query()->count(), CinematicScene::query()->count(), md5((string) CinematicScene::query()->orderBy('id')->get()->toJson())];

    $this->artisan('cinematic:restore-story')->assertExitCode(1);
    $this->artisan('cinematic:restore-story', ['--apply' => true, '--link' => ['seam_pending_stage2_end_approval=stage2_end']])->assertExitCode(1);

    expect([CinematicStage::query()->count(), CinematicScene::query()->count(), md5((string) CinematicScene::query()->orderBy('id')->get()->toJson())])->toBe($before)
        ->and(CinematicStage::query()->where('stable_key', 'stage_4')->count())->toBe(0);
});

test('RST-05: abnormal states fail safely - story without its stage 1, unknown custom slug, disabled flag, malformed --link', function () {
    // قصة موجودة بلا مرحلتها الأولى: لا يُعاد بناء شيء فوق بيانات مختلفة.
    $w = cin_story();
    $w['story']->forceFill(['slug' => 'unwritten-page'])->save();
    cin_authoring()->removeStage($w['stage']->fresh());
    $before = CinematicStage::query()->count();

    $this->artisan('cinematic:restore-story')->assertExitCode(1);
    $this->artisan('cinematic:restore-story', ['--apply' => true])->assertExitCode(1);
    expect(CinematicStage::query()->count())->toBe($before);

    // عنوان قصة غير افتراضي غير موجود: لا إنشاء نيابة عن المالك.
    $this->artisan('cinematic:restore-story', ['--story' => 'other-story'])->assertExitCode(1);

    // --link بصيغة خاطئة.
    $this->artisan('cinematic:restore-story', ['--apply' => true, '--link' => ['no_equals']])->assertExitCode(1);
    $this->artisan('cinematic:restore-story', ['--apply' => true, '--link' => ['=stage2_end']])->assertExitCode(1);

    // العلم مغلق.
    config(['cinematic_stories.enabled' => false]);
    $this->artisan('cinematic:restore-story', ['--apply' => true])->assertExitCode(1);
    config(['cinematic_stories.enabled' => true]);
});

test('RST-05b: production requires an explicit --yes-production before any write', function () {
    $this->app['env'] = 'production';

    $this->artisan('cinematic:restore-story', ['--apply' => true])->assertExitCode(1);
    expect(CinematicStory::query()->count())->toBe(0);

    // حتى المعاينة في الإنتاج لا تنشئ قصة من الصفر (حاجز البيئة في الخطة نفسها).
    $this->artisan('cinematic:restore-story')->assertExitCode(1);
    expect(CinematicStory::query()->count())->toBe(0);

    $this->app['env'] = 'testing';
});

test('RST-05c: a missing cinematic table stops the command with a migrate instruction and it never runs migrations itself', function () {
    Schema::drop('cinematic_scenes');

    $this->artisan('cinematic:restore-story')
        ->expectsOutputToContain('php artisan migrate')
        ->assertExitCode(1);

    expect(Schema::hasTable('cinematic_scenes'))->toBeFalse()->and(CinematicStory::query()->count())->toBe(0);
});

test('RST-06: when stages 1-2 exist the plan resumes exactly at stage 3 and applies only the missing ones', function () {
    app(Stage1DemoInstaller::class)->install();
    app(Stage2ContentInstaller::class)->install();
    $before = [CinematicStage::query()->count(), CinematicScene::query()->count()];

    $this->artisan('cinematic:restore-story', ['--apply' => true, '--link' => ['seam_pending_stage2_end_approval=stage2_end', 'seam_pending_stage2_photo_card=stage2_photo_inspect']])->assertExitCode(0);

    $story = CinematicStory::query()->where('slug', 'unwritten-page')->firstOrFail();
    $keys = CinematicStage::query()->where('revision_id', $story->revisions()->firstOrFail()->id)->pluck('stable_key')->all();

    // أُضيفت الثالثة والرابعة فقط: +2 مرحلة، و+30 مشهدًا (15+15)، والأولى والثانية لم تُمسّ.
    expect($keys)->toBe(['stage_1', 'stage_2', 'stage_3', 'stage_4'])
        ->and(CinematicStage::query()->count())->toBe($before[0] + 2)
        ->and(CinematicScene::query()->count())->toBe($before[1] + 30)
        ->and(CinematicStory::query()->count())->toBe(1);
});

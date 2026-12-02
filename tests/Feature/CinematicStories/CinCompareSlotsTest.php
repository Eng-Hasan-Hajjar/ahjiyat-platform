<?php

use App\Models\Cinematic\CinematicMediaAsset;
use App\Models\Cinematic\CinematicScene;
use App\Models\Cinematic\CinematicSceneCompareSlot;
use App\Services\Cinematic\CinematicReadinessChecker;
use App\Services\Cinematic\Media\CinematicMediaService;

require_once __DIR__.'/_support.php';

/*
| PLM-6 - صورتا المقارنة (يمين/يسار) لمشاهد تفاعل «compare» عبر جدول cinematic_scene_compare_slots.
|  - CMP-01: الحمولة الخادمية تحمل لكل جانب رابطًا موقَّعًا وتسمية نصية فقط - لا معرّف داخلي ولا مسار ولا حل.
|  - CMP-02: جانب بلا ملف جاهز (أُزيل ربطه/مسحوب) يصل url=null ولا يكسر الحمولة.
|  - CMP-03: قواعد التأليف: مشهد compare فقط، صورة جاهزة فقط، جانب right/left فقط، نسخة غير مقفلة، null يزيل الربط.
|  - CMP-04: ربط الصورتين لا يغيّر logic_hash (تقدّم اللاعبين لا يُمسّ)، والمسودة الجديدة تستنسخ الخانتين.
|  - CMP-05: الجاهزية: جانب واحد فقط = مانع compare_image_incomplete، جانب مسحوب = مانع compare_image_retired، بلا صور = تنبيه.
|  - CMP-06: عقد الهجرة: جدول مستقل بلا Schema::table/rename (توافق COMPAT-04).
*/

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

if (! function_exists('cmp_png_asset')) {
    /** صورة PNG حقيقية بلون مميز (محتوى مختلف = بصمة مختلفة = أصل مستقل). */
    function cmp_png_asset(string $originalName, int $r, int $g, int $b): CinematicMediaAsset
    {
        $im = imagecreatetruecolor(32, 32);
        imagefill($im, 0, 0, (int) imagecolorallocate($im, $r, $g, $b));
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cmp-'.bin2hex(random_bytes(6)).'.png';
        imagepng($im, $path);
        imagedestroy($im);
        register_shutdown_function(static fn () => @unlink($path));

        return app(CinematicMediaService::class)->ingest($path, 'poster', $originalName)['asset'];
    }

    /** قصة منشورة بمشهد مقارنة واحد موسوم بخانتي الصور. @return array<string, mixed> */
    function cmp_story(bool $right = true, bool $left = true): array
    {
        $w = cin_story();
        [$public, $solution] = cin_defs()['compare'];
        $public['compare_images'] = ['right' => ['label' => 'مخطط المكتبة'], 'left' => ['label' => 'صورة المشهد']];
        $scene = cin_interaction($w['chapter'], 'cmp_scene', $public, $solution);

        $rightAsset = $right ? cmp_png_asset('plan.png', 200, 30, 30) : null;
        $leftAsset = $left ? cmp_png_asset('scene.png', 30, 30, 200) : null;

        if ($rightAsset !== null) {
            cin_authoring()->setCompareImage($scene->fresh(), 'right', $rightAsset);
        }

        if ($leftAsset !== null) {
            cin_authoring()->setCompareImage($scene->fresh(), 'left', $leftAsset);
        }

        $live = cin_publish($w['revision']);

        return $w + ['scene' => $scene->fresh(), 'live' => $live, 'right' => $rightAsset, 'left' => $leftAsset];
    }
}

beforeEach(fn () => cin_seed());

test('CMP-01: the payload carries a signed url plus the label for each side - nothing else, and no trace of the solution', function () {
    $w = cmp_story();
    $r = $this->actingAs(cin_user())->postJson('/cinematic/'.$w['story']->slug.'/scenes/'.$w['scene']->public_id.'/start')->assertOk();

    $imgs = $r->json('scene.interaction.compare_images');
    expect($imgs['right']['label'])->toBe('مخطط المكتبة')->and($imgs['left']['label'])->toBe('صورة المشهد')
        ->and($imgs['right']['url'])->toBeString()->toContain('/cinematic/media/')->toContain('signature=')->toContain('expires=')
        ->and($imgs['left']['url'])->toBeString()->toContain('/cinematic/media/');

    foreach (['right', 'left'] as $side) {
        expect(array_keys($imgs[$side]))->toBe(['label', 'url']);
    }

    // الرابط يخدم الصورة فعلًا لصاحبه فقط.
    $this->actingAs(cin_user())->get($imgs['right']['url'])->assertForbidden();

    // لا معرّف داخلي ولا مسار تخزين ولا إجابة صحيحة في الحمولة كلها (المعرّف العام في مسار الرابط مقصود: هو عنوان الوسيط العام).
    $json = (string) json_encode($r->json('scene'), JSON_UNESCAPED_UNICODE);
    expect($json)->not->toContain('asset_id')->not->toContain('"correct"')->not->toContain('sha256')->not->toContain('"path"');
});

test('CMP-02: a side without a ready file arrives as url null - the payload never breaks', function () {
    // جانب أُزيل ربطه بعد النشر (تبديل الوسائط مسموح على المنشورة): url=null ولا رابط مكسور.
    $w = cmp_story();
    cin_authoring()->setCompareImage($w['scene'], 'left', null);
    $r = $this->actingAs(cin_user())->postJson('/cinematic/'.$w['story']->slug.'/scenes/'.$w['scene']->public_id.'/start')->assertOk();
    $imgs = $r->json('scene.interaction.compare_images');
    expect($imgs['right']['url'])->toBeString()->and($imgs['left']['url'])->toBeNull();

    // جانب مسحوب بعد النشر: url=null أيضًا.
    $w2 = cmp_story();
    app(CinematicMediaService::class)->retire($w2['left']->fresh());
    $r2 = $this->actingAs(cin_user())->postJson('/cinematic/'.$w2['story']->slug.'/scenes/'.$w2['scene']->public_id.'/start')->assertOk();
    $imgs2 = $r2->json('scene.interaction.compare_images');
    expect($imgs2['left']['url'])->toBeNull()->and($imgs2['right']['url'])->toBeString();
});

test('CMP-03: authoring rules - compare scenes only, ready posters only, right/left only, unlocked revision only, null unlinks', function () {
    $w = cin_story();
    [$public, $solution] = cin_defs()['compare'];
    $compare = cin_interaction($w['chapter'], 'cmp_scene', $public, $solution);
    $narrative = cin_narrative($w['chapter'], 'narr_x');
    $poster = cmp_png_asset('plan.png', 10, 200, 10);
    $video = cin_video_asset();

    expect(cin_reason(fn () => cin_authoring()->setCompareImage($narrative, 'right', $poster)))->toBe('scene_type')
        ->and(cin_reason(fn () => cin_authoring()->setCompareImage($compare->fresh(), 'right', $video)))->toBe('media_not_ready')
        ->and(cin_reason(fn () => cin_authoring()->setCompareImage($compare->fresh(), 'middle', $poster)))->toBe('side_invalid');

    cin_authoring()->setCompareImage($compare->fresh(), 'right', $poster);
    expect($compare->fresh()->compareRight?->id)->toBe($poster->id);

    // null يزيل الربط.
    cin_authoring()->setCompareImage($compare->fresh(), 'right', null);
    expect($compare->fresh()->compareRight)->toBeNull()->and(CinematicSceneCompareSlot::query()->count())->toBe(0);

    // النسخة المنشورة تقبل تبديل الوسائط (سياسة replaceMedia نفسها)، والمستبدلة ترفض.
    cin_authoring()->setCompareImage($compare->fresh(), 'right', $poster);
    cin_authoring()->setCompareImage($compare->fresh(), 'left', cmp_png_asset('scene.png', 10, 10, 200));
    $live = cin_publish($w['revision']);
    $oldScene = $compare->fresh();
    $newPoster = cmp_png_asset('plan-v2.png', 90, 90, 10);
    cin_authoring()->setCompareImage($oldScene, 'right', $newPoster);
    expect($oldScene->fresh()->compareRight?->id)->toBe($newPoster->id);

    $draft = cin_authoring()->createDraft($w['story'], $w['admin'], $live);
    cin_publish($draft);
    expect(cin_reason(fn () => cin_authoring()->setCompareImage($oldScene->fresh(), 'left', null)))->toBe('revision_locked');
});

test('CMP-04: linking the pair never touches logic_hash, and a new draft inherits both slots pointing at the same assets', function () {
    $w = cin_story();
    [$public, $solution] = cin_defs()['compare'];
    $compare = cin_interaction($w['chapter'], 'cmp_scene', $public, $solution);
    $hashBefore = $compare->fresh()->logic_hash;

    $right = cmp_png_asset('plan.png', 1, 2, 3);
    $left = cmp_png_asset('scene.png', 4, 5, 6);
    cin_authoring()->setCompareImage($compare->fresh(), 'right', $right);
    cin_authoring()->setCompareImage($compare->fresh(), 'left', $left);

    expect($compare->fresh()->logic_hash)->toBe($hashBefore);

    $live = cin_publish($w['revision']);
    $draft = cin_authoring()->createDraft($w['story'], $w['admin'], $live);
    $cloned = CinematicScene::query()->where('revision_id', $draft->id)->where('stable_key', 'cmp_scene')->firstOrFail();

    expect($cloned->id)->not->toBe($compare->id)
        ->and($cloned->compareRight?->id)->toBe($right->id)
        ->and($cloned->compareLeft?->id)->toBe($left->id);
});

test('CMP-05: readiness - one side only is a blocker, a retired side is a blocker, no images at all is a warning, a complete pair is clean', function () {
    $readiness = fn ($revision) => app(CinematicReadinessChecker::class)->check($revision);
    $codes = fn ($r) => collect($r['blockers'])->pluck('code')->all();
    $warns = fn ($r) => collect($r['warnings'])->pluck('code')->all();

    // جانب واحد فقط.
    $w = cin_story();
    [$public, $solution] = cin_defs()['compare'];
    $compare = cin_interaction($w['chapter'], 'cmp_scene', $public, $solution);
    cin_authoring()->setCompareImage($compare->fresh(), 'right', cmp_png_asset('plan.png', 7, 7, 7));

    $r = $readiness($w['revision']->fresh());
    expect($codes($r))->toContain('compare_image_incomplete')->and($r['ok'])->toBeFalse();

    // اكتمال الزوج يزيل المانع.
    cin_authoring()->setCompareImage($compare->fresh(), 'left', cmp_png_asset('scene.png', 8, 8, 8));
    $r = $readiness($w['revision']->fresh());
    expect($codes($r))->not->toContain('compare_image_incomplete')->not->toContain('compare_image_retired');

    // جانب مسحوب ⇒ مانع.
    app(CinematicMediaService::class)->retire($compare->fresh()->compareLeft);
    $r = $readiness($w['revision']->fresh());
    expect($codes($r))->toContain('compare_image_retired');

    // بلا صور إطلاقًا ⇒ تنبيه لا مانع (يمكن الاكتفاء بنص المقارنة).
    $w2 = cin_story();
    cin_interaction($w2['chapter'], 'cmp_scene', $public, $solution);
    $r2 = $readiness($w2['revision']->fresh());
    expect($warns($r2))->toContain('scene_image_missing')->and($codes($r2))->not->toContain('compare_image_incomplete');
});

test('CMP-06: the migration contract - a standalone table, no Schema::table/rename on cinematic tables (COMPAT-04)', function () {
    $file = (string) file_get_contents(database_path('migrations/2026_12_29_000001_create_cinematic_scene_compare_slots_table.php'));

    expect($file)->toContain("Schema::create('cinematic_scene_compare_slots'")
        ->toContain("dropIfExists('cinematic_scene_compare_slots')")
        ->not->toContain('Schema::table(')->not->toContain('Schema::rename(');

    // العلاقات: حذف المشهد يحذف خاناته، وسحب الأصل يصفّر الخانة (لا حذف مشهد).
    expect($file)->toContain('cascadeOnDelete')->toContain('nullOnDelete')->toContain("unique(['scene_id', 'side']");
});

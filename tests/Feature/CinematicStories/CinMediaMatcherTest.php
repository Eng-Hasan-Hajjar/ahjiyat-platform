<?php

use App\Models\Cinematic\CinematicMediaAsset;
use App\Models\Cinematic\CinematicScene;
use App\Services\Cinematic\Media\CinematicMediaMatcher;
use App\Services\Cinematic\Media\CinematicMediaService;

require_once __DIR__.'/_support.php';

/*
| PLM-7 - مطابقة وربط وسائط القصة (CinematicMediaMatcher + أمر cinematic:link-media).
|  - MM-01: الجدول الفارغ المسلَّم صالح («لم تُسلَّم الوسائط بعد»)، وجدول غائب/فاسد يُرفض بسبب واضح.
|  - MM-02: صفوف ناقصة/بأدوار أو خانات غير صالحة تُعلَّم invalid_row ولا تُقترح.
|  - MM-03: المطابقة التامة (اسم + دور + جاهز) تقترح الربط، والتطبيق يربط فعلًا، وإعادة التشغيل already_ok بلا تغيير.
|  - MM-04: ربط قائم بملف مختلف = conflict يُترك للمالك؛ لا استبدال آلي أبدًا.
|  - MM-05: تعدد ملفات بالاسم نفسه ببصمات مختلفة = ambiguous بلا اختيار عشوائي، وتحديد sha256 في الصف يحسمه.
|  - MM-06: ملف واحد لا يُقترح لمشهدين في التشغيلة نفسها (duplicate_use).
|  - MM-07: ملف مسحوب (retired) لا يُقترح أبدًا، وبصمة غير موجودة = missing.
|  - MM-08: خانتا المقارنة (right/left) تربطان عبر setCompareImage وتُرفضان على مشهد غير compare أو بدور غير poster.
|  - MM-09: الإنتاج يتطلب تأكيدًا صريحًا، والأمر dry-run بلا كتابة ثم --apply يربط، ولا شيء يمس الاقتصاد أو النشر.
*/

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

if (! function_exists('mm_manifest')) {
    /** يكتب جدول وسائط مؤقتًا ويعيد مساره. @param list<array<string, mixed>> $rows */
    function mm_manifest(array $rows): string
    {
        return cin_tmp((string) json_encode(['format' => 'yasmin-media-manifest/1', 'story_slug' => 'unwritten-page', 'rows' => $rows], JSON_UNESCAPED_UNICODE), 'json');
    }

    /** مشهد فيديو بانتظار وسيطه (بلا ملف مربوط). */
    function mm_video_scene(object $chapter, string $key): CinematicScene
    {
        return cin_authoring()->addScene($chapter, [
            'type' => 'video', 'title' => 'فيديو '.$key, 'stable_key' => $key, 'awaiting_media' => true,
            'config' => ['transcript' => [['speaker' => 'ياسمين', 'text' => 'حوار '.$key]]],
        ]);
    }

    /** ملف فيديو جاهز باسم أصلي ومدة محددين (مدة مختلفة = بصمة مختلفة). */
    function mm_named_video(string $originalName, int $durationMs = 2000): CinematicMediaAsset
    {
        $path = cin_tmp(cin_synthetic_mp4(['duration' => $durationMs, 'timescale' => 1000]), 'mp4');

        return app(CinematicMediaService::class)->ingest($path, 'video', $originalName)['asset'];
    }

    function mm_row(string $scene, string $role, string $name, array $extra = []): array
    {
        return ['stage' => 1, 'chapter' => 1, 'scene' => $scene, 'role' => $role, 'name' => $name] + $extra;
    }

    function mm_matcher(): CinematicMediaMatcher
    {
        return app(CinematicMediaMatcher::class);
    }
}

beforeEach(fn () => cin_seed());

test('MM-01: the shipped empty manifest is valid (media not delivered yet), while a missing or malformed manifest is refused with a clear reason', function () {
    $w = cin_story();

    $plan = mm_matcher()->plan($w['story']->slug);
    expect($plan['rows'])->toBe([])->and($plan['counts']['total'])->toBe(0)->and($plan['problems'])->toBe([]);

    expect(cin_reason(fn () => CinematicMediaMatcher::manifest(sys_get_temp_dir().'/no-such-manifest.json')))->toBe('media_manifest_missing');
    expect(cin_reason(fn () => CinematicMediaMatcher::manifest(cin_tmp('{"format":"other"}', 'json'))))->toBe('media_manifest_invalid');
    expect(cin_reason(fn () => CinematicMediaMatcher::manifest(cin_tmp('not json', 'json'))))->toBe('media_manifest_invalid');
});

test('MM-02: rows with an empty name, an unknown role or a compare slot carrying a non-poster are invalid and never proposed', function () {
    $w = cin_story();
    mm_video_scene($w['chapter'], 'vid_a');
    $path = mm_manifest([
        mm_row('vid_a', 'video', ''),
        mm_row('vid_a', 'voice', 'clip.mp4'),
        mm_row('vid_a', 'video', 'clip.mp4', ['slot' => 'right']),
    ]);

    $plan = mm_matcher()->plan($w['story']->slug, $path);

    expect(collect($plan['rows'])->pluck('status')->all())->toBe(['invalid_row', 'invalid_row', 'invalid_row'])
        ->and($plan['counts']['invalid_row'])->toBe(3)->and($plan['counts']['proposed'] ?? 0)->toBe(0);
});

test('MM-03: an exact name+role match on a ready asset is proposed, apply links it through the authoring service, and a re-run reports already_ok and changes nothing', function () {
    $w = cin_story();
    $scene = mm_video_scene($w['chapter'], 'vid_a');
    $asset = mm_named_video('clip.mp4');
    $path = mm_manifest([mm_row('vid_a', 'video', 'clip.mp4')]);
    $economy = cin_economy_snapshot();

    $plan = mm_matcher()->plan($w['story']->slug, $path);
    expect($plan['rows'][0]['status'])->toBe('proposed')->and($plan['rows'][0]['matched']['public_id'])->toBe($asset->public_id)
        ->and($scene->fresh()->video_asset_id)->toBeNull();

    $result = mm_matcher()->apply($w['story']->slug, false, $path);
    expect($result['applied'])->toBe(1)->and($scene->fresh()->video_asset_id)->toBe($asset->id)
        ->and($scene->fresh()->awaiting_media)->toBeFalse();

    $again = mm_matcher()->plan($w['story']->slug, $path);
    expect($again['rows'][0]['status'])->toBe('already_ok');
    expect(mm_matcher()->apply($w['story']->slug, false, $path)['applied'])->toBe(0);
    expect(cin_economy_snapshot())->toBe($economy);
});

test('MM-04: an existing link to a differently named file is a conflict left to the owner - apply never replaces it', function () {
    $w = cin_story();
    $scene = mm_video_scene($w['chapter'], 'vid_a');
    $current = mm_named_video('a.mp4', 2000);
    mm_named_video('b.mp4', 3333);
    cin_authoring()->replaceMedia($scene->fresh(), 'video', $current);

    $path = mm_manifest([mm_row('vid_a', 'video', 'b.mp4')]);
    $plan = mm_matcher()->plan($w['story']->slug, $path);

    expect($plan['rows'][0]['status'])->toBe('conflict')->and($plan['rows'][0]['action'])->toBe('review_manually')
        ->and($plan['rows'][0]['current'])->toBe('a.mp4');

    expect(mm_matcher()->apply($w['story']->slug, false, $path)['applied'])->toBe(0);
    expect($scene->fresh()->video_asset_id)->toBe($current->id);
});

test('MM-05: same-name files with different hashes are ambiguous (no random pick, hash prefixes shown), and a sha256 in the row settles it deterministically', function () {
    $w = cin_story();
    mm_video_scene($w['chapter'], 'vid_a');
    $one = mm_named_video('dup.mp4', 2000);
    $two = mm_named_video('dup.mp4', 4444);

    $path = mm_manifest([mm_row('vid_a', 'video', 'dup.mp4')]);
    $row = mm_matcher()->plan($w['story']->slug, $path)['rows'][0];

    expect($row['status'])->toBe('ambiguous')->and($row['action'])->toBe('review_manually')
        ->and($row['note'])->toContain(mb_substr($one->sha256, 0, 8))->toContain(mb_substr($two->sha256, 0, 8));

    // التحديد بالبصمة يحسم الالتباس ويربط الملف المقصود بالضبط.
    $fixed = mm_manifest([mm_row('vid_a', 'video', 'dup.mp4', ['sha256' => $two->sha256])]);
    $row = mm_matcher()->plan($w['story']->slug, $fixed)['rows'][0];
    expect($row['status'])->toBe('proposed')->and($row['matched']['public_id'])->toBe($two->public_id);

    mm_matcher()->apply($w['story']->slug, false, $fixed);
    expect(CinematicScene::query()->where('stable_key', 'vid_a')->firstOrFail()->video_asset_id)->toBe($two->id);
});

test('MM-06: one file is never proposed to two scenes in the same run', function () {
    $w = cin_story();
    mm_video_scene($w['chapter'], 'vid_a');
    mm_video_scene($w['chapter'], 'vid_b');
    mm_named_video('shared.mp4');

    $plan = mm_matcher()->plan($w['story']->slug, mm_manifest([mm_row('vid_a', 'video', 'shared.mp4'), mm_row('vid_b', 'video', 'shared.mp4')]));

    expect($plan['rows'][0]['status'])->toBe('proposed')->and($plan['rows'][1]['status'])->toBe('duplicate_use')
        ->and($plan['rows'][1]['action'])->toBe('review_manually');
});

test('MM-07: a retired asset is never proposed, a wrong hash means missing, and an unknown scene key is scene_missing', function () {
    $w = cin_story();
    mm_video_scene($w['chapter'], 'vid_a');
    $retired = mm_named_video('old.mp4');
    app(CinematicMediaService::class)->retire($retired);

    $path = mm_manifest([
        mm_row('vid_a', 'video', 'old.mp4'),
        mm_row('vid_a', 'video', 'ghost.mp4', ['sha256' => str_repeat('0', 64)]),
        mm_row('no_such_scene', 'video', 'old.mp4'),
    ]);
    $statuses = collect(mm_matcher()->plan($w['story']->slug, $path)['rows'])->pluck('status')->all();

    expect($statuses)->toBe(['missing', 'missing', 'scene_missing']);
});

test('MM-08: compare slots link through setCompareImage, refuse a non-compare scene, and refuse a non-poster role', function () {
    $w = cin_story();
    [$public, $solution] = cin_defs()['compare'];
    $public['compare_images'] = ['right' => ['label' => 'المخطط'], 'left' => ['label' => 'المشهد']];
    $compare = cin_interaction($w['chapter'], 'cmp_a', $public, $solution);
    mm_video_scene($w['chapter'], 'vid_a');

    $poster = app(CinematicMediaService::class)->ingest(cin_tiny_png(), 'poster', 'right.png')['asset'];

    // خانة مقارنة على مشهد فيديو: صف غير صالح.
    $bad = mm_matcher()->plan($w['story']->slug, mm_manifest([mm_row('vid_a', 'poster', 'right.png', ['slot' => 'right'])]));
    expect($bad['rows'][0]['status'])->toBe('invalid_row');

    // خانة مقارنة على مشهد مقارنة: تُقترح وتُطبَّق عبر خانة المقارنة لا عمود الملصق.
    $path = mm_manifest([mm_row('cmp_a', 'poster', 'right.png', ['slot' => 'right'])]);
    $row = mm_matcher()->plan($w['story']->slug, $path)['rows'][0];
    expect($row['status'])->toBe('proposed');

    mm_matcher()->apply($w['story']->slug, false, $path);
    $compare = $compare->fresh();
    expect($compare->compareRight?->id)->toBe($poster->id)->and($compare->compareLeft)->toBeNull()->and($compare->poster_asset_id)->toBeNull();
});

test('MM-09: the command previews without writing, applies with --apply, requires explicit confirmation in production, and touches neither economy nor publishing state', function () {
    $w = cin_story();
    $scene = mm_video_scene($w['chapter'], 'vid_a');
    $asset = mm_named_video('clip.mp4');
    $path = mm_manifest([mm_row('vid_a', 'video', 'clip.mp4')]);
    $economy = cin_economy_snapshot();

    // معاينة: لا كتابة.
    $this->artisan('cinematic:link-media', ['--story' => $w['story']->slug, '--manifest' => $path])
        ->expectsOutputToContain('معاينة فقط')->assertExitCode(0);
    expect($scene->fresh()->video_asset_id)->toBeNull();

    // الإنتاج يتطلب تأكيدًا صريحًا.
    $this->app['env'] = 'production';
    $this->artisan('cinematic:link-media', ['--story' => $w['story']->slug, '--manifest' => $path, '--apply' => true])->assertExitCode(1);
    expect($scene->fresh()->video_asset_id)->toBeNull();
    $this->app['env'] = 'testing';

    // تطبيق.
    $this->artisan('cinematic:link-media', ['--story' => $w['story']->slug, '--manifest' => $path, '--apply' => true])->assertExitCode(0);
    expect($scene->fresh()->video_asset_id)->toBe($asset->id)
        ->and($w['revision']->fresh()->isEditable())->toBeTrue()
        ->and(cin_economy_snapshot())->toBe($economy);

    // جدول غائب ⇒ فشل واضح بلا كتابة.
    $this->artisan('cinematic:link-media', ['--manifest' => sys_get_temp_dir().'/nope.json'])->assertExitCode(1);
});

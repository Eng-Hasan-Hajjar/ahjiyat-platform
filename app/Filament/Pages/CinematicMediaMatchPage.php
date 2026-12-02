<?php

namespace App\Filament\Pages;

use App\Services\Cinematic\CinematicException;
use App\Services\Cinematic\Media\CinematicMediaMatcher;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Livewire\Attributes\Url;

/**
 * PLM-7 - «مطابقة وربط وسائط القصة»: يقارن جدول التسليم بملفات المكتبة المرفوعة ويعرض جدول معاينة كاملًا
 * (مرحلة/فصل/مشهد/نوع/اسم مطلوب/ملف مطابَق/حالة/إجراء مقترح) قبل أي حفظ. زر الاعتماد يطبّق المقترحات الآمنة فقط:
 * لا استبدال لربط قائم، ولا اختيار عشوائي بين مكررات، ولا ربط لمشهد غير مشهده. لا يظهر في التنقل — يُفتح من مكتبة الوسائط.
 */
class CinematicMediaMatchPage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-link';

    protected static ?string $title = 'مطابقة وربط وسائط القصة';

    protected static ?string $slug = 'cinematic-media-match';

    protected static string $view = 'filament.pages.cinematic-media-match';

    #[Url(as: 'story')]
    public ?string $story = null;

    public static function canAccess(): bool
    {
        return (bool) config('cinematic_stories.enabled') && (auth()->user()?->can('cinematic-stories.media') ?? false);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getMaxContentWidth(): MaxWidth|string|null
    {
        return MaxWidth::Full;
    }

    /** اعتماد المقترحات المعروضة: النقر بعد رؤية الجدول هو التأكيد الصريح (بصلاحية media). */
    public function apply(CinematicMediaMatcher $matcher): void
    {
        abort_unless(static::canAccess(), 403);

        try {
            $result = $matcher->apply($this->story ?: null, true);
        } catch (CinematicException $e) {
            Notification::make()->danger()->title('تعذّر الربط')->body($e->getMessage())->send();

            return;
        }

        Notification::make()->success()
            ->title('رُبطت '.$result['applied'].' وسيطًا')
            ->body('لم يُستبدل أي ربط قائم؛ الصفوف الملتبسة/المتعارضة بقيت للمراجعة اليدوية من محرّر المشهد.')
            ->send();
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        $matcher = app(CinematicMediaMatcher::class);
        $error = null;
        $plan = null;

        try {
            $plan = $matcher->plan($this->story ?: null);
        } catch (CinematicException $e) {
            $error = $e->getMessage();
        }

        return [
            'plan' => $plan,
            'error' => $error,
            'libraryUrl' => CinematicMediaLibraryPage::getUrl(),
            'statusLabels' => [
                'already_ok' => 'مربوط صحيحًا',
                'proposed' => 'سيُربط عند الاعتماد',
                'missing' => 'لم يُرفع بعد',
                'ambiguous' => 'ملتبس — مراجعة يدوية',
                'conflict' => 'تعارض — مراجعة يدوية',
                'scene_missing' => 'المشهد غير موجود',
                'invalid_row' => 'صف غير صالح',
                'duplicate_use' => 'ازدواج مقترح — مرفوض',
            ],
            'roleLabels' => ['video' => 'فيديو', 'poster' => 'صورة', 'subtitle' => 'ترجمة', 'audio' => 'صوت'],
            'slotLabels' => ['main' => 'أساسي', 'right' => 'يمين المقارنة', 'left' => 'يسار المقارنة'],
            'timingLabels' => ['before' => 'قبل الحل', 'after' => 'بعد الحل', 'any' => 'عام'],
        ];
    }
}

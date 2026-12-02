<?php

namespace App\Console\Commands;

use App\Services\Cinematic\CinematicException;
use App\Services\Cinematic\Media\CinematicMediaMatcher;
use Illuminate\Console\Command;

/**
 * PLM-7 - مطابقة وربط وسائط القصة من سطر الأوامر (نفس محرك زر «مطابقة وربط وسائط القصة» في لوحة الإدارة).
 * الافتراضي معاينة بلا كتابة؛ --apply يطبّق المقترحات الآمنة فقط (مطابقة اسم تامة + دور + حسم sha256)، ولا يستبدل ربطًا قائمًا أبدًا.
 */
class CinematicLinkMedia extends Command
{
    protected $signature = 'cinematic:link-media
        {--apply : تنفيذ الربط المقترح فعليًا (بدونه: معاينة فقط بلا أي كتابة)}
        {--story= : slug القصة المستهدفة (الافتراضي من جدول الوسائط: unwritten-page)}
        {--manifest= : مسار جدول وسائط بديل (للاختبار)}
        {--yes-production : تأكيد صريح للتشغيل في بيئة الإنتاج}';

    protected $description = 'PLM-7: مطابقة ملفات مكتبة الوسائط المرفوعة مع جدول تسليم القصة وربط ما تطابق تطابقًا مؤكدًا. معاينة افتراضية؛ لا استبدال لربط قائم ولا اختيار عشوائي بين مكررات.';

    public function handle(CinematicMediaMatcher $matcher): int
    {
        $slug = $this->option('story') ?: null;
        $manifestPath = $this->option('manifest') ?: null;

        try {
            $plan = $matcher->plan($slug, $manifestPath);
        } catch (CinematicException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($this->option('apply') ? 'وضع التطبيق (--apply).' : 'معاينة فقط — لم ولن يُكتب شيء بلا --apply.');
        $this->line('القصة: '.($plan['story']?->title ?? '—').' | النسخة المستهدفة: '.($plan['revision'] ? ($plan['revision']->isEditable() ? 'مسودة' : $plan['revision']->status).' رقم '.$plan['revision']->revision_number : '—'));

        foreach ($plan['problems'] as $problem) {
            $this->warn('  - '.$problem);
        }

        $labels = [
            'already_ok' => 'مربوط صحيحًا', 'proposed' => 'سيُربط', 'missing' => 'لم يُرفع',
            'ambiguous' => 'ملتبس — يدوي', 'conflict' => 'تعارض — يدوي', 'scene_missing' => 'مشهد غائب',
            'invalid_row' => 'صف غير صالح', 'duplicate_use' => 'ازدواج مقترح',
        ];

        foreach ($plan['rows'] as $row) {
            $this->line(sprintf(
                '  [%s] م%d/ف%d %s (%s%s): %s%s',
                $labels[$row['status']] ?? $row['status'],
                $row['stage'], $row['chapter'], $row['scene'], $row['role'],
                $row['slot'] !== 'main' ? '/'.$row['slot'] : '',
                $row['name'],
                $row['matched'] ? ' ⇐ '.$row['matched']['original_name'].' ('.$row['matched']['sha256_short'].')' : ''
            ));

            if ($row['note'] !== '' && $row['status'] !== 'already_ok') {
                $this->line('      '.$row['note']);
            }
        }

        $counts = $plan['counts'];
        $this->line('الخلاصة: مقترح '.($counts['proposed'] ?? 0).' | مربوط صحيحًا '.($counts['already_ok'] ?? 0).' | لم يُرفع '.($counts['missing'] ?? 0).' | ملتبس '.($counts['ambiguous'] ?? 0).' | تعارض '.($counts['conflict'] ?? 0).' | إجمالي '.$counts['total']);

        if (! $this->option('apply')) {
            if (($counts['proposed'] ?? 0) > 0) {
                $this->line('لتطبيق المقترحات أعد التشغيل مع --apply.');
            }

            return self::SUCCESS;
        }

        try {
            $result = $matcher->apply($slug, (bool) $this->option('yes-production'), $manifestPath);
        } catch (CinematicException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('رُبطت '.$result['applied'].' وسيطًا. لم يُستبدل أي ربط قائم، وبقيت الصفوف الملتبسة/المتعارضة للمراجعة اليدوية من محرّر المشهد.');

        return self::SUCCESS;
    }
}

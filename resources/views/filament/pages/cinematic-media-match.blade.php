<x-filament-panels::page>
    @php
        $d = $this->data();
        $plan = $d['plan'];
        $counts = $plan['counts'] ?? [];
    @endphp

    @include('filament.pages.partials.cinematic-admin-styles')

    <div class="cin-admin" data-cin-match-root>

        <div class="cin-card">
            <h3 class="cin-section-title">كيف تعمل المطابقة</h3>
            <ol class="cin-help" style="padding-inline-start:1.2rem;list-style:decimal">
                <li>ارفع ملفات الفيديو والصور من <a href="{{ $d['libraryUrl'] }}" data-cin-guard>مكتبة الوسائط</a> كما وصلتك (الاسم الأصلي يُحفظ كما هو).</li>
                <li>هذه الصفحة تقارن الأسماء والأدوار مع جدول تسليم القصة: <strong>تطابق الاسم التام + الدور</strong> شرط الاقتراح، والبصمة (SHA-256) تحسم المكررات — لا اختيار عشوائي.</li>
                <li>راجع الجدول ثم اضغط «اعتماد الربط المقترح». لا يُستبدل أي ربط قائم، والصفوف الملتبسة تبقى للمراجعة اليدوية من محرّر المشهد.</li>
            </ol>
        </div>

        @if ($d['error'])
            <div class="cin-note is-err" role="alert" data-match-error>{{ $d['error'] }}</div>
        @elseif ($plan === null)
            <div class="cin-note" role="status">تعذّر إعداد خطة المطابقة.</div>
        @else
            <div class="cin-card cin-row" style="justify-content:space-between;align-items:center" data-match-head>
                <div>
                    <strong>{{ $plan['story']?->title ?? 'القصة غير موجودة' }}</strong>
                    @if ($plan['revision'])
                        <span class="cin-help">— النسخة المستهدفة: {{ $plan['revision']->isEditable() ? 'مسودة' : 'منشورة' }} رقم {{ $plan['revision']->revision_number }}</span>
                    @endif
                    <div class="cin-help">
                        مقترح: {{ $counts['proposed'] ?? 0 }} · مربوط صحيحًا: {{ $counts['already_ok'] ?? 0 }} · لم يُرفع: {{ $counts['missing'] ?? 0 }} · ملتبس: {{ $counts['ambiguous'] ?? 0 }} · تعارض: {{ $counts['conflict'] ?? 0 }} · إجمالي الصفوف: {{ $counts['total'] ?? 0 }}
                    </div>
                    @foreach ($plan['problems'] as $problem)
                        <div class="cin-note is-err">{{ $problem }}</div>
                    @endforeach
                </div>
                <div class="cin-row">
                    <a href="{{ $d['libraryUrl'] }}" class="cin-btn" data-cin-guard>مكتبة الوسائط</a>
                    <button type="button" class="cin-btn cin-btn-primary" wire:click="apply" wire:loading.attr="disabled" wire:target="apply"
                            @disabled(($counts['proposed'] ?? 0) === 0)
                            wire:confirm="سيُربط {{ $counts['proposed'] ?? 0 }} وسيطًا بالمشاهد المقابلة كما في الجدول. لا يُستبدل أي ربط قائم. متابعة؟"
                            data-match-apply>
                        اعتماد الربط المقترح ({{ $counts['proposed'] ?? 0 }})
                    </button>
                </div>
            </div>

            @if (($counts['total'] ?? 0) === 0)
                <div class="cin-note" role="status" data-match-empty>جدول الوسائط فارغ حاليًا؛ يُملأ من حزم الوسائط المسلَّمة ثم تعود هذه الصفحة بالمقترحات.</div>
            @else
                <div class="cin-card" style="overflow-x:auto">
                    <table class="cin-table" data-match-table>
                        <thead>
                            <tr>
                                <th>المرحلة</th><th>الفصل</th><th>المشهد</th><th>النوع</th><th>الاسم المطلوب</th>
                                <th>التوقيت</th><th>الملف المطابَق</th><th>الحالة</th><th>الإجراء المقترح</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($plan['rows'] as $row)
                                <tr class="{{ in_array($row['status'], ['conflict', 'ambiguous', 'duplicate_use'], true) ? 'is-warn' : ($row['status'] === 'proposed' ? 'is-ok' : '') }}">
                                    <td>{{ $row['stage'] }}</td>
                                    <td>{{ $row['chapter'] }}</td>
                                    <td>{{ $row['scene_title'] ?? $row['scene'] }} <span class="cin-key">{{ $row['scene'] }}</span></td>
                                    <td>{{ $d['roleLabels'][$row['role']] ?? $row['role'] }}@if ($row['slot'] !== 'main') — {{ $d['slotLabels'][$row['slot']] }} @endif</td>
                                    <td class="cin-ltr" dir="ltr">{{ $row['name'] }}</td>
                                    <td>{{ $d['timingLabels'][$row['timing']] ?? $row['timing'] }}</td>
                                    <td>
                                        @if ($row['matched'])
                                            <span class="cin-ltr" dir="ltr">{{ $row['matched']['original_name'] }}</span>
                                            <span class="cin-key" dir="ltr">sha:{{ $row['matched']['sha256_short'] }}</span>
                                        @elseif ($row['current'])
                                            <span class="cin-ltr" dir="ltr">{{ $row['current'] }}</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>{{ $d['statusLabels'][$row['status']] ?? $row['status'] }}</td>
                                    <td>{{ $row['action'] === 'link' ? 'ربط' : ($row['action'] === 'review_manually' ? 'مراجعة يدوية' : 'لا شيء') }}</td>
                                </tr>
                                @if ($row['note'] !== '')
                                    <tr><td colspan="9" class="cin-help">{{ $row['note'] }}</td></tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>

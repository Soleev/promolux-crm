@php
    $untilLabel = \Carbon\Carbon::parse($until)->format('d.m.Y');

    $periodLabel = $from
        ? \Carbon\Carbon::parse($from)->format('d.m.Y') . ' — ' . $untilLabel
        : 'За всё время по ' . $untilLabel;

    $indicators = [
        'sfp_remaining' => [
            'label' => 'Остаток к получению от SFP',
            'caption' => 'На ' . $untilLabel,
        ],
        'sfp_paid' => [
            'label' => 'Получено от SFP',
            'caption' => $periodLabel,
        ],
        'manager_remaining' => [
            'label' => 'Остаток к выплате менеджерам',
            'caption' => 'На ' . $untilLabel,
        ],
        'manager_paid' => [
            'label' => 'Выплачено менеджерам',
            'caption' => $periodLabel,
        ],
    ];
@endphp

<x-filament::section heading="Выплаты и остатки">
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        @foreach($indicators as $key => $indicator)
            <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                <div class="text-sm text-gray-600 dark:text-gray-400">
                    {{ $indicator['label'] }}
                </div>

                <div class="mt-2 text-xl font-semibold tabular-nums">
                    {{ \App\Services\Money::display($totals[$key]) }}
                </div>

                <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ $indicator['caption'] }}
                </div>
            </div>
        @endforeach
    </div>

    <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
        Суммы выплат учитывают сторнирования.
        Остатки рассчитаны на конечную дату периода.
    </p>
</x-filament::section>
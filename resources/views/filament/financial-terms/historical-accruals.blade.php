<div class="space-y-4">
    <p class="text-sm text-gray-500 dark:text-gray-400">
        Оплата № {{ $record->id }} · {{ $record->paid_at?->format('d.m.Y') }} · {{ \App\Services\Money::display($record->amount_minor) }}.
        Заказ {{ $record->order?->number ?? 'не найден' }}.
    </p>

    @if($preview['reason'])
        <x-filament::section>
            <x-slot name="heading">Автоматическое начисление недоступно</x-slot>
            <p class="text-sm text-gray-700 dark:text-gray-300">{{ $preview['reason'] }}</p>
        </x-filament::section>
    @else
        <x-filament::section>
            <x-slot name="heading">Предварительный расчёт</x-slot>
            <dl class="space-y-4">
                @foreach($preview['rows'] as $row)
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <dt class="text-sm">
                            <p class="font-medium text-gray-950 dark:text-white">{{ $recipients[$row['beneficiary_id']] ?? 'Получатель не найден' }}</p>
                            <p class="text-gray-500 dark:text-gray-400">{{ \App\Filament\CrmForms::kindLabels()[$row['kind']] }} · {{ \App\Filament\CrmForms::rateLabel($row['rate_bps']) }}</p>
                        </dt>
                        <dd class="text-sm font-semibold tabular-nums text-gray-950 dark:text-white">{{ \App\Services\Money::display($row['amount_minor']) }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-filament::section>
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Начисления относятся к исходной дате оплаты {{ $record->paid_at?->format('d.m.Y') }}.
            Отчёты и остатки за прошлые периоды изменятся. Дата подтверждения, автор и основание будут сохранены отдельно в журнале событий.
        </p>
    @endif
</div>

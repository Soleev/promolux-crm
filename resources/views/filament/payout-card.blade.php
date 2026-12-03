<div class="space-y-4">
    <x-filament::section heading="Информация о выплате">
        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">

            @if($owner)
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">
                        Плательщик
                    </dt>
                    <dd class="font-medium">
                        {{ \App\Services\PayoutDistribution::payerLabel($payout->payer) }}
                    </dd>
                </div>
            @endif

            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">
                    Фактический получатель
                </dt>
                <dd class="font-medium">
                    {{ $payout->recipient->name }}
                </dd>
            </div>

            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">
                    Дата выплаты
                </dt>
                <dd class="font-medium">
                    {{ $payout->paid_at->format('d.m.Y') }}
                </dd>
            </div>

            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">
                    Сумма выплаты
                </dt>
                <dd class="text-xl font-semibold">
                    {{ \App\Services\Money::display($payout->amount_minor) }}
                </dd>
            </div>

            @if($owner && $payout->notes)
                <div class="sm:col-span-2">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">
                        Примечание
                    </dt>
                    <dd>{{ $payout->notes }}</dd>
                </div>
            @endif

        </dl>
    </x-filament::section>

    @if($owner)
        <x-filament::section
            :heading="'Погашенные начисления (' . $rows->total() . ')'"
        >
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-gray-50 dark:bg-white/5">
                        <tr>
                            <th class="px-3 py-3">Начисление</th>
                            <th class="px-3 py-3">Клиент</th>
                            <th class="px-3 py-3">Заказ</th>
                            <th class="px-3 py-3 text-right">Погашено</th>
                        </tr>
                    </thead>

                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @forelse($rows as $row)
                            <tr wire:key="allocation-{{ $row->id }}">
                                <td class="px-3 py-3">
                                    № {{ $row->accrual_id }}
                                </td>
                                <td class="px-3 py-3">
                                    {{ $row->accrual->payment->order->client->name }}
                                </td>
                                <td class="px-3 py-3">
                                    @php
                                        $number = $row->accrual->payment->order->number;
                                    @endphp

                                    <span title="{{ $number }}" class="cursor-help">
                                        {{ strlen($number) > 16
                                            ? substr($number, 0, 5) . '…' . substr($number, -8)
                                            : $number }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-right font-medium">
                                    {{ \App\Services\Money::display($row->amount_minor) }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-3 py-6 text-center text-gray-500">
                                    Нет записей о погашении
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if($rows->hasPages())
                <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <div class="text-sm text-gray-500 dark:text-gray-400">
                        Записи {{ $rows->firstItem() }}–{{ $rows->lastItem() }}
                        из {{ $rows->total() }}.
                        Страница {{ $rows->currentPage() }}
                        из {{ $rows->lastPage() }}
                    </div>

                    <div class="flex gap-2">
                        <x-filament::button
                            type="button"
                            color="gray"
                            size="sm"
                            wire:click="previousPage('payoutAllocations')"
                            :disabled="$rows->onFirstPage()"
                        >
                            Назад
                        </x-filament::button>

                        <x-filament::button
                            type="button"
                            color="gray"
                            size="sm"
                            wire:click="nextPage('payoutAllocations')"
                            :disabled="! $rows->hasMorePages()"
                        >
                            Далее
                        </x-filament::button>
                    </div>
                </div>
            @endif
        </x-filament::section>

        @include('filament.activity-list', ['events' => $events])
    @endif
</div>
<?php

namespace App\Filament;

use App\Models\Accrual;
use App\Models\User;
use App\Services\CommissionBalances;
use App\Services\Money;
use App\Services\PayoutDistribution;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PayoutForm
{
    public static function fields(): array
    {
        return [
            Hidden::make('idempotency_key')->default(fn () => (string) Str::uuid()),
            Select::make('payer')->label('Плательщик')->default('SFP')->options(fn () => ['SFP' => 'SFP'] +
                Accrual::where('payer', '!=', 'SFP')->distinct()->pluck('payer')->mapWithKeys(fn ($p) => [$p => PayoutDistribution::payerLabel($p)])->all())->live()->required(),
            Select::make('recipient_id')->label('Фактический получатель')->options(fn () => User::orderBy('name')->pluck('name', 'id')->all())->searchable()->live()->required(),
            DatePicker::make('paid_at')
                ->label('Дата выплаты')
                ->native(false)
                ->displayFormat('d.m.Y')
                ->default(today()->toDateString())
                ->maxDate(today())
                ->live()
                ->required(),
            Text::make(fn (Get $get) => 'Текущая задолженность: '.Money::display($get('recipient_id') && $get('payer') ?
                app(CommissionBalances::class)->balance((int) $get('recipient_id'), $get('payer'), 'UZS', today()->toDateString()) : 0)),
            CrmForms::money()->label('Сумма выплаты')->live(onBlur: true)
                ->hintAction(Action::make('payAll')->label('Погасить всё')->visible(fn (Get $get) => $get('mode') === 'auto' && $get('recipient_id') && $get('paid_at'))
                    ->action(function (Get $get, Set $set): void {
                        $preview = app(PayoutDistribution::class)->preview(array_replace(self::input($get), ['amount' => '0']));
                        $set('amount', Money::format($preview['maximum']));
                        self::calculate($get, $set);
                    })),
            Select::make('mode')->label('Распределение')->options(['auto' => 'Автоматически (FIFO)', 'manual' => 'Вручную'])->default('auto')->live()->required(),
            Repeater::make('allocations')->label('Ручное распределение')->visible(fn (Get $get) => $get('mode') === 'manual')->schema([
                Select::make('accrual_id')->label('Начисление')->searchable()->searchPrompt('Введите номер заказа или начисления')
                    ->getSearchResultsUsing(fn (Get $get, string $search) => app(PayoutDistribution::class)->search((string) $get('../../payer'), (int) $get('../../recipient_id'), (string) $get('../../paid_at'), $search))
                    ->getOptionLabelUsing(fn ($value) => '#'.$value)->required(),
                CrmForms::money(),
            ])->columns(2)->columnSpanFull(),
            Textarea::make('notes')->label('Примечание')->maxLength(5000)
                ->hintAction(Action::make('previewDistribution')->label('Рассчитать распределение')->action(self::calculate(...))),
            Hidden::make('token'),
            Hidden::make('preview_message')->dehydrated(false),
            Text::make(fn (Get $get) => $get('preview_message') ?: 'Перед записью выплаты рассчитайте распределение.')->columnSpanFull(),
        ];
    }

    private static function input(Get $get): array
    {
        $input = [];
        foreach (['payer', 'recipient_id', 'paid_at', 'amount', 'mode', 'allocations', 'notes', 'idempotency_key'] as $key) {
            $input[$key] = $get($key);
        }

        return $input;
    }

    private static function calculate(Get $get, Set $set): void
    {
        try {
            $plan = app(PayoutDistribution::class)->preview(self::input($get));
            $message = 'Погашаемых начислений: '.$plan['count'].'. Остаток выбранному получателю: '.Money::display($plan['after']).'.';
            if ($plan['difference']) {
                $message .= ' Чистый доступный баланс: '.Money::display($plan['limit']).', по начислениям: '.Money::display($plan['eligible']).'.';
            }
            if (! $plan['valid']) {
                $message .= ' Проверьте сумму и распределение.';
            }
            $set('token', $plan['valid'] ? $plan['token'] : null);
            $set('preview_message', $message);
        } catch (ValidationException $exception) {
            $set('token', null);
            $set('preview_message', collect($exception->errors())->flatten()->implode(' '));
        }
    }
}

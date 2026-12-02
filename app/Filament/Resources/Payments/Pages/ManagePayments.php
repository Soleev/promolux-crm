<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\CrmTableUi;
use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Payment;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ManagePayments extends ManageRecords
{
    protected static string $resource = PaymentResource::class;

    public function getTabs(): array
    {
        if (auth()->user()?->role !== 'owner') {
            return [];
        }

        $unresolved = fn (Builder $query): Builder => $query
            ->where('calculation_status', 'needs_clarification')
            ->whereNull('reversal_of')
            ->whereNotIn('id', Payment::query()->whereNotNull('reversal_of')->select('reversal_of'));

        return [
            'all' => Tab::make('Все оплаты'),
            'clarification' => Tab::make('Без согласованного распределения')
                ->badge(fn (): int => $unresolved(PaymentResource::getEloquentQuery())->count())
                ->badgeColor(CrmTableUi::color('needs_clarification'))
                ->modifyQueryUsing($unresolved),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [static::getResource()::createAction()->label('Записать перечисление в SFP')];
    }
}

<?php

namespace App\Filament\Resources\Payouts;

use App\Filament\Resources\CrmResource;
use App\Models\Payout;
use App\Services\Ledger;
use App\Services\PayoutDistribution;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayoutResource extends CrmResource
{
    protected static ?string $model = Payout::class;

    protected static ?string $modelLabel = 'Выплата';

    protected static ?string $pluralModelLabel = 'Выплаты';

    protected static string|\UnitEnum|null $navigationGroup = 'Финансы';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePayouts::route('/')];
    }

    public static function createAction(): CreateAction
    {
        return parent::createAction()->databaseTransaction(false)->label('Записать выплату')->modalHeading('Записать выплату')
            ->using(function (array $data, $livewire): Payout {
                try {
                    return app(Ledger::class)->payout($data);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages([$livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath().'.amount' => collect($exception->errors())->flatten()->all()]);
                }
            });
    }

    public static function table(Table $table): Table
    {
        $table = parent::table($table);
        $columns = $table->getColumns();
        unset($columns['currency']);
        if (isset($columns['payer'])) {
            $columns['payer']->formatStateUsing(fn (string $state) => PayoutDistribution::payerLabel($state));
        }
        $actions = $table->getRecordActions();
        foreach ($actions as $action) {
            if ($action->getName() === 'details') {
                $action->modalHeading(fn (Payout $record) => 'Выплата №'.$record->id)
                    ->modalContent(function (Payout $record) {
                        Gate::authorize('view', $record);

                        return view('filament.payout-modal', compact('record'));
                    });
            }
        }
        if (auth()->user()->role === 'owner') {
            $table->header(function ($livewire) {
                $period = $livewire->getTableFilterState('period') ?? [];
                $from = $period['from'] ?? null;
                $until = $period['until'] ?? today()->toDateString();

                $totals = app(PayoutDistribution::class)->totals($from, $until);

                return view('filament.payout-totals', compact('totals', 'from', 'until'));
            });
        }

        return $table->columns([TextColumn::make('id')->label('№ выплаты')->color('primary')
            ->action(fn (Payout $record, $livewire) => $livewire->mountAction('details', context: ['table' => true, 'recordKey' => $record->id])), ...array_values($columns)])
            ->recordActions([ActionGroup::make($actions)->label('Действия')])->stackedOnMobile();
    }
}

<?php

namespace App\Filament\Resources\Payments;

use App\Filament\CrmTableUi;
use App\Filament\FinancialTermsActions;
use App\Filament\Resources\CrmResource;
use App\Models\Payment;
use App\Models\User;
use App\Services\HistoricalAccruals;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class PaymentResource extends CrmResource
{
    protected static ?string $model = Payment::class;

    protected static ?string $modelLabel = 'Оплата';

    protected static ?string $pluralModelLabel = 'Оплаты клиентов';

    protected static string|\UnitEnum|null $navigationGroup = 'Финансы';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    public static function table(Table $table): Table
    {
        $table = parent::table($table);
        $columns = array_values(array_filter($table->getColumns(), fn ($column): bool => $column->getName() !== 'currency'));
        foreach ($columns as $column) {
            if ($column->getName() === 'order.number') {
                $column->limit(16)->copyable()->tooltip(fn ($state) => $state);
            }
            if (in_array($column->getName(), ['method', 'reversal_of'], true)) {
                $column->toggleable(isToggledHiddenByDefault: true);
            }
        }
        $table->columns($columns)->recordActions($table->getRecordActions(), position: RecordActionsPosition::BeforeColumns)->stackedOnMobile();
        if (auth()->user()?->role !== 'owner') {
            return $table;
        }

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['order.client', 'order.initialSeller', 'order.financialTerms.seller', 'order.manager']))
            ->columns([
                TextColumn::make('order.client.name')->label('Клиент')->searchable()->wrap(),
                ...array_values(array_filter($table->getColumns(), fn ($column): bool => $column->getName() !== 'manager.name')),
                TextColumn::make('seller')->label('Продавец')
                    ->state(fn (Payment $record): string => $record->order?->financialTerms?->seller?->name ?? $record->order?->initialSeller?->name ?? $record->manager?->name ?? 'Не подтверждён')
                    ->description(function (Payment $record): ?string {
                        $sellerId = $record->order?->financialTerms?->seller_id ?? $record->order?->initial_seller_id ?? $record->manager_id;

                        return $record->order?->manager_id && $record->order->manager_id !== $sellerId
                            ? 'Ответственный: '.$record->order->manager?->name : null;
                    })
                    ->wrap(),
                TextColumn::make('terms_status')->label('Финансовые условия')
                    ->state(fn (Payment $record): string => $record->order?->financialTerms ? 'calculated' : 'needs_clarification')
                    ->formatStateUsing(fn (string $state): string => $state === 'calculated' ? 'Подтверждены' : 'Не подтверждены')
                    ->badge()->color(fn (string $state): string => CrmTableUi::color($state))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                ActionGroup::make([
                    ...$table->getRecordActions(),
                    FinancialTermsActions::confirmOrder(),
                    self::confirmHistoricalAccruals(),
                ])->label('Действия')->icon('heroicon-m-ellipsis-vertical'),
            ], position: RecordActionsPosition::BeforeColumns)
            ->stackedOnMobile();
    }

    private static function confirmHistoricalAccruals(): Action
    {
        return Action::make('confirmHistoricalAccruals')
            ->label('Подтвердить начисления')
            ->icon('heroicon-o-check-badge')
            ->authorize(fn (): bool => auth()->user()?->active === true && auth()->user()->role === 'owner')
            ->visible(fn (Payment $record): bool => $record->calculation_status === 'needs_clarification' && $record->reversal_of === null)
            ->modalHeading('Подтвердить исторические начисления')
            ->modalSubmitActionLabel('Подтвердить начисления')
            ->modalSubmitAction(fn (Action $action, Payment $record): Action => $action->disabled(app(HistoricalAccruals::class)->preview($record)['reason'] !== null))
            ->fillForm(function (Payment $record): array {
                $preview = app(HistoricalAccruals::class)->preview($record);

                return ['terms_id' => $preview['terms_id'], 'fingerprint' => $preview['fingerprint']];
            })
            ->modalContent(function (Payment $record): View {
                $preview = app(HistoricalAccruals::class)->preview($record);
                $recipients = User::query()->whereKey(array_column($preview['rows'], 'beneficiary_id'))->pluck('name', 'id')->all();

                return view('filament.financial-terms.historical-accruals', compact('record', 'preview', 'recipients'));
            })
            ->schema([
                Hidden::make('terms_id')->required()->rules(['integer']),
                Hidden::make('fingerprint')->required(),
                Textarea::make('reason')->label('Основание подтверждения начислений')
                    ->required()->minLength(5)->maxLength(5000),
            ])
            ->action(function (Payment $record, array $data, Schema $schema): void {
                try {
                    app(HistoricalAccruals::class)->confirm($record, (int) $data['terms_id'], $data['fingerprint'], $data['reason']);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages([
                        $schema->getStatePath().'.reason' => collect($exception->errors())->flatten()->all(),
                    ]);
                }
                Notification::make()->title('Исторические начисления подтверждены')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePayments::route('/')];
    }
}

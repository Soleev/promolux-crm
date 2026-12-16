<?php

namespace App\Filament\Pages;

use App\Filament\CrmForms;
use App\Filament\FinancialTermsActions;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Client;
use App\Models\Deal;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Task;
use App\Services\ClientDirectory;
use App\Services\CrmAccess;
use App\Services\CrmWriter;
use App\Services\Money;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\WithPagination;

class MyDay extends Page
{
    use WithPagination;

    protected static ?string $title = 'Мой день';

    protected static string|\UnitEnum|null $navigationGroup = 'Главная';

    protected static ?int $navigationSort = -20;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected string $view = 'filament.pages.my-day';

    public static function canAccess(): bool
    {
        return About::canAccess() && TaskResource::canViewAny();
    }

    protected function getHeaderActions(): array
    {
        return [FinancialTermsActions::myAgreement()];
    }

    public function complete(int $id): void
    {
        abort_unless(static::canAccess(), 403);
        DB::transaction(function () use ($id) {
            $task = CrmAccess::query(Task::class)->where('manager_id', auth()->id())->lockForUpdate()->findOrFail($id);
            if (! in_array($task->status, ['done', 'cancelled'], true)) {
                app(CrmWriter::class)->save(Task::class, ['status' => 'done'], $task);
            }
        });
    }

    private function activeDeals(): Builder
    {
        return CrmAccess::query(Deal::class)->where('deals.manager_id', auth()->id())
            ->whereNotIn('deals.status', ['won', 'lost']);
    }

    private function dealsWithoutAction(): Builder
    {
        return $this->activeDeals()->whereDoesntHave('tasks', fn (Builder $tasks) => $tasks
            ->whereIn('status', ['open', 'in_progress'])->whereNotNull('due_at'));
    }

    public function createDealTaskAction(): Action
    {
        return Action::make('createDealTask')
            ->label('Создать задачу')
            ->modalSubmitActionLabel('Создать задачу')
            ->authorize(fn (array $arguments): bool => static::canAccess() && DealResource::canViewAny()
                && TaskResource::canCreate() && is_int($arguments['deal'] ?? null)
                && $this->dealsWithoutAction()->whereKey($arguments['deal'])->exists())
            ->modalDescription(function (array $arguments): string {
                $deal = $this->activeDeals()->whereKey($arguments['deal'])
                    ->select('title')->addSelect(['client_name' => CrmAccess::query(Client::class)
                    ->select('name')->whereColumn('clients.id', 'deals.client_id')])->firstOrFail();

                return $deal->title.' · '.($deal->client_name ?? 'Связь с клиентом недоступна для задач').' · '.auth()->user()->name;
            })
            ->schema(function (): array {
                $fields = collect(CrmForms::fields(Task::class))->keyBy->getName();

                return [
                    $fields['title']->maxLength(255)->validationMessages([
                        'required' => 'Введите название задачи.', 'max' => 'Название не должно превышать 255 символов.',
                    ]),
                    $fields['due_at']->validationMessages(['required' => 'Укажите срок выполнения задачи.']),
                    $fields['notes']->validationMessages(['max' => 'Примечания не должны превышать 10 000 символов.']),
                ];
            })
            ->action(function (array $arguments, array $data): void {
                DB::transaction(function () use ($arguments, $data): void {
                    $deal = $this->dealsWithoutAction()->lockForUpdate()->findOrFail($arguments['deal']);
                    app(CrmWriter::class)->save(Task::class, [
                        'title' => $data['title'],
                        'due_at' => $data['due_at'],
                        'notes' => $data['notes'] ?? null,
                        'status' => 'open',
                        'manager_id' => auth()->id(),
                        'deal_id' => $deal->id,
                        'client_id' => CrmAccess::query(Client::class)->whereKey($deal->client_id)->value('id'),
                    ]);
                });
                $this->resetPage('dealsPage');
            })
            ->successNotificationTitle('Задача создана');
    }

    protected function dealAmount(Deal $deal): string
    {
        $minor = array_sum(array_map(fn (array $item): int => (int) $item['quantity'] * (int) $item['price_minor'], $deal->items ?? []));

        return $deal->currency === 'UZS' ? Money::display($minor) : Money::format($minor).' '.$deal->currency;
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $now = now('Asia/Tashkent');
        $tasks = CrmAccess::query(Task::class)->where('manager_id', auth()->id())
            ->whereNotIn('status', ['done', 'cancelled']);
        $rows = (clone $tasks)->select(['id', 'title', 'status', 'due_at', 'client_id', 'deal_id', 'order_id'])
            ->addSelect([
                'client_name' => CrmAccess::query(Client::class)->select('name')->whereColumn('clients.id', 'tasks.client_id'),
                'deal_title' => CrmAccess::query(Deal::class)->where('deals.manager_id', auth()->id())
                    ->select('title')->whereColumn('deals.id', 'tasks.deal_id'),
                'visible_order' => CrmAccess::query(Order::class)->select('id')->whereColumn('orders.id', 'tasks.order_id'),
            ])->orderBy('due_at')->orderBy('id')->limit(8);
        $orders = CrmAccess::query(Order::class)->where('manager_id', auth()->id())
            ->whereNotIn('status', ['delivered', 'cancelled'])->select(['id', 'status', 'due_at'])
            ->addSelect([
                'client_name' => ClientDirectory::visible()->select('name')->whereColumn('clients.id', 'orders.client_id'),
                'product' => OrderItem::select('name')->whereColumn('order_id', 'orders.id')->orderBy('id')->limit(1),
            ])->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderBy('id')->limit(8)->get();
        $deals = null;
        $activeDealCount = 0;
        $withoutAction = null;
        if (DealResource::canViewAny()) {
            $activeDealCount = $this->activeDeals()->count();
            $clientName = ClientDirectory::visible()->select('name')->whereColumn('clients.id', 'deals.client_id');
            $withoutAction = $this->dealsWithoutAction()->select(['id', 'title', 'status', 'items', 'currency'])
                ->addSelect(['client_name' => $clientName])
                ->orderBy('id')->paginate(8, pageName: 'dealsPage');
            $action = (clone $tasks)->whereColumn('tasks.deal_id', 'deals.id')->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderBy('id')->limit(1);
            $deals = $this->activeDeals()->whereIn('id', (clone $tasks)->select('deal_id'))
                ->select(['id', 'title', 'status'])->addSelect([
                    'client_name' => $clientName,
                    'action_title' => (clone $action)->select('title'),
                    'action_due' => (clone $action)->select('due_at'),
                ])->orderByRaw('action_due IS NULL')->orderBy('action_due')->orderBy('id')->limit(8)->get();
        }

        return [
            'today' => (clone $rows)->whereBetween('due_at', [$now->copy()->startOfDay(), $now->copy()->endOfDay()])->get(),
            'late' => (clone $rows)->where('due_at', '<', $now)->get(),
            'delegated' => auth()->user()->role === 'manager' && Task::supportsDelegation()
                ? CrmAccess::query(Task::class)->where('created_by', auth()->id())->where('manager_id', '!=', auth()->id())
                    ->with('manager:id,name')->latest('updated_at')->orderByDesc('id')->limit(8)->get()
                : null,
            'upcoming' => auth()->user()->role === 'designer'
                ? (clone $rows)->where('due_at', '>', $now->copy()->endOfDay())->get()
                : null,
            'orders' => $orders, 'deals' => $deals,
            'activeDealCount' => $activeDealCount, 'withoutAction' => $withoutAction,
            'resources' => array_filter(['задачу' => TaskResource::class, 'клиента' => ClientResource::class, 'сделку' => DealResource::class, 'заказ' => OrderResource::class], fn ($resource) => $resource::canViewAny()),
        ];
    }
}

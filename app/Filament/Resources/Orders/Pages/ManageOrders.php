<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\CrmForms;
use App\Filament\CrmTableUi;
use App\Filament\Resources\Orders\OrderOverview;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Widgets\OrderStats;
use App\Models\Order;
use App\Services\CrmAccess;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ManageOrders extends ManageRecords
{
    protected static string $resource = OrderResource::class;

    private ?array $statusCounts = null;

    private function counts(): array
    {
        return $this->statusCounts ??= OrderOverview::counts();
    }

    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);
        if (in_array($action->getName(), ['create', 'edit', 'cancelOrder', 'restoreOrder', 'confirmFinancialTerms'], true)) {
            $this->statusCounts = null;
            $this->flushCachedTableRecords();
            if ($action->getName() !== 'confirmFinancialTerms') {
                $this->dispatch('orders-changed')->to(OrderStats::class);
            }
        }
    }

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make('Все')->badge(fn () => array_sum($this->counts()))];
        foreach (CrmForms::orderStatuses() as $status => $label) {
            $tabs[$status] = Tab::make($label)
                ->badge(fn () => $this->counts()[$status] ?? 0)
                ->badgeColor(CrmTableUi::color($status))
                ->modifyQueryUsing(fn ($query) => $query->where('status', $status));
        }

        if (auth()->user()?->active && auth()->user()->role === 'owner') {
            $tabs['missingTerms'] = Tab::make('Без финансовых условий')
                ->badge(fn () => CrmAccess::query(Order::class)->missingFinancialTerms()->count())
                ->badgeColor(CrmTableUi::color('needs_clarification'))
                ->modifyQueryUsing(fn (Builder $query) => $query->missingFinancialTerms());
        }

        return $tabs;
    }

    protected function getHeaderWidgets(): array
    {
        return [OrderStats::class];
    }

    protected function getHeaderActions(): array
    {
        return [static::getResource()::createAction()];
    }
}

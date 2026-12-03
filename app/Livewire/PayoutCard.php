<?php

namespace App\Livewire;

use App\Models\Payout;
use App\Services\ActivityHistory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

class PayoutCard extends Component
{
    use WithoutUrlPagination, WithPagination;

    #[Locked]
    public int $payoutId;

    public function mount(): void
    {
        $this->resetPage('payoutAllocations');
    }

    public function render(): View
    {
        $payout = Payout::with('recipient')->findOrFail($this->payoutId);
        Gate::authorize('view', $payout);
        $owner = auth()->user()->role === 'owner';

        return view('filament.payout-card', [
            'payout' => $payout, 'owner' => $owner,
            'rows' => $owner ? $payout->allocations()->with('accrual.payment.order.client')->orderBy('id')->paginate(20, pageName: 'payoutAllocations') : null,
            'events' => $owner ? ActivityHistory::forRecord($payout) : [],
        ]);
    }
}

<?php

use App\Filament\Resources\Orders\OrderOverview;
use App\Filament\Resources\Orders\Pages\ManageOrders;
use App\Filament\Resources\Orders\Widgets\OrderStats;
use App\Models\Client;
use App\Models\Order;
use App\Models\User;
use App\Services\Ledger;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

it('scopes order statistics and tabs for every role across the complete portfolio', function (string $role) {
    $actor = User::factory()->create(['role' => $role, 'active' => true]);
    $other = User::factory()->create(['role' => 'manager', 'active' => true]);
    $client = Client::create(['name' => 'Orders stats', 'manager_id' => $actor->id]);
    $own = collect();
    foreach (['new', 'design', 'production', 'ready', 'delivered', 'cancelled'] as $status) {
        foreach (range(1, 6) as $i) {
            $order = Order::create(['number' => "$status-$i", 'client_id' => $client->id, 'manager_id' => $actor->id, 'status' => $status, 'currency' => 'UZS']);
            $order->items()->create(['name' => 'Position', 'quantity' => 3, 'price_minor' => 12345]);
            $own->push($order);
        }
    }
    $foreign = Order::create(['number' => 'USD', 'client_id' => $client->id, 'manager_id' => $actor->id, 'status' => 'new', 'currency' => 'USD']);
    $foreign->items()->create(['name' => 'Foreign', 'quantity' => 10, 'price_minor' => 999999]);
    $hidden = Order::create(['number' => 'OTHER', 'client_id' => $client->id, 'manager_id' => $other->id, 'status' => 'new', 'currency' => 'UZS']);
    $hidden->items()->create(['name' => 'Other', 'quantity' => 2, 'price_minor' => 100]);
    $this->actingAs($actor);
    $all = in_array($role, ['owner', 'rop']);
    if ($role === 'cashier') {
        expect(OrderOverview::counts())->toBe([])->and(OrderOverview::openValue())->toBe(0);
        Livewire::test(ManageOrders::class)->assertForbidden();

        return;
    }
    expect(array_sum(OrderOverview::counts()))->toBe($all ? 38 : 37)
        ->and(OrderOverview::openValue())->toBe(24 * 3 * 12345 + ($all ? 200 : 0))
        ->and(OrderOverview::foreignOpenCount())->toBe(1);
    $page = Livewire::test(ManageOrders::class);
    expect((int) $page->instance()->getTabs()['all']->getBadge())->toBe($all ? 38 : 37);
    foreach (['new', 'design', 'production', 'ready', 'delivered', 'cancelled'] as $status) {
        $page->set('activeTab', $status)
            ->assertCanSeeTableRecords($own->where('status', $status))
            ->assertCanNotSeeTableRecords($own->where('status', '!=', $status));
    }
    $page->set('activeTab', 'all')->searchTable('USD')->assertCanSeeTableRecords([$foreign])->assertCanNotSeeTableRecords($own);
    expect((int) $page->instance()->getTabs()['all']->getBadge())->toBe($all ? 38 : 37);
    Livewire::test(OrderStats::class)->assertSee('Только UZS')->assertSee('Не включены заказы в другой валюте: 1');
})->with(['owner', 'rop', 'manager', 'designer', 'cashier']);

it('keeps the gross open value unchanged by payments and handles an empty portfolio', function () {
    [, , , $order, $input] = crmScenario();
    expect(OrderOverview::openValue())->toBe(1000000000);
    app(Ledger::class)->payment(array_replace($input, ['amount' => '100']));
    expect(OrderOverview::openValue())->toBe(1000000000);
    Livewire::test(ManageOrders::class)->assertSee('9 999 900 сум')->assertSee('100 сум');
    $order->update(['status' => 'delivered']);
    expect(OrderOverview::openValue())->toBe(0);
    $user = User::factory()->create(['role' => 'manager', 'active' => true]);
    $this->actingAs($user);
    Livewire::test(OrderStats::class)->assertSee('0 сум');
    expect(OrderOverview::counts())->toBe([]);
});

it('refreshes cached badges on create, edit, cancel and restore without leaving the active search', function () {
    [, , $manager, $order] = crmScenario();
    $page = Livewire::test(ManageOrders::class)->searchTable('LIVE-062');
    $count = fn (string $tab): int => (int) $page->instance()->getCachedTabs()[$tab]->getBadge();
    $page->callAction('create', data: [
        'number' => 'LIVE-062', 'client_id' => $order->client_id, 'manager_id' => $manager->id,
        'status' => 'new', 'items' => [['name' => 'Печать', 'quantity' => 1, 'price' => '100']],
    ])->assertHasNoActionErrors()->assertDispatched('orders-changed');
    $created = Order::where('number', 'LIVE-062')->sole();
    expect($count('new'))->toBe(2)->and($count('all'))->toBe(2);

    $page->set('activeTab', 'new')->callTableAction('edit', $created, data: ['status' => 'ready'])
        ->assertHasNoTableActionErrors()->assertSet('activeTab', 'new')->assertSet('tableSearch', 'LIVE-062')
        ->assertCanNotSeeTableRecords([$created]);
    expect($count('new'))->toBe(1)->and($count('ready'))->toBe(1);
    $page->set('activeTab', 'all')->mountTableAction('cancelOrder', $created->fresh())
        ->setTableActionData(['reason' => ''])->callMountedTableAction()->assertHasTableActionErrors(['reason']);
    expect($count('ready'))->toBe(1)->and($count('cancelled'))->toBe(0);
    $page->setTableActionData(['reason' => 'Отмена по заявке'])->callMountedTableAction()->assertHasNoTableActionErrors();
    expect($count('cancelled'))->toBe(1)->and($count('ready'))->toBe(0);
    $page->callTableAction('restoreOrder', $created->fresh())->assertHasNoTableActionErrors();
    expect($count('cancelled'))->toBe(0)->and($count('ready'))->toBe(1);
    $page->callTableAction('edit', $created->fresh(), data: ['status' => 'delivered'])->assertHasNoTableActionErrors();
    expect($count('ready'))->toBe(0)->and($count('delivered'))->toBe(1);
});

it('keeps cancelled orders with obligations visible until a full refund and hides payment progress only when settled', function () {
    [$owner, , $manager, $example, $input] = crmScenario();
    $order = Order::create(['number' => 'LEGACY-062', 'client_id' => $example->client_id, 'manager_id' => $manager->id, 'status' => 'new', 'currency' => 'UZS']);
    $order->items()->create(['name' => 'Печать', 'quantity' => 1, 'price_minor' => 100000]);
    $input['order_id'] = $order->id;
    $input['amount'] = '500';
    expect($order->payment_status)->toBe('Не оплачен');
    app(Ledger::class)->payment($input);
    expect($order->fresh()->payment_status)->toBe('Частично оплачен');
    $input['idempotency_key'] = (string) Str::uuid();
    app(Ledger::class)->payment($input);
    expect($order->fresh()->payment_status)->toBe('Оплачен');
    $order->update(['status' => 'cancelled']);
    $refund = $order->refunds()->create([
        'idempotency_key' => (string) Str::uuid(), 'number' => 'QA-062',
        'client_id' => $order->client_id, 'amount_minor' => 100000, 'currency' => 'UZS',
        'reason' => 'Полный возврат', 'method' => 'cash', 'created_by' => $owner->id,
    ]);
    $missing = fn () => Order::missingFinancialTerms()->whereKey($order)->exists();
    expect($missing())->toBeTrue()->and($order->fresh()->payment_status)->toBe('Оплачен');
    Livewire::test(ManageOrders::class)->assertSee('Незавершённый возврат')
        ->mountTableAction('details', $order)->assertMountedActionModalSee('Незавершённый возврат');
    $refund->forceFill(['status' => 'completed'])->save();
    expect($missing())->toBeFalse()->and($order->fresh()->payment_status)->toBe('Оплата не требуется');
    foreach (['filament.order-payment', 'filament.order-payment-compact'] as $view) {
        $this->view($view, ['order' => $order->fresh()])->assertSee('Оплата не требуется')->assertDontSee('%')->assertDontSee('<progress', false);
    }
    $order->cashReceipts()->create(['collector_id' => $manager->id, 'collected_at' => today(), 'status' => 'pending',
        'idempotency_key' => (string) Str::uuid(), 'amount_minor' => 100, 'managed_sale' => false]);
    expect($missing())->toBeTrue()->and($order->fresh()->payment_status)->not->toBe('Оплата не требуется');
});

it('displays neutral status for an unpaid cancellation in the orders table and its card', function () {
    [, , , $order] = crmScenario();
    $order->update(['status' => 'cancelled']);
    Livewire::test(ManageOrders::class)->assertSee('Оплата не требуется')->assertDontSee('0,0%')
        ->mountTableAction('details', $order)->assertMountedActionModalSee('Оплата не требуется')
        ->assertMountedActionModalDontSee('0,0%');
});

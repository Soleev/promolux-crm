<?php

use App\Filament\Resources\Payments\Pages\ManagePayments;
use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Order;
use App\Models\User;
use App\Services\ActivityHistory;
use App\Services\FinancialTerms;
use App\Services\HistoricalAccruals;
use App\Services\Ledger;
use Carbon\CarbonImmutable;
use Filament\Tables\Enums\RecordActionsPosition;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(LazilyRefreshDatabase::class);

function historicalAccrualUiScenario(): array
{
    $owner = User::factory()->create(['role' => 'owner', 'active' => true]);
    $rop = User::factory()->create(['role' => 'rop', 'active' => true]);
    $seller = User::factory()->create(['role' => 'manager', 'active' => true]);
    test()->actingAs($owner);
    $client = Client::create(['name' => 'Клиент исторической оплаты', 'manager_id' => $seller->id]);
    $order = Order::create([
        'number' => (string) Str::ulid(), 'client_id' => $client->id, 'manager_id' => $seller->id,
        'status' => 'new', 'currency' => 'UZS',
    ]);
    $order->items()->create(['name' => 'Печать', 'quantity' => 1, 'price_minor' => 1000000000]);
    $payment = app(Ledger::class)->payment([
        'idempotency_key' => (string) Str::uuid(), 'order_id' => $order->id,
        'paid_at' => '2026-11-20', 'amount' => '3000000',
    ]);

    return [$owner, $rop, $seller, $order, $payment];
}

function historicalAccrualUiTerms(User $owner, User $rop, User $seller): array
{
    return [
        'seller_id' => $seller->id, 'seller_role' => 'manager', 'owner_id' => $owner->id, 'rop_id' => $rop->id,
        'owner_funding_bps' => 250, 'rop_funding_bps' => 250, 'reason' => 'Сверено с историческим соглашением',
    ];
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-28 12:00:00', 'Asia/Tashkent'));
});

it('confirms missing terms then previews and posts historical accruals through the existing payment table', function () {
    [$owner, $rop, $seller, $order, $payment] = historicalAccrualUiScenario();
    $page = Livewire::test(ManagePayments::class)->set('activeTab', 'clarification')
        ->assertCanSeeTableRecords([$payment])
        ->assertTableActionVisible('confirmFinancialTerms', $payment)
        ->mountTableAction('confirmHistoricalAccruals', $payment)
        ->assertMountedActionModalSee('Сначала подтвердите финансовые условия заказа.');
    $page->unmountAction();
    $page->callTableAction('confirmFinancialTerms', $payment, data: [
        'seller_id' => $seller->id, 'seller_role' => 'manager', 'owner_id' => $owner->id, 'rop_id' => $rop->id,
        'owner_funding_percent' => '2.5', 'rop_funding_percent' => '2.5',
        'reason' => 'Условия сверены с историческим соглашением',
    ])->assertHasNoTableActionErrors();
    $this->assertDatabaseCount('accruals', 0);

    $page->assertTableActionHidden('confirmFinancialTerms', $payment)
        ->mountTableAction('confirmHistoricalAccruals', $payment)
        ->assertMountedActionModalSee('Предварительный расчёт')
        ->assertMountedActionModalSee('20.11.2026')
        ->assertMountedActionModalSee('150 000 сум')
        ->assertMountedActionModalSee($seller->name)
        ->setTableActionData(['reason' => 'Сверены платёж и исторические условия'])
        ->callMountedTableAction()->assertHasNoTableActionErrors()
        ->assertCanNotSeeTableRecords([$payment]);

    $this->assertDatabaseHas('payments', ['id' => $payment->id, 'calculation_status' => 'calculated']);
    $this->assertDatabaseCount('payments', 1);
    $this->assertDatabaseCount('accruals', 4);
    $this->assertDatabaseCount('order_financial_terms', 1);
    $event = Activity::where('event', 'historical_accruals_confirmed')->with('actor')->sole();
    $history = ActivityHistory::journal(collect([$event]))[0];
    expect($history['actor'])->toBe($owner->name);
    expect(array_column($history['fields'], 'after'))->toContain(
        'Сверены платёж и исторические условия', '20.11.2026', '28.11.2026 12:00',
    );
});

it('links the overview warning to unresolved payments and preserves table search', function () {
    [$owner, $rop, $seller, $order, $payment] = historicalAccrualUiScenario();
    $reversed = app(Ledger::class)->payment([
        'idempotency_key' => (string) Str::uuid(), 'order_id' => $order->id,
        'paid_at' => '2026-11-21', 'amount' => '1000',
    ]);
    $reversal = app(Ledger::class)->reversePayment($reversed, 'Ошибка исходного платежа');
    $this->get('/crm/overview')->assertOk()
        ->assertSee(PaymentResource::getUrl('index', ['tab' => 'clarification']), false)
        ->assertSee('Оплат без согласованного распределения: 1');

    $page = Livewire::withQueryParams(['tab' => 'clarification'])->test(ManagePayments::class)
        ->assertSet('activeTab', 'clarification')
        ->assertCanSeeTableRecords([$payment])->assertCanNotSeeTableRecords([$reversed, $reversal])
        ->searchTable($order->number)->assertCanSeeTableRecords([$payment]);
    expect($page->instance()->getTabs()['clarification']->getBadge())->toBe('1');
    $page->searchTable('несуществующий-заказ')->assertCanNotSeeTableRecords([$payment]);
});

it('presents confirmed financial terms as an order-linked private journal event', function () {
    [$owner, $rop, $seller, $order] = historicalAccrualUiScenario();
    $terms = app(FinancialTerms::class)->confirm($order, historicalAccrualUiTerms($owner, $rop, $seller));
    $event = Activity::where('subject_type', $terms::class)->where('subject_id', $terms->id)->with('actor')->sole();
    $row = ActivityHistory::journal(collect([$event]))[0];
    expect($row['title'])->toBe('Подтверждены финансовые условия заказа');
    expect($row['url'])->toContain('tableActionRecord='.$order->id);
    expect($row['linkLabel'])->toBe('Открыть заказ');
    $this->actingAs($seller);
    expect(fn () => ActivityHistory::journal(collect([$event])))
        ->toThrow(HttpException::class);
});

it('keeps full order search and distinguishes a transferred orders responsible from its seller', function () {
    [$owner, $rop, $seller, $order, $payment] = historicalAccrualUiScenario();
    app(FinancialTerms::class)->confirm($order, historicalAccrualUiTerms($owner, $rop, $seller));
    $order->update(['manager_id' => $rop->id]);
    $page = Livewire::test(ManagePayments::class)->searchTable($order->number)
        ->assertCanSeeTableRecords([$payment])->assertSee('Ответственный: '.$rop->name)->assertSee($seller->name);
    expect($page->instance()->getTable()->getColumn('currency'))->toBeNull();
    expect($page->instance()->getTable()->getColumn('manager.name'))->toBeNull();
    expect($page->instance()->getTable()->getRecordActionsPosition())
        ->toBe(RecordActionsPosition::BeforeColumns);
});

it('rejects tampered preview data with a visible action error and no financial writes', function () {
    [$owner, $rop, $seller, $order, $payment] = historicalAccrualUiScenario();
    app(FinancialTerms::class)->confirm($order, historicalAccrualUiTerms($owner, $rop, $seller));

    Livewire::test(ManagePayments::class)
        ->assertTableActionHidden('confirmFinancialTerms', $payment)
        ->mountTableAction('confirmHistoricalAccruals', $payment)
        ->setTableActionData(['reason' => 'Сверено с первичными документами', 'fingerprint' => 'changed-preview'])
        ->callMountedTableAction()->assertHasTableActionErrors(['reason']);

    $this->assertDatabaseCount('accruals', 0);
    $this->assertDatabaseMissing('activities', ['event' => 'historical_accruals_confirmed']);
    expect($payment->fresh()->calculation_status)->toBe('needs_clarification');
});

it('does not expose historical terms or allow forged confirmation for other payment viewers', function (string $role) {
    [$owner, $rop, $seller, $order, $payment] = historicalAccrualUiScenario();
    app(FinancialTerms::class)->confirm($order, historicalAccrualUiTerms($owner, $rop, $seller));
    $seller->update(['role' => $role]);
    $this->actingAs($seller);

    $page = Livewire::test(ManagePayments::class)->assertCanSeeTableRecords([$payment])
        ->assertDontSee('Без согласованного распределения')
        ->assertDontSee('Финансовые условия')->assertDontSee('Подтвердить начисления')
        ->mountTableAction('confirmHistoricalAccruals', $payment)
        ->assertActionNotMounted('confirmHistoricalAccruals');
    expect($page->instance()->getTabs())->toBe([]);
    $page->mountTableAction('confirmFinancialTerms', $payment)->assertActionNotMounted('confirmFinancialTerms');
    $page->mountTableAction('details', $payment)
        ->assertMountedActionModalDontSee($owner->name)->assertMountedActionModalDontSee('2,5%');
    $this->assertDatabaseCount('accruals', 0);
})->with(['rop', 'manager', 'designer']);

it('keeps confirmation audit and funding details private after posting historical accruals', function () {
    [$owner, $rop, $seller, $order, $payment] = historicalAccrualUiScenario();
    app(FinancialTerms::class)->confirm($order, historicalAccrualUiTerms($owner, $rop, $seller));
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($payment);
    $service->confirm($payment, $preview['terms_id'], $preview['fingerprint'], 'PRIVATE-HISTORICAL-REASON');
    $this->actingAs($seller);

    Livewire::test(ManagePayments::class)->mountTableAction('details', $payment)
        ->assertMountedActionModalDontSee('PRIVATE-HISTORICAL-REASON')
        ->assertMountedActionModalDontSee('Сотруднику из доли')
        ->assertMountedActionModalDontSee($owner->name);
    $this->get('/crm/activities')->assertForbidden();
});

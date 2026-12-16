<?php

use App\Filament\Pages\CommissionSettlements;
use App\Filament\Resources\Accruals\Pages\ManageAccruals;
use App\Filament\Resources\CashReceipts\Pages\ManageCashReceipts;
use App\Filament\Resources\Orders\Pages\ManageOrders;
use App\Models\Activity;
use App\Models\CashReceipt;
use App\Models\Client;
use App\Models\Order;
use App\Models\User;
use App\Services\CashDesk;
use App\Services\Ledger;
use App\Services\OrderCancellationService;
use App\Services\RecordDetails;
use App\Services\Report;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(LazilyRefreshDatabase::class);

function cashResolutionFixture(): array
{
    $owner = User::factory()->create(['role' => 'owner', 'active' => true, 'name' => 'Маркетолог приёмки']);
    $manager = User::factory()->create(['role' => 'manager', 'active' => true, 'name' => 'Сотрудник приёмки']);
    $client = Client::create(['name' => 'Тестовый клиент', 'manager_id' => $manager->id]);
    $order = Order::create(['number' => (string) Str::ulid(), 'client_id' => $client->id, 'manager_id' => $manager->id,
        'currency' => 'UZS', 'status' => 'new']);
    $order->items()->create(['name' => 'Пакеты', 'price_minor' => 450000, 'quantity' => 4000]);
    test()->actingAs($manager);
    $cash = app(CashDesk::class)->collect(['idempotency_key' => (string) Str::uuid(), 'order_id' => $order->id,
        'amount' => '6000000', 'collected_at' => today()->subDays(2)->toDateString()]);

    return [$owner, $manager, $order, $cash];
}

it('moves the settlement link to accruals only for permitted users', function () {
    $owner = User::factory()->create(['role' => 'owner', 'active' => true]);
    $this->actingAs($owner);
    expect(CommissionSettlements::shouldRegisterNavigation())->toBeFalse();
    Livewire::test(ManageAccruals::class)->assertActionVisible('commissionSettlements');
    $this->get('/crm/commission-settlements')->assertOk()->assertSee('К начислениям и остаткам');
    foreach (['manager', 'rop', 'designer', 'cashier'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role, 'active' => true]));
        $this->get('/crm/commission-settlements')->assertForbidden();
        if (in_array($role, ['manager', 'rop'], true)) {
            Livewire::test(ManageAccruals::class)->assertActionHidden('commissionSettlements');
        }
    }
});

it('displays legacy cancellations as history only and never guesses a return', function () {
    [$owner,$manager,$order,$cash] = cashResolutionFixture();
    $this->actingAs($owner);
    app(CashDesk::class)->cancel($cash, 'Старая причина: вернули наличные');
    Livewire::test(ManageOrders::class)->mountTableAction('details', $order)
        ->assertMountedActionModalSee('Отменено')
        ->assertMountedActionModalSee('Старая причина: вернули наличные')
        ->assertMountedActionModalSee($cash->collected_at->format('d.m.Y'))
        ->assertMountedActionModalSee('6 000 000 сум')
        ->assertMountedActionModalSee($manager->name)
        ->assertMountedActionModalSee($owner->name)
        ->assertMountedActionModalDontSee('Дата возврата клиенту');
    expect($order->fresh()->paid_minor)->toBe(0);
    $this->assertDatabaseCount('payments', 0);
});

it('records one full cash return and allows order cancellation without any confirmed movement', function () {
    [$owner,$manager,$order,$cash] = cashResolutionFixture();
    $desk = app(CashDesk::class);
    $returned = today()->subDay()->toDateString();
    expect(fn () => $desk->cancel($cash, 'Несогласованная отмена', 'returned', $returned))->toThrow(HttpException::class);
    $this->actingAs($owner);
    $before = app(Report::class)->build($owner, null, null)['currencies']['UZS'];
    $page = Livewire::test(ManageCashReceipts::class)->mountTableAction('cancelCash', $cash)
        ->setTableActionData(['kind' => 'returned', 'returned_on' => $returned, 'reason' => 'Клиент отказался от заказа', 'returned_in_full' => false])
        ->callMountedTableAction()->assertHasTableActionErrors(['returned_in_full']);
    $page->setTableActionData(['returned_in_full' => true])->callMountedTableAction()->assertHasNoTableActionErrors();
    expect($cash->fresh()->status)->toBe('cancelled');
    $event = Activity::where('subject_type', CashReceipt::class)->where('subject_id', $cash->id)->where('event', 'cash_receipt_resolved')->sole();
    expect($event->changes)->toMatchArray(['resolution' => 'returned', 'returned_on' => $returned, 'amount_minor' => 600000000, 'collector_id' => $manager->id]);
    expect($event->actor_id)->toBe($owner->id)->and($event->created_at)->not->toBeNull();
    expect(fn () => $desk->cancel($cash, 'Повторный возврат', 'returned', $returned))->toThrow(ValidationException::class);
    $this->actingAs(User::factory()->create(['role' => 'cashier', 'active' => true]));
    expect(fn () => app(Ledger::class)->acceptCash($cash, today()->toDateString()))->toThrow(ValidationException::class);
    $this->actingAs($owner);
    $after = app(Report::class)->build($owner, null, null)['currencies']['UZS'];
    foreach (['client_payments', 'owner_gross', 'rop_gross', 'manager_accrued', 'sfp_remaining'] as $key) {
        expect($after[$key])->toBe($before[$key]);
    }
    expect($order->fresh()->paid_minor)->toBe(0);
    app(OrderCancellationService::class)->cancel($order, 'Клиент отказался', (string) Str::uuid());
    expect($order->fresh()->receivable_minor)->toBe(0);
    $this->assertDatabaseCount('payments', 0);
    $this->assertDatabaseCount('accruals', 0);
    Livewire::test(ManageOrders::class)->mountTableAction('details', $order)
        ->assertMountedActionModalSee('Наличные возвращены клиенту')->assertMountedActionModalSee('Дата возврата клиенту');
});

it('rejects a return dated outside the period in which the employee held the cash', function () {
    [$owner, , , $cash] = cashResolutionFixture();
    $this->actingAs($owner);
    foreach ([$cash->collected_at->copy()->subDay(), today()->addDay()] as $date) {
        expect(fn () => app(CashDesk::class)->cancel($cash, 'Проверка даты возврата', 'returned', $date->toDateString()))
            ->toThrow(ValidationException::class);
    }
    expect($cash->fresh()->status)->toBe('pending');
    $this->assertDatabaseMissing('activities', ['event' => 'cash_receipt_resolved']);
});

it('records an explicit correction without a return and rolls back when the resolution event cannot be written', function (string $kind) {
    [$owner,$manager,$order,$cash] = cashResolutionFixture();
    $this->actingAs($owner);
    $desk = app(CashDesk::class);
    Activity::creating(function (Activity $activity): void {
        if ($activity->event === 'cash_receipt_resolved' && $activity->changes['reason'] === 'Ошибка аудита') {
            throw new RuntimeException('Ошибка аудита');
        }
    });
    expect(fn () => $desk->cancel($cash, 'Ошибка аудита', $kind))->toThrow(RuntimeException::class);
    expect($cash->fresh()->status)->toBe('pending');
    $desk->cancel($cash, 'Коррекция тестовой записи', $kind);
    $event = Activity::where('event', 'cash_receipt_resolved')->sole();
    expect($event->changes)->toMatchArray(['resolution' => $kind])->not->toHaveKeys(['returned_on', 'amount_minor']);
})->with(['error', 'duplicate']);

it('blocks a return after the cashier won the transition and shows accepted cash once', function () {
    [$owner,$manager,$order,$cash] = cashResolutionFixture();
    $cashier = User::factory()->create(['role' => 'cashier', 'active' => true]);
    $this->actingAs($cashier);
    $payment = app(Ledger::class)->acceptCash($cash, today()->toDateString());
    $this->actingAs($owner);
    expect(fn () => app(CashDesk::class)->cancel($cash, 'Деньги уже у кассира', 'returned', today()->toDateString()))->toThrow(ValidationException::class);
    $details = RecordDetails::get($order);
    expect($details['payments']->modelKeys())->toBe([$payment->id]);
    expect($details['pendingCash'])->toBeEmpty();
    expect($details['cancelledCash'])->toBeEmpty();
});

it('uses the cash scope and omits unavailable cancellation metadata', function () {
    [$owner,$manager,$order,$cash] = cashResolutionFixture();
    DB::table('cash_receipts')->where('id', $cash->id)->update(['status' => 'cancelled', 'reason' => 'Наследственная запись']);
    $this->actingAs($owner);
    $history = RecordDetails::get($order)['cancelledCash']->sole();
    expect($history)->toMatchArray(['actor' => null, 'recordedAt' => null, 'returnedOn' => null]);
    $next = User::factory()->create(['role' => 'manager', 'active' => true]);
    $order->update(['manager_id' => $next->id]);
    $this->actingAs($next);
    expect(RecordDetails::get($order)['cancelledCash'])->toBeEmpty();
});

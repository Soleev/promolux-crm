<?php

use App\Models\Activity;
use App\Models\Client;
use App\Models\Order;
use App\Models\OrderFinancialTerms;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\FinancialTerms;
use App\Services\HistoricalAccruals;
use App\Services\Ledger;
use App\Services\MonthlyCharts;
use App\Services\Report;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(LazilyRefreshDatabase::class);

/** @return array{owner: User, rop: User, seller: User, order: Order, payment: Payment} */
function historicalAccrualContext(string $sellerRole = 'manager', string $amount = '3000000'): array
{
    test()->travelTo(now()->setDate(2026, 11, 20)->setTime(10, 0));
    $owner = User::factory()->create(['role' => 'owner', 'active' => true]);
    $rop = User::factory()->create(['role' => 'rop', 'active' => true]);
    $seller = match ($sellerRole) {
        'owner' => $owner,
        'rop' => $rop,
        default => User::factory()->create(['role' => $sellerRole, 'active' => true]),
    };
    test()->actingAs($owner);
    $client = Client::create(['name' => 'Исторический клиент', 'manager_id' => $seller->id]);
    $order = Order::create([
        'number' => (string) Str::ulid(), 'client_id' => $client->id,
        'manager_id' => $seller->id, 'status' => 'new', 'currency' => 'UZS',
    ]);
    $order->items()->create(['name' => 'Печать', 'quantity' => 1, 'price_minor' => 1000000000]);
    $payment = app(Ledger::class)->payment([
        'idempotency_key' => (string) Str::uuid(), 'order_id' => $order->id,
        'paid_at' => '2026-11-20', 'amount' => $amount, 'notes' => 'Исходная оплата',
    ]);
    $payment->refresh();
    test()->travelTo(now()->setDate(2026, 11, 28)->setTime(14, 30));

    return compact('owner', 'rop', 'seller', 'order', 'payment');
}

function historicalAccrualTerms(array $context, int $ownerFunding = 250, int $ropFunding = 250): OrderFinancialTerms
{
    return app(FinancialTerms::class)->confirm($context['order'], [
        'seller_id' => $context['seller']->id, 'seller_role' => $context['seller']->role,
        'owner_id' => $context['owner']->id, 'rop_id' => $context['rop']->id,
        'owner_funding_bps' => $ownerFunding, 'rop_funding_bps' => $ropFunding,
        'reason' => 'Подтверждение исторических условий заказа',
    ]);
}

function historicalAccrualConfirm(Payment $payment): Payment
{
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($payment);

    return $service->confirm($payment, $preview['terms_id'], $preview['fingerprint'], 'Согласованное уточнение исторических начислений');
}

it('previews existing terms and confirms without rewriting the original payment while auditing the actual date', function () {
    $context = historicalAccrualContext();
    $payment = $context['payment'];
    $original = $payment->getRawOriginal();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);

    $preview = $service->preview($payment);

    expect($preview['reason'])->toBeNull();
    expect($preview['terms_id'])->toBe($terms->id);
    expect(collect($preview['rows'])->pluck('amount_minor', 'kind')->all())->toEqual([
        'owner_gross' => 15000000, 'rop_gross' => 15000000,
        'manager_owner' => 7500000, 'manager_rop' => 7500000,
    ]);
    $this->assertDatabaseCount('accruals', 0);

    $confirmed = $service->confirm($payment, $terms->id, $preview['fingerprint'], '  Сверено с первоначальными документами  ');

    expect($confirmed->id)->toBe($payment->id);
    expect(Arr::except($confirmed->getRawOriginal(), ['calculation_status', 'order_financial_terms_id']))
        ->toEqual(Arr::except($original, ['calculation_status', 'order_financial_terms_id']));
    expect($confirmed->calculation_status)->toBe('calculated');
    expect($confirmed->order_financial_terms_id)->toBe($terms->id);
    $this->assertDatabaseCount('payments', 1);
    $this->assertDatabaseCount('order_financial_terms', 1);
    expect($confirmed->accruals()->orderBy('id')->get(['kind', 'beneficiary_id', 'payer', 'rate_bps', 'amount_minor', 'currency'])->toArray())
        ->toEqual($preview['rows']);
    $audit = Activity::where('subject_type', Payment::class)->where('subject_id', $payment->id)
        ->where('event', 'historical_accruals_confirmed')->sole();
    expect($audit->actor_id)->toBe($context['owner']->id);
    expect($audit->created_at->format('Y-m-d H:i:s'))->toBe('2026-11-28 14:30:00');
    expect($audit->changes)->toMatchArray([
        'original_paid_at' => '2026-11-20', 'reason' => 'Сверено с первоначальными документами',
        'order_financial_terms_id' => $terms->id, 'fingerprint' => $preview['fingerprint'],
    ]);
    expect($audit->changes['accrual_ids'])->toEqual($confirmed->accruals()->orderBy('id')->pluck('id')->all());
    expect($audit->changes['confirmed_at'])->toBe(now()->toIso8601String());
});

it('returns the same confirmed payment on retry without duplicate accruals or audit records', function () {
    $context = historicalAccrualContext();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($context['payment']);
    $service->confirm($context['payment'], $terms->id, $preview['fingerprint'], 'Повторяемое подтверждение');
    $activityCount = Activity::count();

    $retried = $service->confirm($context['payment'], $terms->id, $preview['fingerprint'], 'Повторяемое подтверждение');

    expect($retried->id)->toBe($context['payment']->id);
    expect(Activity::count())->toBe($activityCount);
    $this->assertDatabaseCount('payments', 1);
    $this->assertDatabaseCount('accruals', 4);
});

it('confirms several old payments for one order separately and retains individual recognition dates', function () {
    $context = historicalAccrualContext();
    $second = app(Ledger::class)->payment([
        'idempotency_key' => (string) Str::uuid(), 'order_id' => $context['order']->id,
        'paid_at' => '2026-11-22', 'amount' => '1000000',
    ]);
    historicalAccrualTerms($context);

    historicalAccrualConfirm($context['payment']);

    expect($second->fresh()->calculation_status)->toBe('needs_clarification');
    expect($second->accruals()->count())->toBe(0);

    historicalAccrualConfirm($second);

    expect($second->fresh()->paid_at->toDateString())->toBe('2026-11-22');
    expect($second->accruals()->where('kind', 'owner_gross')->sole()->amount_minor)->toBe(5000000);
    $this->assertDatabaseCount('payments', 2);
    $this->assertDatabaseCount('order_financial_terms', 1);
    $this->assertDatabaseCount('accruals', 8);
});

it('recognizes personal historical orders at five percent each without internal commissions', function (string $role) {
    $context = historicalAccrualContext($role);
    historicalAccrualTerms($context, 0, 0);

    $payment = historicalAccrualConfirm($context['payment']);

    expect($payment->accruals()->pluck('amount_minor', 'kind')->all())->toEqual([
        'owner_gross' => 15000000, 'rop_gross' => 15000000,
    ]);
    expect($payment->accruals()->pluck('payer')->unique()->all())->toEqual(['SFP']);
})->with(['owner', 'rop']);

it('preserves agreed individual rates and the historical seller after order transfer and deactivation', function () {
    $context = historicalAccrualContext();
    historicalAccrualTerms($context, 400, 150);
    $replacement = User::factory()->create(['role' => 'manager', 'active' => true]);
    $context['order']->update(['manager_id' => $replacement->id]);
    $context['seller']->update(['active' => false]);

    $payment = historicalAccrualConfirm($context['payment']);

    expect($payment->accruals()->pluck('amount_minor', 'kind')->all())->toEqual([
        'owner_gross' => 15000000, 'rop_gross' => 15000000,
        'manager_owner' => 12000000, 'manager_rop' => 4500000,
    ]);
    expect($payment->accruals()->whereIn('kind', ['manager_owner', 'manager_rop'])->pluck('beneficiary_id')->unique()->all())
        ->toEqual([$context['seller']->id]);
    expect($payment->manager_id)->toBe($context['seller']->id);
});

it('recalculates old reports by original payment date and removes the unresolved warning', function () {
    $context = historicalAccrualContext();
    historicalAccrualTerms($context);
    $report = app(Report::class);
    expect($report->build($context['owner'], null, '2026-11-28')['unresolved'])->toBe(1);

    historicalAccrualConfirm($context['payment']);

    $originalPeriod = $report->build($context['owner'], '2026-11-20', '2026-11-20');
    expect($originalPeriod['unresolved'])->toBe(0);
    expect($originalPeriod['currencies']['UZS'])->toMatchArray([
        'client_payments' => 300000000, 'owner_gross' => 15000000, 'rop_gross' => 15000000,
        'sfp_opening' => 0, 'sfp_remaining' => 30000000,
        'manager_accrued' => 15000000, 'manager_remaining' => 15000000,
    ]);
    $originalRegister = $report->register($context['owner'], '2026-11-20', '2026-11-20');
    expect($originalRegister->where('payer', 'SFP')->sum('accrued'))->toBe(30000000);
    expect($originalRegister->where('payer', '!=', 'SFP')->sum('accrued'))->toBe(15000000);
    expect($report->register($context['owner'], null, '2026-11-19'))->toBeEmpty();
    expect($report->build($context['owner'], '2026-11-28', '2026-11-28')['currencies']['UZS'])->toMatchArray([
        'owner_gross' => 0, 'rop_gross' => 0, 'manager_accrued' => 0,
        'sfp_opening' => 30000000, 'sfp_remaining' => 30000000,
        'manager_opening' => 15000000, 'manager_remaining' => 15000000,
    ]);
    $chart = app(MonthlyCharts::class)->build($context['owner'], '2026-11-19', '2026-11-28', null, 'day');
    expect($chart['2026-11-19']['balance'])->toBe(0);
    expect($chart['2026-11-20']['balance'])->toBe(30000000);
    expect($chart['2026-11-28']['balance'])->toBe(30000000);
    $csv = $this->get('/crm-register.csv?from=2026-11-20&until=2026-11-20')->assertOk()->streamedContent();
    $csvRows = collect(explode("\n", trim(substr($csv, 3))))->skip(1)
        ->map(fn (string $line): array => str_getcsv($line, ';', '"', ''));
    expect($csvRows)->toHaveCount(4);
    expect($csvRows->where(6, 'SFP')->pluck(8)->all())->toBe(['150000.00', '150000.00']);
    expect($csvRows->where(6, '!=', 'SFP')->pluck(8)->all())->toBe(['75000.00', '75000.00']);
    expect($this->get('/crm-register.csv?until=2026-11-19')->assertOk()->streamedContent())
        ->not->toContain($context['order']->number);
});

it('requires confirmed terms before previewing or confirming historical accruals', function () {
    $context = historicalAccrualContext();
    $service = app(HistoricalAccruals::class);

    $preview = $service->preview($context['payment']);

    expect($preview['reason'])->toBeString()->not->toBeEmpty();
    expect($preview['rows'])->toBeEmpty();
    expect(fn () => $service->confirm($context['payment'], 0, '', 'Проверка отсутствующих условий'))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseCount('accruals', 0);
    expect($context['payment']->fresh()->calculation_status)->toBe('needs_clarification');
});

it('rejects a stale preview when saved terms changed before posting', function () {
    $context = historicalAccrualContext();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($context['payment']);
    DB::table('order_financial_terms')->where('id', $terms->id)->update(['owner_funding_bps' => 400]);

    expect(fn () => $service->confirm($context['payment'], $terms->id, $preview['fingerprint'], 'Проверка актуальности условий'))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseCount('accruals', 0);
    expect($context['payment']->fresh()->calculation_status)->toBe('needs_clarification');
});

it('blocks every refund state including a refund created after preview', function (string $status) {
    $context = historicalAccrualContext();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($context['payment']);
    $refund = Refund::create([
        'number' => (string) Str::ulid(), 'idempotency_key' => (string) Str::uuid(),
        'order_id' => $context['order']->id, 'client_id' => $context['order']->client_id,
        'amount_minor' => 100000, 'currency' => 'UZS', 'reason' => 'Возврат по историческому заказу',
        'method' => 'bank_transfer', 'created_by' => $context['owner']->id,
    ]);
    DB::table('refunds')->where('id', $refund->id)->update(['status' => $status]);

    expect($service->preview($context['payment'])['reason'])->toBeString()->not->toBeEmpty();
    expect(fn () => $service->confirm($context['payment'], $terms->id, $preview['fingerprint'], 'Проверка возврата заказа'))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseCount('accruals', 0);
    expect($context['payment']->fresh()->calculation_status)->toBe('needs_clarification');
})->with([Refund::CREATED, Refund::APPROVED, Refund::COMPLETED, Refund::REJECTED, Refund::CANCELLED]);

it('blocks both reversed original payments and reversal records', function () {
    $context = historicalAccrualContext();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($context['payment']);
    $reversal = app(Ledger::class)->reversePayment($context['payment'], 'Сторно ошибочной оплаты');

    foreach ([$context['payment'], $reversal] as $payment) {
        expect($service->preview($payment)['reason'])->toBeString()->not->toBeEmpty();
        expect(fn () => $service->confirm($payment, $terms->id, $preview['fingerprint'], 'Проверка сторнированной оплаты'))
            ->toThrow(ValidationException::class);
    }

    $this->assertDatabaseCount('accruals', 0);
});

it('does not treat unrelated existing accruals as an idempotent confirmation', function (string $status) {
    $context = historicalAccrualContext();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($context['payment']);
    $context['payment']->accruals()->create([
        'kind' => 'owner_gross', 'beneficiary_id' => $context['owner']->id,
        'payer' => 'SFP', 'rate_bps' => 500, 'amount_minor' => 15000000, 'currency' => 'UZS',
    ]);
    DB::table('payments')->where('id', $context['payment']->id)->update(['calculation_status' => $status]);

    expect(fn () => $service->confirm($context['payment'], $terms->id, $preview['fingerprint'], 'Проверка существующих начислений'))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseCount('accruals', 1);
    expect(Activity::where('event', 'historical_accruals_confirmed')->count())->toBe(0);
})->with(['needs_clarification', 'calculated']);

it('blocks contradictory payment data without changing it', function (array $changes) {
    $context = historicalAccrualContext();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($context['payment']);
    DB::table('payments')->where('id', $context['payment']->id)->update($changes);
    $original = $context['payment']->fresh()->getRawOriginal();

    expect($service->preview($context['payment'])['reason'])->toBeString()->not->toBeEmpty();
    expect(fn () => $service->confirm($context['payment'], $terms->id, $preview['fingerprint'], 'Проверка противоречивых данных'))
        ->toThrow(ValidationException::class);

    expect($context['payment']->fresh()->getRawOriginal())->toEqual($original);
    $this->assertDatabaseCount('accruals', 0);
})->with([
    'foreign currency' => [['currency' => 'USD']],
    'zero amount' => [['amount_minor' => 0]],
    'negative amount' => [['amount_minor' => -100]],
    'unexpected status' => [['calculation_status' => 'pending']],
    'unexpected recipient' => [['recipient' => 'Promolux']],
    'future date' => [['paid_at' => '2026-11-29']],
]);

it('blocks a payment linked to another orders terms or a conflicting seller', function (string $conflict) {
    $context = historicalAccrualContext();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($context['payment']);
    $changes = ['manager_id' => $context['rop']->id];
    if ($conflict === 'terms') {
        $otherOrder = $context['order']->replicate();
        $otherOrder->number = (string) Str::ulid();
        $otherOrder->save();
        $otherTerms = historicalAccrualTerms(array_replace($context, ['order' => $otherOrder]));
        $changes = ['order_financial_terms_id' => $otherTerms->id];
    }
    DB::table('payments')->where('id', $context['payment']->id)->update($changes);

    expect(fn () => $service->confirm($context['payment'], $terms->id, $preview['fingerprint'], 'Проверка принадлежности условий'))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseCount('accruals', 0);
})->with(['seller', 'terms']);

it('forbids preview and confirmation for everyone except the active owner', function (string $role, bool $active) {
    $context = historicalAccrualContext();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($context['payment']);
    $this->actingAs(User::factory()->create(['role' => $role, 'active' => $active]));

    expect(fn () => $service->preview($context['payment']))->toThrow(HttpException::class);
    expect(fn () => $service->confirm($context['payment'], $terms->id, $preview['fingerprint'], 'Недопустимое подтверждение'))
        ->toThrow(HttpException::class);

    $this->assertDatabaseCount('accruals', 0);
    expect($context['payment']->fresh()->calculation_status)->toBe('needs_clarification');
})->with([
    ['rop', true], ['manager', true], ['designer', true], ['cashier', true], ['sfp_screen', true], ['owner', false],
]);

it('rolls back all accruals and payment changes when recording the audit fails', function () {
    $context = historicalAccrualContext();
    historicalAccrualTerms($context);
    $original = $context['payment']->getRawOriginal();
    $activityCount = Activity::count();
    Event::listen('eloquent.creating: '.Activity::class, function (Activity $activity): void {
        if ($activity->event === 'historical_accruals_confirmed') {
            throw new RuntimeException('Audit unavailable');
        }
    });

    expect(fn () => historicalAccrualConfirm($context['payment']))->toThrow(RuntimeException::class, 'Audit unavailable');

    expect($context['payment']->fresh()->getRawOriginal())->toEqual($original);
    expect(Activity::count())->toBe($activityCount);
    $this->assertDatabaseCount('accruals', 0);
});

it('rechecks the owners current access under lock after preview', function () {
    $context = historicalAccrualContext();
    $terms = historicalAccrualTerms($context);
    $service = app(HistoricalAccruals::class);
    $preview = $service->preview($context['payment']);
    DB::table('users')->where('id', $context['owner']->id)->update(['active' => false]);

    expect(fn () => $service->confirm($context['payment'], $terms->id, $preview['fingerprint'], 'Проверка отключённого маркетолога'))
        ->toThrow(HttpException::class);

    $this->assertDatabaseCount('accruals', 0);
    expect($context['payment']->fresh()->calculation_status)->toBe('needs_clarification');
});

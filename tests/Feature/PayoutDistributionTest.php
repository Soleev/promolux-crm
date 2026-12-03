<?php

use App\Filament\Resources\Payouts\Pages\ManagePayouts;
use App\Livewire\PayoutCard;
use App\Models\Accrual;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\User;
use App\Services\CrmWriter;
use App\Services\Ledger;
use App\Services\PayoutDistribution;
use App\Services\RefundCommissionReversals;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(LazilyRefreshDatabase::class);

function fifoSetup(): array
{
    $owner = User::factory()->create(['role' => 'owner', 'active' => true]);
    $rop = User::factory()->create(['role' => 'rop', 'active' => true]);
    $manager = User::factory()->create(['role' => 'manager', 'active' => true]);
    test()->actingAs($owner);
    $client = Client::create(['name' => 'Печать', 'manager_id' => $manager->id]);
    $order = app(CrmWriter::class)->save(Order::class, [
        'number' => 'FIFO', 'client_id' => $client->id, 'manager_id' => $manager->id, 'status' => 'new',
        'items' => [['name' => 'Печать', 'quantity' => 1, 'price' => '10000000']]]);
    $ids = [];
    foreach ([1, 2, 2] as $days) {
        $p = app(Ledger::class)->payment(['idempotency_key' => (string) Str::uuid(), 'order_id' => $order->id,
            'paid_at' => today()->subDays($days)->toDateString(), 'amount' => '1000']);
        $ids[] = $p->accruals()->where('kind', 'owner_gross')->sole()->id;
    }

    return [['payer' => 'SFP', 'recipient_id' => $owner->id, 'paid_at' => today()->toDateString(), 'amount' => '75', 'mode' => 'auto', 'idempotency_key' => (string) Str::uuid()], $ids, $rop, $manager];
}

it('allocates FIFO by payment date then ID and retries a single posted payout', function () {
    [$data,$ids] = fifoSetup();
    $service = app(PayoutDistribution::class);
    $plan = $service->preview($data);
    expect($plan)->toMatchArray(['count' => 2, 'balance' => 15000, 'after' => 7500, 'maximum' => 15000, 'valid' => true]);
    $input = $data + ['token' => $plan['token']];
    $p = app(Ledger::class)->payout($input);
    expect($p->allocations->pluck('amount_minor', 'accrual_id')->all())->toBe([$ids[1] => 5000, $ids[2] => 2500]);
    expect(app(Ledger::class)->payout($input)->id)->toBe($p->id);
    expect($service->totals(today()->toDateString(), null))->toMatchArray(['sfp_paid' => 7500, 'sfp_remaining' => 22500, 'manager_paid' => 0, 'manager_remaining' => 15000]);
    app(Ledger::class)->reversePayout($p, 'Возврат выплаты');
    expect($service->preview($data)['balance'])->toBe(15000);
});

it('requires another preview when another payout changes the available account', function () {
    [$data] = fifoSetup();
    $s = app(PayoutDistribution::class);
    $first = $data + ['token' => $s->preview($data)['token']];
    $other = array_replace($data, ['idempotency_key' => (string) Str::uuid(), 'amount' => '10']);
    app(Ledger::class)->payout($other + ['token' => $s->preview($other)['token']]);
    expect(fn () => app(Ledger::class)->payout($first))->toThrow(ValidationException::class);
    expect(Payout::count())->toBe(1);
});

it('honors manual SFP allocations for another actual recipient and rejects wrong internal payer or overpayment', function () {
    [$data,$ids,$rop,$manager] = fifoSetup();
    $s = app(PayoutDistribution::class);
    $manual = array_replace($data, ['recipient_id' => $rop->id, 'mode' => 'manual', 'amount' => '20', 'allocations' => [['accrual_id' => $ids[0], 'amount' => '20']]]);
    $p = app(Ledger::class)->payout($manual + ['token' => $s->preview($manual)['token']]);
    expect($p->recipient_id)->toBe($rop->id)->and($p->allocations()->sole()->accrual_id)->toBe($ids[0]);
    foreach ([array_replace($data, ['amount' => '151']), array_replace($manual, ['payer' => 'owner:'.$data['recipient_id'], 'recipient_id' => $manager->id])] as $invalid) {
        $plan = $s->preview($invalid);
        expect($plan['valid'])->toBeFalse();
        expect(fn () => app(Ledger::class)->payout(array_replace($invalid, ['token' => $plan['token'], 'idempotency_key' => (string) Str::uuid()])))->toThrow(ValidationException::class);
    }
});

it('rolls back the entire distribution if its confirmation audit fails', function () {
    [$data] = fifoSetup();
    $service = app(PayoutDistribution::class);
    $input = $data + ['token' => $service->preview($data)['token']];
    Activity::creating(function (Activity $activity) {
        if ($activity->event === 'distribution_confirmed') {
            throw new RuntimeException('audit');
        }
    });
    expect(fn () => app(Ledger::class)->payout($input))->toThrow(RuntimeException::class, 'audit');
    $this->assertDatabaseCount('allocations', 0);
    $this->assertDatabaseCount('payouts', 0);
});

it('caps FIFO at the net debt after a refund of an already paid accrual', function () {
    [$data, $ids] = fifoSetup();
    $service = app(PayoutDistribution::class);
    $single = array_replace($data, ['mode' => 'manual', 'amount' => '50', 'allocations' => [['accrual_id' => $ids[0], 'amount' => '50']]]);
    app(Ledger::class)->payout($single + ['token' => $service->preview($single)['token']]);
    $payment = Accrual::findOrFail($ids[0])->payment;
    $refund = Refund::create(['number' => 'RF-'.Str::ulid(), 'idempotency_key' => (string) Str::uuid(),
        'order_id' => $payment->order_id, 'client_id' => $payment->order->client_id, 'amount_minor' => 100000,
        'currency' => 'UZS', 'reason' => 'Тест возврата', 'method' => 'bank_transfer', 'created_by' => auth()->id()]);
    $refund->allocations()->create(['payment_id' => $payment->id, 'amount_minor' => 100000]);
    DB::transaction(function () use ($refund) {
        $refund->forceFill(['status' => 'completed', 'executed_at' => now()])->save();
        app(RefundCommissionReversals::class)->record($refund);
    });
    $data['idempotency_key'] = (string) Str::uuid();
    expect($service->preview($data))->toMatchArray(['difference' => true, 'balance' => 5000, 'eligible' => 10000, 'maximum' => 5000, 'valid' => false]);
    $data['amount'] = '50';
    app(Ledger::class)->payout($data + ['token' => $service->preview($data)['token']]);
    expect($service->preview($data))->toMatchArray(['balance' => 0, 'eligible' => 5000, 'maximum' => 0]);
});

it('excludes later accruals from a backdated payout', function () {
    [$data, $ids] = fifoSetup();
    $data['paid_at'] = today()->subDays(2)->toDateString();
    $data['amount'] = '101';
    expect(app(PayoutDistribution::class)->preview($data))->toMatchArray(['maximum' => 10000, 'valid' => false]);
});

it('previews thousands of eligible accruals with bounded SQL and browser payload then posts and reverses them', function () {
    [$data,$ids] = fifoSetup();
    $original = Payment::first()->getAttributes();
    $base = Accrual::findOrFail($ids[0])->getAttributes();
    unset($original['id'],$base['id']);
    for ($batch = 0; $batch < 20; $batch++) {
        $payments = [];
        for ($i = 0; $i < 100; $i++) {
            $payments[] = array_replace($original, ['idempotency_key' => (string) Str::uuid()]);
        }
        DB::table('payments')->insert($payments);
        $last = (int) Payment::max('id');
        DB::table('accruals')->insert(array_map(fn ($id) => array_replace($base, ['payment_id' => $id]), range($last - 99, $last)));
    }
    $data['amount'] = '100150';
    $service = app(PayoutDistribution::class);
    DB::enableQueryLog();
    $start = hrtime(true);
    $plan = $service->preview($data);
    $elapsed = (hrtime(true) - $start) / 1e6;
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($plan['count'])->toBe(2003)->and($plan['after'])->toBe(0)->and(strlen(json_encode($plan)))->toBeLessThan(512)->and($queries)->toBeLessThan(20);
    $start = hrtime(true);
    $p = app(Ledger::class)->payout($data + ['token' => $plan['token']]);
    $post = (hrtime(true) - $start) / 1e6;
    expect($p->allocations()->count())->toBe(2003);
    $page = Livewire::test(PayoutCard::class, ['payoutId' => $p->id])->viewData('rows');
    expect($page->count())->toBe(20)->and($page->total())->toBe(2003);
    $reverse = app(Ledger::class)->reversePayout($p, 'Сторно массовой выплаты');
    expect($reverse->allocations()->count())->toBe(2003)->and($service->preview($data)['balance'])->toBe(10015000);
    fwrite(STDERR, sprintf("FIFO 2003: preview %.1f ms, %d SQL, post %.1f ms\n", $elapsed, $queries, $post));
});

it('renders the payout form and restricts the totals and registration to the marketer', function () {
    [$data,$ids,$rop,$manager] = fifoSetup();
    $page = Livewire::test(ManagePayouts::class)->assertSee('Остаток к получению от SFP')
        ->mountAction('create')->assertMountedActionModalSee('Распределение')->assertMountedActionModalSee('Фактический получатель')
        ->set('mountedActions.0.data.recipient_id', $data['recipient_id']);
    $page->call('mountAction', 'payAll', [], ['schemaComponent' => 'mountedActionSchema0.amount'])
        ->assertSet('mountedActions.0.data.amount', '150.00')
        ->callMountedAction()->assertHasNoActionErrors();
    expect(Payout::sole()->amount_minor)->toBe(15000);
    $this->actingAs($manager)->get('/crm/payouts')->assertOk()->assertDontSee('Остаток к получению от SFP');
    expect(fn () => app(PayoutDistribution::class)->preview($data))->toThrow(HttpException::class);
});

it('confirms a manually selected accrual through the payout form', function () {
    [$data, $ids, $rop] = fifoSetup();
    $page = Livewire::test(ManagePayouts::class)->mountAction('create')
        ->set('mountedActions.0.data.mode', 'manual')
        ->set('mountedActions.0.data.recipient_id', $rop->id)
        ->set('mountedActions.0.data.amount', '25')
        ->set('mountedActions.0.data.allocations', [(string) Str::uuid() => ['accrual_id' => (string) $ids[1], 'amount' => '25']])
        ->call('mountAction', 'previewDistribution', [], ['schemaComponent' => 'mountedActionSchema0.notes']);
    expect($page->get('mountedActions.0.data.token'))->toBeString()->not->toBeEmpty();
    $page->callMountedAction()->assertHasNoActionErrors();
    $payout = Payout::sole();
    expect($payout->recipient_id)->toBe($rop->id)->and($payout->allocations()->sole()->accrual_id)->toBe($ids[1]);
});

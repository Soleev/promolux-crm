<?php

namespace App\Services;

use App\Models\Accrual;
use App\Models\Activity;
use App\Models\CashReceipt;
use App\Models\Order;
use App\Models\OrderFinancialTerms;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\RefundAllocation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Ledger
{
    private function owner(): void
    {
        abort_unless(auth()->user()?->active && auth()->user()?->role === 'owner', 403);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['data.amount' => $message]);
    }

    public function payment(array $input): Payment
    {
        $actor = auth()->user();
        abort_unless($actor?->active && in_array($actor->role, ['owner', 'designer'], true), 403);

        return $this->postReceipt($input);
    }

    public function acceptCash(CashReceipt $receipt, string $date): Payment
    {
        $actor = auth()->user();
        abort_unless($actor?->active && $actor->role === 'cashier', 403);

        return DB::transaction(function () use ($receipt, $date, $actor) {
            Order::query()->lockForUpdate()->findOrFail($receipt->order_id);
            $cash = CashReceipt::lockForUpdate()->findOrFail($receipt->id);
            if ($cash->status === 'accepted' && $cash->cashier_id === $actor->id) {
                return Payment::findOrFail($cash->payment_id);
            }
            if ($cash->status !== 'pending') {
                $this->fail('Эту запись уже обработали.');
            }
            Validator::make(['handed_at' => $date], ['handed_at' => 'required|date_format:Y-m-d|before_or_equal:today|after_or_equal:'.$cash->collected_at->toDateString()])->validate();
            $payment = $this->postReceipt([
                'idempotency_key' => (string) Str::uuid(), 'order_id' => $cash->order_id, 'paid_at' => $date,
                'amount' => Money::format($cash->amount_minor),
            ], $cash);
            $cash->update(['status' => 'accepted', 'cashier_id' => $actor->id, 'handed_at' => $date, 'payment_id' => $payment->id]);

            return $payment;
        }, 3);
    }

    private function postReceipt(array $input, ?CashReceipt $cash = null): Payment
    {
        $data = Validator::make($input + ['currency' => 'UZS'], [
            'idempotency_key' => 'required|uuid', 'order_id' => 'required|exists:orders,id',
            'paid_at' => 'required|date|before_or_equal:today', 'amount' => 'required|string',
            'currency' => ['required', Rule::in(['UZS'])],
            'method' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:5000', 'document' => 'nullable|string|max:255',
        ])->validate();
        $amount = Money::parse($data['amount']);
        if ($amount <= 0) {
            $this->fail('Сумма оплаты должна быть больше нуля.');
        }

        return DB::transaction(function () use ($data, $amount, $cash) {
            $orders = auth()->user()->role === 'designer' ? CrmAccess::query(Order::class) : Order::query();
            $order = $orders->lockForUpdate()->findOrFail($data['order_id']);
            if ($existing = Payment::where('idempotency_key', $data['idempotency_key'])->first()) {
                if ($existing->order_id != $order->id || $existing->amount_minor !== $amount || $existing->currency !== $data['currency'] || $existing->paid_at->toDateString() !== $data['paid_at']) {
                    $this->fail('Этот ключ уже использован для другой оплаты.');
                }

                return $existing;
            }
            if ($order->status === 'cancelled') {
                $this->fail('Нельзя принимать оплату по отменённому заказу.');
            }
            if ($order->currency !== $data['currency']) {
                $this->fail('Валюта оплаты должна совпадать с валютой заказа.');
            }
            $terms = $cash?->order_financial_terms_id
                ? $order->financialTerms()->whereKey($cash->order_financial_terms_id)->firstOrFail()
                : $order->financialTerms;
            $sellerId = $terms?->seller_id ?? $order->initial_seller_id ?? ($cash ? $cash->manager_id : $order->manager_id);
            $payment = Payment::create([
                'idempotency_key' => $data['idempotency_key'], 'order_id' => $order->id, 'manager_id' => $sellerId,
                'order_financial_terms_id' => $terms?->id,
                'paid_at' => $data['paid_at'], 'amount_minor' => $amount, 'currency' => $data['currency'], 'recipient' => 'SFP',
                'method' => $cash ? 'Наличные через кассира' : 'Перечисление', 'notes' => $data['notes'] ?? null, 'document' => $data['document'] ?? null,
                'calculation_status' => $terms ? 'calculated' : 'needs_clarification',
            ]);
            if ($terms) {
                $this->accrue($payment, $terms);
            }

            return $payment;
        }, 3);
    }

    private function accrue(Payment $payment, OrderFinancialTerms $terms): void
    {
        foreach ($this->accrualRows($payment, $terms) as $row) {
            $payment->accruals()->create($row);
        }
    }

    /**
     * @return list<array{kind: string, beneficiary_id: int, payer: string, rate_bps: int, amount_minor: int, currency: string}>
     */
    public function accrualRows(Payment $payment, OrderFinancialTerms $terms): array
    {
        $amount = $payment->amount_minor;
        $ownerRate = $terms->owner_funding_bps;
        $ropRate = $terms->rop_funding_bps;
        $gross = Money::percent($amount, $terms->owner_sfp_bps + $terms->rop_sfp_bps);
        $commission = Money::percent($amount, $ownerRate + $ropRate);
        $ownerGross = Money::percent($amount, $terms->owner_sfp_bps);
        // The rounding unit must stay with the only funding party if its gross share needs it.
        if ($ownerRate === 0) {
            $ownerGross = min($ownerGross, $gross - $commission);
        }
        $ropGross = $gross - $ownerGross;
        $ownerContribution = max($commission - $ropGross, min($ownerGross, Money::percent($amount, $ownerRate)));
        $ropContribution = $commission - $ownerContribution;

        $rows = [
            ['owner_gross', $terms->owner_id, 'SFP', $terms->owner_sfp_bps, $ownerGross],
            ['rop_gross', $terms->rop_id, 'SFP', $terms->rop_sfp_bps, $ropGross],
        ];
        if ($ownerRate > 0) {
            $rows[] = ['manager_owner', $terms->seller_id, 'owner:'.$terms->owner_id, $ownerRate, $ownerContribution];
        }
        if ($ropRate > 0) {
            $rows[] = ['manager_rop', $terms->seller_id, 'rop:'.$terms->rop_id, $ropRate, $ropContribution];
        }

        return array_map(fn (array $row): array => [
            'kind' => $row[0],
            'beneficiary_id' => $row[1],
            'payer' => $row[2],
            'rate_bps' => $row[3],
            'amount_minor' => $row[4],
            'currency' => $payment->currency,
        ], $rows);
    }

    public function payout(array $input): Payout
    {
        $this->owner();
        if (isset($input['mode'])) {
            return $this->postDistribution($input);
        }
        $data = Validator::make($input + ['currency' => 'UZS'], [
            'idempotency_key' => 'required|uuid', 'payer' => 'required|string|max:100',
            'recipient_id' => 'required|exists:users,id', 'paid_at' => 'required|date_format:Y-m-d|before_or_equal:today',
            'amount' => 'required|string', 'currency' => ['required', Rule::in(['UZS'])],
            'notes' => 'nullable|string|max:5000', 'allocations' => 'required|array|min:1',
            'allocations.*.accrual_id' => 'required|integer|distinct|exists:accruals,id',
            'allocations.*.amount' => 'required|string',
        ])->validate();
        $amount = Money::parse($data['amount']);
        if ($amount <= 0) {
            $this->fail('Сумма выплаты должна быть больше нуля.');
        }

        $beneficiaries = Accrual::query()->whereKey(array_column($data['allocations'], 'accrual_id'))->pluck('beneficiary_id')->all();

        return DB::transaction(function () use ($data, $amount, $beneficiaries) {
            $this->lockCommissionAccounts($beneficiaries);
            if ($existing = Payout::where('idempotency_key', $data['idempotency_key'])->first()) {
                $incoming = collect($data['allocations'])->mapWithKeys(fn ($a) => [(int) $a['accrual_id'] => Money::parse($a['amount'])])->sortKeys()->all();
                $saved = $existing->allocations->pluck('amount_minor', 'accrual_id')->sortKeys()->all();
                if ($existing->amount_minor !== $amount || $existing->payer !== $data['payer'] || $existing->recipient_id != (int) $data['recipient_id'] || $existing->currency !== $data['currency'] || $existing->paid_at->toDateString() !== $data['paid_at'] || $incoming !== $saved) {
                    $this->fail('Этот ключ уже использован для другой выплаты.');
                }

                return $existing;
            }
            $rows = [];
            $accountParts = [];
            $sum = 0;
            foreach (collect($data['allocations'])->sortBy('accrual_id') as $row) {
                $accrual = Accrual::query()->lockForUpdate()->findOrFail($row['accrual_id']);
                $part = Money::parse($row['amount']);
                if ($data['paid_at'] < $accrual->payment->paid_at->toDateString()) {
                    $this->fail('Дата выплаты должна быть не раньше даты начисления.');
                }
                if ($part <= 0 || $part > $accrual->outstanding_minor || $accrual->currency !== $data['currency'] || $accrual->payer !== $data['payer']) {
                    $this->fail('Проверьте валюту, плательщика и невыплаченный остаток начисления.');
                }
                if ($accrual->payer !== 'SFP' && $accrual->beneficiary_id != (int) $data['recipient_id']) {
                    $this->fail('Выплата менеджеру должна поступать получателю начисления.');
                }
                if (Payment::where('reversal_of', $accrual->payment_id)->exists()) {
                    $this->fail('Оплата сторнирована.');
                }
                $sum += $part;
                $accountParts[$accrual->beneficiary_id] = ($accountParts[$accrual->beneficiary_id] ?? 0) + $part;
                $rows[] = ['accrual_id' => $accrual->id, 'amount_minor' => $part];
            }
            if ($sum !== $amount) {
                $this->fail('Распределение должно точно совпадать с суммой выплаты.');
            }
            $balances = app(CommissionBalances::class);
            $today = today()->toDateString();
            foreach ($accountParts as $beneficiaryId => $part) {
                $current = $balances->balance($beneficiaryId, $data['payer'], $data['currency'], $today);
                $availableOnPaymentDate = $data['paid_at'] === $today ? $current
                    : $balances->balance($beneficiaryId, $data['payer'], $data['currency'], $data['paid_at']);
                if ($part > min($current, $availableOnPaymentDate)) {
                    $this->fail('Сумма выплаты превышает остаток после зачёта встречной задолженности.');
                }
            }

            return $this->recordPayout($data, $amount, $rows);
        }, 3);
    }

    private function recordPayout(array $data, int $amount, array $rows): Payout
    {
        $payout = Payout::create(collect($data)->only(['idempotency_key', 'payer', 'recipient_id', 'paid_at', 'notes'])->all() + ['currency' => 'UZS', 'amount_minor' => $amount]);
        foreach ($rows as $row) {
            $payout->allocations()->create($row);
        }

        return $payout;
    }

    private function postDistribution(array $input): Payout
    {
        $distribution = app(PayoutDistribution::class);
        $data = $distribution->validated($input);
        $accounts = $distribution->accounts($data);

        return DB::transaction(function () use ($input, $data, $accounts, $distribution): Payout {
            $this->lockCommissionAccounts($accounts);
            $token = $input['token'] ?? '';
            if ($existing = Payout::where('idempotency_key', $data['idempotency_key'])->first()) {
                $audit = Activity::where('subject_type', Payout::class)->where('subject_id', $existing->id)->where('event', 'distribution_confirmed')->first();
                if ($audit && $audit->changes['token'] === $token && $audit->changes['request'] === $distribution->requestHash($data)) {
                    return $existing;
                }
                throw ValidationException::withMessages(['amount' => 'Ключ уже использован для другой выплаты.']);
            }
            $plan = $distribution->plan($data, $accounts);
            if (! $plan['valid'] || ! is_string($token) || ! hash_equals($plan['token'], $token)) {
                throw ValidationException::withMessages(['amount' => 'Проверьте остатки и повторите предварительный расчёт.']);
            }
            $rows = [];
            foreach ($plan['rows'] as $id => $part) {
                $rows[] = ['accrual_id' => $id, 'amount_minor' => $part];
            }
            $payout = $this->recordPayout($data, Money::parse($data['amount']), $rows);
            $payout->recordActivity('distribution_confirmed', [
                'request' => $distribution->requestHash($data),
                'token' => $token,
                'mode' => $data['mode'],
                'amount_minor' => $payout->amount_minor,
                'currency' => $payout->currency,
                'paid_at' => $payout->paid_at->format('Y-m-d'),
                'allocation_count' => $plan['count'],
                'balance_after_minor' => $plan['after'],
            ]);

            return $payout;
        }, 3);
    }

    public function reversePayment(Payment $payment, string $reason): Payment
    {
        $this->owner();
        if (mb_strlen(trim($reason)) < 5) {
            $this->fail('Укажите причину корректировки (не менее 5 символов).');
        }

        $beneficiaries = $payment->accruals()->pluck('beneficiary_id')->all();

        return DB::transaction(function () use ($payment, $reason, $beneficiaries) {
            Order::query()->lockForUpdate()->findOrFail($payment->order_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $this->lockCommissionAccounts($beneficiaries);
            if ($payment->reversal_of || Payment::where('reversal_of', $payment->id)->exists()) {
                $this->fail('Операция уже сторнирована.');
            }
            if (RefundAllocation::where('payment_id', $payment->id)->whereHas('refund', fn ($refunds) => $refunds
                ->whereIn('status', [Refund::APPROVED, Refund::COMPLETED]))->exists()) {
                $this->fail('По оплате есть согласованный или выполненный возврат.');
            }
            $accruals = $payment->accruals()->orderBy('id')->lockForUpdate()->get();
            foreach ($accruals as $accrual) {
                if ((int) $accrual->allocations()->sum('amount_minor') !== 0) {
                    $this->fail('Есть выплаты по начислениям. Возврат требует отдельного согласования.');
                }
            }
            $reversal = Payment::create(collect($payment->getAttributes())->except(['id', 'created_at', 'updated_at', 'idempotency_key', 'amount_minor', 'notes', 'reversal_of', 'paid_at'])->all() + [
                'idempotency_key' => (string) Str::uuid(), 'amount_minor' => -$payment->amount_minor,
                'notes' => $reason, 'reversal_of' => $payment->id, 'paid_at' => today()->toDateString(),
            ]);
            foreach ($accruals as $a) {
                $reversal->accruals()->create(collect($a->getAttributes())->except(['id', 'created_at', 'updated_at', 'payment_id', 'amount_minor'])->all() + ['amount_minor' => -$a->amount_minor]);
            }

            if ($cash = CashReceipt::where('payment_id', $payment->id)->first()) {
                $cash->update(['status' => 'reversed', 'reason' => $reason]);
            }

            return $reversal;
        }, 3);
    }

    public function reversePayout(Payout $payout, string $reason): Payout
    {
        $this->owner();
        if (mb_strlen(trim($reason)) < 5) {
            $this->fail('Укажите причину корректировки (не менее 5 символов).');
        }

        $beneficiaries = Accrual::query()->whereIn('id', $payout->allocations()->select('accrual_id'))->pluck('beneficiary_id')->all();

        return DB::transaction(function () use ($payout, $reason, $beneficiaries) {
            $this->lockCommissionAccounts($beneficiaries);
            $payout = Payout::query()->lockForUpdate()->findOrFail($payout->id);
            if ($payout->reversal_of || Payout::where('reversal_of', $payout->id)->exists()) {
                $this->fail('Операция уже сторнирована.');
            }
            $reversal = Payout::create(collect($payout->getAttributes())->except(['id', 'created_at', 'updated_at', 'idempotency_key', 'amount_minor', 'notes', 'reversal_of', 'paid_at'])->all() + [
                'idempotency_key' => (string) Str::uuid(), 'amount_minor' => -$payout->amount_minor,
                'notes' => $reason, 'reversal_of' => $payout->id, 'paid_at' => today()->toDateString(),
            ]);
            foreach ($payout->allocations as $a) {
                $reversal->allocations()->create(['accrual_id' => $a->accrual_id, 'amount_minor' => -$a->amount_minor]);
            }

            return $reversal;
        }, 3);
    }

    private function lockCommissionAccounts(array $beneficiaries): void
    {
        $actorId = auth()->id();
        $users = User::query()->whereKey([...$beneficiaries, $actorId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $actor = $users->get($actorId);
        abort_unless($actor?->active && $actor->role === 'owner', 403);
    }
}

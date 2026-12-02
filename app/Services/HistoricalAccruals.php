<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Order;
use App\Models\OrderFinancialTerms;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\RefundAllocation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class HistoricalAccruals
{
    public function __construct(private Ledger $ledger) {}

    /**
     * @return array{rows: list<array{kind: string, beneficiary_id: int, payer: string, rate_bps: int, amount_minor: int, currency: string}>, reason: ?string, terms_id: ?int, fingerprint: ?string}
     */
    public function preview(Payment $payment): array
    {
        $this->authorize();
        $payment = $payment->fresh();
        $order = $payment->order;
        $terms = $order->financialTerms;
        $reason = $this->blockingReason($payment, $order, $terms);

        return [
            'rows' => $reason === null ? $this->ledger->accrualRows($payment, $terms) : [],
            'reason' => $reason,
            'terms_id' => $terms?->id,
            'fingerprint' => $reason === null ? $this->fingerprint($payment, $terms) : null,
        ];
    }

    public function confirm(Payment $payment, int $termsId, string $fingerprint, string $reason): Payment
    {
        $this->authorize();
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => 'required|string|min:5|max:5000'])->validate();

        return DB::transaction(function () use ($payment, $termsId, $fingerprint, $reason): Payment {
            $order = Order::query()->lockForUpdate()->findOrFail($payment->order_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $terms = $order->financialTerms()->lockForUpdate()->first();
            $actorId = auth()->id();
            $users = User::query()->whereKey(array_filter([
                $actorId, $terms?->owner_id, $terms?->rop_id, $terms?->seller_id,
            ]))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($actorId);
            abort_unless($actor?->active && $actor->role === 'owner', 403);

            if ($payment->order_id !== $order->id || $terms?->id !== $termsId) {
                $this->fail('Финансовые условия изменились. Откройте предварительный расчёт заново.');
            }
            if ($this->alreadyConfirmed($payment, $terms, $fingerprint)) {
                return $payment;
            }
            if ($block = $this->blockingReason($payment, $order, $terms)) {
                $this->fail($block);
            }
            if (! hash_equals($this->fingerprint($payment, $terms), $fingerprint)) {
                $this->fail('Данные оплаты или условия изменились. Откройте предварительный расчёт заново.');
            }

            $rows = $this->ledger->accrualRows($payment, $terms);
            $accrualIds = [];
            foreach ($rows as $row) {
                $accrualIds[] = $payment->accruals()->create($row)->id;
            }

            // This audited exception preserves all original payment fields, including timestamps.
            DB::table('payments')->where('id', $payment->id)->update([
                'calculation_status' => 'calculated',
                'order_financial_terms_id' => $terms->id,
            ]);
            $payment->recordActivity('historical_accruals_confirmed', [
                'confirmed_at' => now()->toIso8601String(),
                'reason' => $reason,
                'original_paid_at' => $payment->paid_at->toDateString(),
                'order_financial_terms_id' => $terms->id,
                'accrual_ids' => $accrualIds,
                'fingerprint' => $fingerprint,
                'rows' => $rows,
                'before' => [
                    'calculation_status' => $payment->calculation_status,
                    'order_financial_terms_id' => $payment->order_financial_terms_id,
                ],
                'after' => ['calculation_status' => 'calculated', 'order_financial_terms_id' => $terms->id],
            ]);

            return $payment->fresh();
        });
    }

    private function authorize(): void
    {
        abort_unless(auth()->user()?->active && auth()->user()?->role === 'owner', 403);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['data.reason' => $message]);
    }

    private function blockingReason(Payment $payment, Order $order, ?OrderFinancialTerms $terms): ?string
    {
        if ($payment->reversal_of !== null || Payment::query()->where('reversal_of', $payment->id)->exists()) {
            return 'У оплаты есть сторно. Требуется отдельная ручная проверка.';
        }
        if (Refund::query()->where('order_id', $order->id)->exists()
            || RefundAllocation::query()->where('payment_id', $payment->id)->exists()) {
            return 'По заказу есть возврат или заявка на возврат. Требуется отдельная ручная проверка.';
        }
        if ($payment->accruals()->exists()) {
            return 'По оплате уже существуют начисления. Повторное начисление запрещено.';
        }
        if ($payment->calculation_status !== 'needs_clarification') {
            return 'Оплата не ожидает уточнения начислений.';
        }
        if ($payment->amount_minor <= 0 || $payment->currency !== 'UZS' || $order->currency !== 'UZS'
            || $payment->recipient !== 'SFP' || ! $payment->paid_at || $payment->paid_at->isFuture()) {
            return 'Некорректные сумма, валюта, получатель или дата оплаты. Требуется ручная проверка.';
        }
        if ($terms === null) {
            return 'Сначала подтвердите финансовые условия заказа.';
        }
        if ($terms->order_id !== $order->id
            || ($payment->order_financial_terms_id !== null && $payment->order_financial_terms_id !== $terms->id)
            || ($payment->manager_id !== null && $payment->manager_id !== $terms->seller_id)
            || ($order->initial_seller_id !== null && $order->initial_seller_id !== $terms->seller_id)
            || ($order->initial_seller_role !== null && $order->initial_seller_role !== $terms->seller_role)) {
            return 'Продавец или связь финансовых условий противоречат исходным данным. Требуется ручная проверка.';
        }
        if ($terms->owner_sfp_bps !== 500 || $terms->rop_sfp_bps !== 500
            || $terms->owner_funding_bps < 0 || $terms->owner_funding_bps > 500
            || $terms->rop_funding_bps < 0 || $terms->rop_funding_bps > 500
            || $terms->owner_id === $terms->rop_id
            || ! in_array($terms->seller_role, ['owner', 'rop', 'manager', 'designer'], true)
            || (in_array($terms->seller_role, ['owner', 'rop'], true) && ($terms->owner_funding_bps !== 0 || $terms->rop_funding_bps !== 0))) {
            return 'Сохранённые финансовые условия противоречат правилам распределения. Требуется ручная проверка.';
        }
        $recipients = array_unique([$terms->owner_id, $terms->rop_id, $terms->seller_id]);
        if (User::query()->whereKey($recipients)->count() !== count($recipients)) {
            return 'Не найден исторический получатель начислений. Требуется ручная проверка.';
        }

        return null;
    }

    private function fingerprint(Payment $payment, OrderFinancialTerms $terms): string
    {
        return hash('sha256', json_encode([
            'payment' => $payment->getAttributes(),
            'terms' => $terms->getAttributes(),
        ], JSON_THROW_ON_ERROR));
    }

    private function alreadyConfirmed(Payment $payment, OrderFinancialTerms $terms, string $fingerprint): bool
    {
        if ($payment->calculation_status !== 'calculated' || $payment->order_financial_terms_id !== $terms->id) {
            return false;
        }
        $activity = Activity::query()->where('subject_type', Payment::class)->where('subject_id', $payment->id)
            ->where('event', 'historical_accruals_confirmed')->first();
        if (! $activity || ! hash_equals($activity->changes['fingerprint'] ?? '', $fingerprint)) {
            return false;
        }
        $accruals = $payment->accruals()->orderBy('id')->get();
        $rows = $this->ledger->accrualRows($payment, $terms);

        return ($activity->changes['order_financial_terms_id'] ?? null) === $terms->id
            && ($activity->changes['accrual_ids'] ?? []) === $accruals->modelKeys()
            && ($activity->changes['rows'] ?? []) === $rows
            && $accruals->map(fn ($accrual): array => $accrual->only(array_keys($rows[0])))->all() === $rows;
    }
}

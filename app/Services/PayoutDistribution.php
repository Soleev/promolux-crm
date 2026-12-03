<?php

namespace App\Services;

use App\Models\Accrual;
use App\Models\CommissionSettlement;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

class PayoutDistribution
{
    public function __construct(private CommissionBalances $balances) {}

    private function authorize(): void
    {
        abort_unless(auth()->user()?->active && auth()->user()->role === 'owner', 403);
    }

    public static function payerLabel(string $payer): string
    {
        if (! preg_match('/^(owner|rop):(\d+)$/', $payer, $match)) {
            return $payer;
        }

        return User::ROLE_LABELS[$match[1]].' · '.(User::whereKey($match[2])->value('name') ?? '№ '.$match[2]);
    }

    public function totals(?string $from, ?string $until): array
    {
        $this->authorize();
        $until ??= today()->toDateString();
        $totals = ['sfp_remaining' => 0, 'manager_remaining' => 0, 'sfp_paid' => 0, 'manager_paid' => 0];
        $accounts = Accrual::where('currency', 'UZS')->select('payer', 'beneficiary_id')
            ->union(CommissionSettlement::where('currency', 'UZS')->select('payer', 'beneficiary_id'))->distinct()->get();
        foreach ($accounts as $account) {
            $key = $account->payer === 'SFP' ? 'sfp_remaining' : 'manager_remaining';
            $totals[$key] += $this->balances->balance($account->beneficiary_id, $account->payer, 'UZS', $until);
        }
        $paid = Payout::where('currency', 'UZS')->whereDate('paid_at', '<=', $until)
            ->when($from, fn ($q) => $q->whereDate('paid_at', '>=', $from))->groupBy('payer')
            ->selectRaw('payer, sum(amount_minor) as total')->get();
        foreach ($paid as $row) {
            $totals[$row->payer === 'SFP' ? 'sfp_paid' : 'manager_paid'] += (int) $row->total;
        }

        return $totals;
    }

    private function candidates(string $payer, string $date): Builder
    {
        return Accrual::query()->select('accruals.*')->join('payments', 'payments.id', '=', 'accruals.payment_id')
            ->where('accruals.payer', $payer)->where('accruals.currency', 'UZS')->where('accruals.amount_minor', '>', 0)
            ->whereDate('payments.paid_at', '<=', $date)->whereNull('payments.reversal_of')
            ->whereNotIn('payments.id', Payment::whereNotNull('reversal_of')->select('reversal_of'))
            ->withOutstandingAmounts()
            ->withSum(['allocations as paid_on_date' => fn ($q) => $q->whereHas('payout', fn ($p) => $p->whereDate('paid_at', '<=', $date))], 'amount_minor')
            ->withSum(['refundCommissionReversals as reversed_on_date' => fn ($q) => $q->whereDate('recorded_at', '<=', $date)], 'amount_minor')
            ->orderBy('payments.paid_at')->orderBy('accruals.id');
    }

    private function available(Accrual $row): int
    {
        return max(0, min($row->outstanding_minor, $row->amount_minor - $row->paid_on_date - $row->reversed_on_date));
    }

    public function search(string $payer, int $recipient, string $date, string $search): array
    {
        $this->authorize();
        $query = $this->candidates($payer, $date)->with('payment.order', 'beneficiary')
            ->when($payer !== 'SFP', fn ($q) => $q->where('beneficiary_id', $recipient))
            ->where(fn ($q) => $q->where('accruals.id', ctype_digit($search) ? (int) $search : 0)
                ->orWhereHas('payment.order', fn ($o) => $o->whereLike('number', '%'.$search.'%')));
        $options = [];
        foreach ($query->lazy(100) as $row) {
            if ($this->available($row) > 0) {
                $options[$row->id] = '#'.$row->id.' · '.$row->payment->order->number.' · '.$row->beneficiary->name.' · '.Money::display($this->available($row));
                if (count($options) >= 30) {
                    break;
                }
            }
        }

        return $options;
    }

    public function validated(array $input): array
    {
        $this->authorize();

        return Validator::make($input, [
            'idempotency_key' => 'required|uuid', 'payer' => 'required|string|max:100', 'recipient_id' => 'required|integer|exists:users,id',
            'paid_at' => 'required|date_format:Y-m-d|before_or_equal:today', 'amount' => 'required|string', 'notes' => 'nullable|string|max:5000',
            'mode' => 'required|in:auto,manual', 'currency' => 'sometimes|in:UZS',
            'allocations' => 'exclude_unless:mode,manual|required|array|min:1',
            'allocations.*.accrual_id' => 'required_with:allocations|integer|distinct', 'allocations.*.amount' => 'required_with:allocations|string',
        ])->validate();
    }

    public function accounts(array $data): array
    {
        $ids = [(int) $data['recipient_id']];
        if ($data['mode'] === 'manual' && $data['payer'] === 'SFP') {
            $ids = array_merge($ids, Accrual::whereKey(array_column($data['allocations'], 'accrual_id'))->distinct()->pluck('beneficiary_id')->all());
        }
        sort($ids);

        return array_values(array_unique($ids));
    }

    public function plan(array $data, array $accounts): array
    {
        $this->authorize();
        $amount = Money::parse($data['amount']);
        $remaining = $amount;
        $manual = collect($data['allocations'] ?? [])->mapWithKeys(fn ($a) => [(int) $a['accrual_id'] => Money::parse($a['amount'])])->all();
        $limits = $current = $eligible = $rows = $snapshot = [];
        foreach ($accounts as $id) {
            $current[$id] = $this->balances->balance($id, $data['payer'], 'UZS', today()->toDateString());
            $limits[$id] = $data['paid_at'] === today()->toDateString() ? $current[$id]
                : min($current[$id], $this->balances->balance($id, $data['payer'], 'UZS', $data['paid_at']));
            $eligible[$id] = 0;
        }
        $budget = $limits;
        foreach ($this->candidates($data['payer'], $data['paid_at'])->whereIn('beneficiary_id', $accounts)->cursor() as $row) {
            $id = $row->beneficiary_id;
            $available = $this->available($row);
            if (! $available) {
                continue;
            }
            $eligible[$id] += $available;
            $snapshot[$row->id] = $available;
            $part = $data['mode'] === 'manual' ? ($manual[$row->id] ?? 0) : max(0, min($remaining, $budget[$id], $available));
            if ($part > 0 && $part <= min($available, $budget[$id])) {
                $rows[$row->id] = $part;
                $budget[$id] -= $part;
                $remaining -= $part;
            }
        }
        $recipient = $data['recipient_id'];
        $valid = $amount > 0 && $remaining === 0 && ($data['mode'] !== 'manual' || count($manual) === count($rows));

        return ['balance' => $current[$recipient], 'maximum' => max(0, min($limits[$recipient], $eligible[$recipient])),
            'after' => $current[$recipient] - ($limits[$recipient] - $budget[$recipient]), 'count' => count($rows), 'valid' => $valid,
            'difference' => $eligible[$recipient] !== $limits[$recipient], 'eligible' => $eligible[$recipient], 'limit' => $limits[$recipient],
            'token' => hash_hmac('sha256', serialize([$this->requestHash($data), $snapshot, $limits, $current, $rows]), config('app.key')),
            'rows' => $rows];
    }

    public function requestHash(array $data): string
    {
        $allocations = collect($data['allocations'] ?? [])
            ->mapWithKeys(fn (array $row) => [(int) $row['accrual_id'] => Money::parse($row['amount'])])
            ->sortKeys()->all();

        return hash('sha256', json_encode([$data['idempotency_key'], $data['payer'], (int) $data['recipient_id'], $data['paid_at'],
            Money::parse($data['amount']), $data['mode'], $allocations, $data['notes'] ?? null], JSON_THROW_ON_ERROR));
    }

    public function preview(array $input): array
    {
        $data = $this->validated($input);

        return Arr::except($this->plan($data, $this->accounts($data)), 'rows');
    }
}

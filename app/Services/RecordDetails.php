<?php

namespace App\Services;

use App\Filament\CrmForms;
use App\Filament\Resources\CashReceipts\CashReceiptResource;
use App\Models\Accrual;
use App\Models\Activity;
use App\Models\CashReceipt;
use App\Models\Client;
use App\Models\Deal;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class RecordDetails
{
    public static function get(Model $record): array
    {
        Gate::authorize('view', $record);
        if ($record instanceof Activity) {
            return ['fields' => [], 'items' => [], 'related' => [], 'accruals' => [], 'allocations' => [],
                'history' => ActivityHistory::journal(collect([$record->loadMissing('actor:id,name')]))];
        }
        $owner = auth()->user()->role === 'owner';
        $attributes = collect($record->getAttributes())->except([
            'password', 'remember_token', 'idempotency_key', 'attachment', 'document', 'ordered_minor', 'confirmed_minor',
            'pending_minor', 'returned_minor', 'approved_refund_minor', 'has_blocking_refunds', 'has_unfinished_refunds', 'order_financial_terms_id', 'allocated_minor', 'refund_reversed_minor',
        ])->all();
        if (! $owner) {
            foreach (['kind', 'payer', 'rate_bps', 'calculation_status'] as $privateField) {
                unset($attributes[$privateField]);
            }
            if ($record instanceof Payout) {
                unset($attributes['notes']);
            }
        }
        foreach (['amount_minor', 'price_minor'] as $key) {
            if (isset($attributes[$key])) {
                $attributes[$key] = Money::display((int) $attributes[$key]);
            }
        }
        foreach (['created_at', 'updated_at', 'paid_at', 'due_at', 'email_verified_at'] as $key) {
            if (! empty($attributes[$key])) {
                $withTime = in_array($key, ['created_at', 'updated_at', 'email_verified_at']) || ($key === 'due_at' && $record instanceof Task);
                $attributes[$key] = CarbonImmutable::parse($attributes[$key])->timezone('Asia/Tashkent')->format($withTime ? 'd.m.Y H:i' : 'd.m.Y');
            }
        }
        if (isset($attributes['status'])) {
            $labels = match ($record::class) {
                Deal::class => CrmForms::dealStatuses(),
                Order::class => CrmForms::orderStatuses(),
                Task::class => CrmForms::taskStatuses(),
                default => [],
            };
            $attributes['status'] = $labels[$attributes['status']] ?? $attributes['status'];
        }
        if (isset($attributes['calculation_status'])) {
            $attributes['calculation_status'] = ['calculated' => 'Начислено', 'needs_clarification' => 'Требует уточнения'][$attributes['calculation_status']] ?? $attributes['calculation_status'];
        }
        if (isset($attributes['kind'])) {
            $attributes['kind'] = $record instanceof Accrual ? CrmForms::accrualLabel($record) : (CrmForms::kindLabels()[$attributes['kind']] ?? $attributes['kind']);
        }
        if ($owner && $record instanceof Accrual) {
            $attributes['rate_bps'] = CrmForms::rateLabel($record->rate_bps);
        }
        if ($record instanceof Task) {
            unset($attributes['manager_id'], $attributes['created_by']);
            $attributes['creator_name'] = $record->creator?->name ?? 'Не указан';
            $attributes['assignee_name'] = $record->manager?->name ?? 'Не указан';
            foreach (['client_id' => Client::class, 'deal_id' => Deal::class, 'order_id' => Order::class] as $field => $model) {
                if ($record->$field && ! CrmAccess::query($model)->whereKey($record->$field)->exists()) {
                    unset($attributes[$field]);
                }
            }
        }
        if ($record instanceof User) {
            $attributes['role'] = User::ROLE_LABELS[$record->role] ?? $record->role;
            $attributes['active'] = $record->active ? 'Разрешён' : 'Отключён';
        }
        if (isset($attributes['initial_seller_role'])) {
            $attributes['initial_seller_role'] = User::ROLE_LABELS[$attributes['initial_seller_role']] ?? 'Роль не указана';
        }
        $attributes = ActivityHistory::namedParticipants($attributes);
        $details = ['fields' => $attributes, 'items' => [], 'related' => [], 'history' => [], 'accruals' => [], 'allocations' => []];
        if ($record instanceof Deal || $record instanceof Order) {
            $rows = $record instanceof Deal ? ($record->items ?? []) : $record->items->toArray();
            $display = fn (int $minor) => $record->currency === 'UZS' ? Money::display($minor) : Money::format($minor).' '.$record->currency;
            foreach ($rows as $row) {
                $snapshot = $row['catalog_snapshot'] ?? [];
                $details['items'][] = [
                    'name' => $row['name'], 'quantity' => $snapshot['area'] ?? $row['quantity'],
                    'unit' => $snapshot['unit'] ?? '', 'supplier' => $snapshot['supplier'] ?? null,
                    'price' => $display($snapshot['rate_minor'] ?? $row['price_minor']),
                    'total' => $display($row['quantity'] * $row['price_minor']),
                    'snapshot' => $snapshot,
                ];
            }
        }
        if ($record instanceof Order) {
            $details['balanceOrder'] = CrmAccess::query(Order::class)->withPaymentTotals()->findOrFail($record->id);
            $details['payments'] = CrmAccess::query(Payment::class)->where('order_id', $record->id)->where('currency', $record->currency)->latest('paid_at')->latest('id')->get();
            $details['pendingCash'] = CashReceiptResource::getEloquentQuery()->withoutEagerLoads()->where('order_id', $record->id)->where('status', 'pending')->latest('collected_at')->get();
            $cancelledCash = CashReceiptResource::getEloquentQuery()->withoutEagerLoads()
                ->with('collector:id,name')->where('order_id', $record->id)->where('status', 'cancelled')
                ->whereNull('payment_id')->latest('collected_at')->latest('id')->get();
            $events = $cancelledCash->isEmpty() ? collect() : Activity::query()->where('subject_type', CashReceipt::class)
                ->whereIn('subject_id', $cancelledCash->modelKeys())
                ->where(fn ($query) => $query->where('event', 'cash_receipt_resolved')
                    ->orWhere(fn ($legacy) => $legacy->where('event', 'updated')->where('changes->after->status', 'cancelled')))
                ->with('actor:id,name')->latest('id')->get()->groupBy('subject_id');
            $details['cancelledCash'] = $cancelledCash->map(function (CashReceipt $cash) use ($events): array {
                $event = $events->get($cash->id)?->first();
                $kind = $event?->event === 'cash_receipt_resolved' ? ($event->changes['resolution'] ?? null) : null;

                return [
                    'cash' => $cash,
                    'status' => CashReceipt::CANCELLATION_KINDS[$kind] ?? 'Отменено',
                    'returnedOn' => $kind === 'returned' ? CarbonImmutable::parse($event->changes['returned_on'])->format('d.m.Y') : null,
                    'actor' => $event?->actor?->name,
                    'recordedAt' => $event?->created_at?->timezone('Asia/Tashkent')->format('d.m.Y H:i'),
                ];
            });
            if ($details['balanceOrder']->status === 'cancelled') {
                $details['cancellation'] = $details['balanceOrder']->currentCancellation;
            }
        }
        if ($record instanceof Client) {
            if (isset($attributes['contacts'])) {
                $details['fields']['contacts'] = ActivityHistory::formatList('contacts', $attributes['contacts']);
            }
            foreach ([Deal::class => 'Сделка', Order::class => 'Заказ', Task::class => 'Задача'] as $model => $label) {
                foreach (CrmAccess::query($model)->where('client_id', $record->id)->get() as $r) {
                    $details['related'][] = $label.' #'.$r->id.' · '.($r->number ?? $r->title);
                }
            }
        }
        if ($owner && $record instanceof Payment) {
            $details['accruals'] = CrmAccess::query(Accrual::class)->where('payment_id', $record->id)->with('beneficiary')->get();
        }
        if ($owner && $record instanceof Payout) {
            $details['allocations'] = $record->allocations()->with('accrual.beneficiary')->get();
        }
        if (in_array($record::class, [Client::class, Deal::class, Order::class, Task::class]) || auth()->user()->role === 'owner') {
            $details['history'] = ActivityHistory::forRecord($record);
        }

        return $details;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['idempotency_key', 'order_id', 'order_financial_terms_id', 'manager_id', 'managed_sale', 'collector_id', 'owner_id', 'rop_id', 'cashier_id', 'payment_id', 'collected_at', 'handed_at', 'amount_minor', 'status', 'reason'])]
class CashReceipt extends Model
{
    use Concerns\Audited;

    public const CANCELLATION_KINDS = [
        'error' => 'Ошибочная запись',
        'duplicate' => 'Дублирующая запись',
        'returned' => 'Наличные возвращены клиенту',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'managed_sale' => 'boolean', 'collected_at' => 'date', 'handed_at' => 'date'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function financialTerms(): BelongsTo
    {
        return $this->belongsTo(OrderFinancialTerms::class, 'order_financial_terms_id');
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collector_id');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }
}

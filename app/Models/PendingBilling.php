<?php

namespace App\Models;

use App\Services\SubscriptionFeeService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PendingBilling extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_INVOICED = 'invoiced';
    public const STATUS_EXPENSED = 'expensed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_POSTPONED = 'postponed';

    public const FEE_BALANCE_EXPRESSION = 'COALESCE(fee_difference_tl, expected_satis_tl - actual_satis_tl, -applied_fee_difference_tl, 0)';

    protected $table = 'pending_billings';

    protected $fillable = [
        'subscription_id',
        'period_start',
        'period_end',
        'period_quantity',
        'status',
        'is_deleted',
        'expected_alis_tl',
        'expected_alis_at_sale_tl',
        'expected_satis_tl',
        'exchange_rate_used',
        'amounts_updated_at',
        'supplier_invoice_number',
        'supplier_invoice_date',
        'supplier_invoice_quantity',
        'actual_alis_tl',
        'supplier_invoice_total_tl',
        'supplier_invoice_total_diff_tl',
        'actual_satis_tl',
        'fee_difference_tl',
        'applied_fee_difference_tl',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'period_quantity' => 'integer',
            'is_deleted' => 'boolean',
            'expected_alis_tl' => 'decimal:2',
            'expected_alis_at_sale_tl' => 'decimal:2',
            'expected_satis_tl' => 'decimal:2',
            'exchange_rate_used' => 'decimal:6',
            'amounts_updated_at' => 'datetime',
            'supplier_invoice_date' => 'date',
            'supplier_invoice_quantity' => 'integer',
            'actual_alis_tl' => 'decimal:2',
            'supplier_invoice_total_tl' => 'decimal:2',
            'supplier_invoice_total_diff_tl' => 'decimal:2',
            'actual_satis_tl' => 'decimal:2',
            'fee_difference_tl' => 'decimal:2',
            'applied_fee_difference_tl' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PendingBilling $billing): void {
            $billing->period_quantity ??= $billing->quantityForPeriod();
        });

        static::addGlobalScope('not_deleted', function (Builder $builder): void {
            $builder->where('is_deleted', false);
        });
    }

    public function scopeWithDeleted(Builder $query): Builder
    {
        return $query->withoutGlobalScope('not_deleted');
    }

    public function scopeOnlyDeleted(Builder $query): Builder
    {
        return $query->withoutGlobalScope('not_deleted')->where('is_deleted', true);
    }

    public static function feeBalancesBySubscription(array $subscriptionIds): array
    {
        return array_map(fn (int $cents) => $cents / 100.0, app(SubscriptionFeeService::class)->balances($subscriptionIds));
    }

    public static function orderFeeBalancesBySubscription(array $subscriptionIds): array
    {
        // Older invoices may have neither difference field populated even though
        // both sales amounts are known.
        return static::query()
            ->where('status', self::STATUS_INVOICED)
            ->whereIn('subscription_id', $subscriptionIds)
            ->groupBy('subscription_id')
            ->selectRaw('subscription_id, SUM('.self::FEE_BALANCE_EXPRESSION.') as total')
            ->pluck('total', 'subscription_id')
            ->map(fn ($total) => (float) $total)
            ->all();
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function quantityForPeriod(): int
    {
        if ($this->status === self::STATUS_INVOICED && $this->period_quantity !== null) {
            return $this->supplier_invoice_quantity ?? $this->period_quantity;
        }

        return $this->supplier_invoice_quantity
            ?? $this->historicalQuantity()
            ?? $this->period_quantity
            ?? (int) ($this->subscription?->quantity ?? 1);
    }

    public function expectedAmountsNeedQuantityCorrection(): bool
    {
        if ($this->actual_alis_tl !== null) {
            return false;
        }

        $historicalQuantity = $this->historicalQuantity();

        return $historicalQuantity !== null && $historicalQuantity !== $this->period_quantity;
    }

    public function historicalQuantity(): ?int
    {
        $subscription = $this->subscription;
        if ($subscription === null || $this->period_start === null) {
            return null;
        }

        // Manual changes can appear in both tables. Both copies carry the same quantities.
        $changes = $subscription->quantityChanges->toBase()
            ->concat($subscription->quantityHistories)
            ->sortBy(['effective_date', 'created_at', 'id']);

        $first = $changes->first();
        if ($first === null) {
            return null;
        }

        return $changes->last(fn ($change) => $change->effective_date->lte($this->period_start))?->new_quantity
            ?? $first->previous_quantity;
    }

    public function salesInvoiceLine(): HasOne
    {
        return $this->hasOne(SalesInvoiceLine::class, 'pending_billing_id');
    }

    public function expenseSettlementLine(): HasOne
    {
        return $this->hasOne(ExpenseSettlementLine::class, 'pending_billing_id');
    }
}

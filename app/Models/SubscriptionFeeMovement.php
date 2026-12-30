<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionFeeMovement extends Model
{
    public const TRANSFER = 'transfer';
    public const WAIVER = 'waiver';
    public const INVOICE = 'invoice';
    public const APPLICATION = 'application';

    protected $fillable = [
        'cari_id', 'source_subscription_id', 'target_subscription_id', 'transfer_id',
        'sales_invoice_id', 'sales_invoice_line_id', 'created_by', 'kind', 'amount_cents',
        'source_contract', 'target_contract', 'note', 'invoice_reference', 'reverted_at',
    ];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'reverted_at' => 'datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function applications(): HasMany
    {
        return $this->applicationHistory()->whereNull('reverted_at');
    }

    public function applicationHistory(): HasMany
    {
        return $this->hasMany(self::class, 'transfer_id');
    }

    public function scopeForHistory(Builder $query): void
    {
        $query->where('kind', '!=', self::APPLICATION)
            ->withExists('applications')
            ->with([
                'invoice:id,order_number,our_invoice_number',
                'author:id,name',
                'applicationHistory' => fn (HasMany $applications) => $applications->latest('id')
                    ->with('invoice:id,order_number,our_invoice_number'),
            ]);
    }

    public function getRemainingCentsAttribute(): int
    {
        return $this->amount_cents - (int) $this->applications_sum_amount_cents;
    }

    public function canCancelTransfer(): bool
    {
        return $this->kind === self::TRANSFER && $this->reverted_at === null
            && $this->amount_cents !== 0 && ! $this->applications_exists;
    }

    public function getUnsettledCentsAttribute(): int
    {
        return $this->amount_cents - (int) $this->issued_amount_cents;
    }
}

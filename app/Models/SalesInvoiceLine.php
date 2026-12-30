<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesInvoiceLine extends Model
{
    protected $table = 'sales_invoice_lines';

    protected $fillable = [
        'sales_invoice_id',
        'pending_billing_id',
        'line_amount_tl',
        'fee_subscription_id',
        'fee_vat_rate',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'line_amount_tl' => 'decimal:2',
        ];
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class);
    }

    public function scopeIssuedPriceDifferences(Builder $query): void
    {
        $query->whereNotNull('fee_subscription_id')->whereHas('salesInvoice', fn (Builder $invoice) => $invoice
            ->whereNotNull('our_invoice_number')->where('our_invoice_number', '!=', '')->whereNotNull('our_invoice_date'));
    }

    public function pendingBilling(): BelongsTo
    {
        return $this->belongsTo(PendingBilling::class);
    }

    public function feeSubscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'fee_subscription_id');
    }

    public function feeApplications(): HasMany
    {
        return $this->hasMany(SubscriptionFeeMovement::class)
            ->where('kind', SubscriptionFeeMovement::APPLICATION)->whereNull('reverted_at');
    }

    public function subscriptionForInvoice(): ?Subscription
    {
        return $this->pendingBilling?->subscription ?? $this->feeSubscription;
    }

    public function vatRate(): float
    {
        return (float) ($this->fee_vat_rate ?? $this->subscriptionForInvoice()?->vat_rate ?? 20);
    }

    public function invoiceDescription(?string $extra = null): string
    {
        $subscription = $this->subscriptionForInvoice();
        $parts = [$subscription?->product?->name ?? 'Hizmet'];
        if ($subscription?->sozlesme_no) {
            $parts[] = 'Sözleşme: *'.$subscription->sozlesme_no.'*';
        }
        if ($this->fee_subscription_id) {
            $parts[] = 'Fiyat farkı';
        }
        $extra ??= $this->description;
        if (filled($extra)) {
            $parts[] = trim($extra);
        }
        return preg_replace('/[\t\r\n]+/', ' ', implode(' - ', $parts));
    }

    public function atmacaLine(): string
    {
        $quantity = max(1, $this->pendingBilling?->quantityForPeriod() ?? 1);

        return implode("\t", [$this->invoiceDescription(), $quantity, number_format((float) $this->line_amount_tl / $quantity, 2, '.', ''), $this->vatRate(), 0]);
    }
}

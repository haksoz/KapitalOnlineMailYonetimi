<?php

namespace App\Services;

use App\Models\PendingBilling;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\Subscription;
use App\Models\SubscriptionFeeMovement as Movement;
use Illuminate\Support\Collection;

class SubscriptionFeeService
{
    /** @return array<int, int> */
    public function balances(array $subscriptionIds, bool $includeDrafts = false): array
    {
        if ($subscriptionIds === []) {
            return [];
        }

        $balances = array_map(fn (float $total) => (int) round($total * 100),
            PendingBilling::orderFeeBalancesBySubscription($subscriptionIds));
        $included = array_fill_keys($subscriptionIds, true);

        $movements = Movement::query()->whereNull('reverted_at')
            ->whereIn('kind', [Movement::WAIVER, Movement::INVOICE, Movement::APPLICATION])
            ->where(fn ($query) => $query->whereIn('source_subscription_id', $subscriptionIds)
                ->orWhereIn('target_subscription_id', $subscriptionIds))
            ->with('invoice:id,our_invoice_number')
            ->get();

        foreach ($movements as $movement) {
            $source = $movement->source_subscription_id;
            $target = $movement->target_subscription_id;
            $amount = $movement->amount_cents;

            // A transferred amount is included in the destination order's actual sale.
            if ($movement->kind === Movement::APPLICATION && $movement->invoice && isset($included[$target])) {
                $balances[$target] = ($balances[$target] ?? 0) + $amount;
            }

            if (isset($included[$source]) && ($movement->kind === Movement::WAIVER
                || ($movement->invoice && ($includeDrafts || filled($movement->invoice->our_invoice_number))))) {
                $balances[$source] = ($balances[$source] ?? 0) - $amount;
            }
        }

        return $balances;
    }

    public function remainingTransfers(int $cariId): Collection
    {
        return Movement::query()->where('cari_id', $cariId)->where('kind', Movement::TRANSFER)
            ->whereNull('reverted_at')
            ->withExists('applications')
            ->withSum('applications', 'amount_cents')
            ->withSum(['applications as issued_amount_cents' => fn ($query) => $query->whereHas('invoice',
                fn ($invoice) => $invoice->whereNotNull('our_invoice_number')->where('our_invoice_number', '!=', ''))], 'amount_cents')
            ->orderBy('id')->get()
            ->filter(fn (Movement $transfer) => $transfer->unsettled_cents !== 0);
    }

    /**
     * Each pool contains the destination's own balance and the available amounts from its predecessors.
     *
     * @return array<int, list<array{amount: int, transfer: ?Movement}>>
     */
    public function invoicePools(int $cariId, array $subscriptionIds): array
    {
        if ($subscriptionIds === []) {
            return [];
        }

        $transfers = $this->remainingTransfers($cariId);
        $sources = $transfers->pluck('source_subscription_id')->all();
        $ownedIds = Subscription::query()->where('customer_cari_id', $cariId)
            ->whereIn('id', array_unique([...$subscriptionIds, ...$sources]))->pluck('id')->all();
        $balances = $this->balances($ownedIds, includeDrafts: true);
        $pools = array_fill_keys($subscriptionIds, []);

        foreach ($transfers as $transfer) {
            $source = $transfer->source_subscription_id;
            $target = $transfer->target_subscription_id;
            $available = $balances[$source] ?? 0;
            $remaining = $transfer->remaining_cents;
            $amount = ($available <=> 0) === ($remaining <=> 0)
                ? ($remaining <=> 0) * min(abs($available), abs($remaining))
                : 0;
            $balances[$source] = $available - $amount;

            if ($amount !== 0 && isset($pools[$target])) {
                $pools[$target][] = ['amount' => $amount, 'transfer' => $transfer];
            }
        }

        foreach ($pools as $subscriptionId => &$pool) {
            if ($amount = $balances[$subscriptionId] ?? 0) {
                array_unshift($pool, ['amount' => $amount, 'transfer' => null]);
            }
        }

        return $pools;
    }

    /**
     * Allocate a signed invoice adjustment. Offset opposite balances together when the net is applied.
     *
     * @param list<array{amount: int, transfer: ?Movement}> $pool
     * @return list<array{amount: int, transfer: ?Movement}>
     */
    public function allocate(array &$pool, int $amount, bool $selected = false): array
    {
        $total = array_sum(array_column($pool, 'amount'));
        if ($amount === 0 && (! $selected || $total !== 0)) {
            return [];
        }

        $direction = $total <=> 0;
        $opposite = $direction === 0 ? 0 : array_sum(array_filter(
            array_column($pool, 'amount'), fn (int $part) => ($part <=> 0) === -$direction
        ));
        $remaining = $amount - $opposite;
        $allocations = [];

        foreach ($pool as &$entry) {
            $available = $entry['amount'];
            $applied = $direction === 0 || ($available <=> 0) === -$direction
                ? $available
                : $direction * min(abs($available), abs($remaining));
            if ($applied === 0) {
                continue;
            }
            if (($applied <=> 0) === $direction) {
                $remaining -= $applied;
            }
            $allocations[] = ['amount' => $applied, 'transfer' => $entry['transfer']];
            $entry['amount'] -= $applied;
        }

        return $allocations;
    }

    public function recordApplications(SalesInvoice $invoice, SalesInvoiceLine $line, array $allocations): void
    {
        $transferred = collect($allocations)->filter(fn (array $part) => $part['transfer'] !== null)
            ->groupBy(fn (array $part) => $part['transfer']->id);
        foreach ($transferred as $parts) {
            $transfer = $parts->first()['transfer'];
            Movement::create([
                'cari_id' => $invoice->customer_cari_id,
                'source_subscription_id' => $transfer->source_subscription_id,
                'target_subscription_id' => $transfer->target_subscription_id,
                'transfer_id' => $transfer->id,
                'sales_invoice_id' => $invoice->id,
                'sales_invoice_line_id' => $line->id,
                'created_by' => auth()->id(),
                'kind' => Movement::APPLICATION,
                'amount_cents' => $parts->sum('amount'),
                'source_contract' => $transfer->source_contract,
                'target_contract' => $transfer->target_contract,
            ]);
        }
    }

    public function hasEnded(Subscription $subscription): bool
    {
        return $subscription->durum === Subscription::DURUM_CANCELLED
            || ($subscription->durum === Subscription::DURUM_ACTIVE && ! $subscription->auto_renew
                && $subscription->bitis_tarihi?->lte(today()) === true
                && $subscription->baslangic_tarihi?->gt(today()) !== true);
    }
}

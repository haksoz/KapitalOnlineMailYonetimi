<?php

namespace App\Services;

use App\Models\ExchangeRate;
use App\Models\PendingBilling;
use App\Models\SalesInvoiceLine;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AdminCariLedgerReportService
{
    private ?float $fallbackUsdRate = null;

    /**
     * Filtrelere göre yalnızca genel (grand) finansal toplamları hesaplar.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, float>
     */
    public function calculateGrandTotals(array $filters): array
    {
        $report = $this->build($filters, includeGroupedTotals: false, includeGrandTotals: true);

        return $report['grandTotals'];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  bool  $includeGroupedTotals  cari bazlı dip toplamlar hesaplansın mı?
     * @param  bool  $includeGrandTotals    genel toplamlar hesaplansın mı?
     * @return array{
     *   rows: \Illuminate\Support\Collection<int, array<string, mixed>>,
     *   groupedTotals: array<int, array<string, float|string|null>>,
     *   grandTotals: array<string, float>,
     *   meta: array<string, mixed>
     * }
     */
    public function build(array $filters, bool $includeGroupedTotals = false, bool $includeGrandTotals = false): array
    {
        $pendingBillings = $this->buildBaseQuery($filters)->get();

        $rows = collect();
        foreach ($pendingBillings as $pendingBilling) {
            if (! ($filters['fee_balance'] ?? false)) {
                $rows->push($this->makeAlisRow($pendingBilling));
            }

            $rows->push($this->makeSatisRow($pendingBilling));
        }

        $rows = $rows->concat($this->standaloneFeeRows($filters));

        $movementType = $filters['movement_type'] ?? null;
        if (in_array($movementType, ['alis', 'satis'], true)) {
            $rows = $rows
                ->filter(fn (array $row) => ($row['hareket_tipi'] ?? null) === $movementType)
                ->values();
        }

        $rows = $rows->sortBy([
            ['islem_tarihi_sort', 'asc'],
            ['cari_unvan', 'asc'],
            ['period_start', 'asc'],
            ['hareket_tipi_order', 'asc'],
            ['pending_billing_id', 'asc'],
        ])->values();

        $groupedTotals = [];
        if ($includeGroupedTotals) {
            $groupedRows = $rows->groupBy('cari_unvan');
            foreach ($groupedRows as $cariName => $cariRows) {
                $groupedTotals[] = $this->calculateTotalsForGroup($cariRows, (string) $cariName);
            }
        }

        $grandTotals = [];
        if ($includeGrandTotals) {
            $grandTotals = $this->calculateGrandTotalsFromRows($rows);
        }

        return [
            'rows' => $rows,
            'groupedTotals' => $groupedTotals,
            'grandTotals' => $grandTotals,
            'meta' => [
                'row_count' => $rows->count(),
                'record_count' => $pendingBillings->count(),
                'filters' => $filters,
            ],
        ];
    }

    private function standaloneFeeRows(array $filters): Collection
    {
        if (($filters['fee_balance'] ?? false) || ($filters['movement_type'] ?? null) === 'alis'
            || (! empty($filters['statuses']) && ! in_array(PendingBilling::STATUS_INVOICED, $filters['statuses'], true))) {
            return collect();
        }

        return SalesInvoiceLine::query()->issuedPriceDifferences()
            ->with(['salesInvoice.customerCari', 'feeSubscription.product'])
            ->when($filters['subscription_id'] ?? null, fn ($query, $id) => $query->where('fee_subscription_id', $id))
            ->whereHas('feeSubscription', function ($query) use ($filters): void {
                $query->when($filters['product_id'] ?? null, fn ($q, $id) => $q->where('product_id', $id))
                    ->when($filters['contract_no'] ?? null, fn ($q, $number) => $q->where('sozlesme_no', 'like', '%'.$number.'%'));
            })
            ->whereHas('salesInvoice', function ($query) use ($filters): void {
                $query->when($filters['cari_id'] ?? null, fn ($q, $id) => $q->where('customer_cari_id', $id))
                    ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('our_invoice_date', '>=', $date))
                    ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('our_invoice_date', '<=', $date))
                    ->when($filters['period_year'] ?? null, fn ($q, $year) => $q->whereYear('our_invoice_date', $year))
                    ->when($filters['period_month'] ?? null, fn ($q, $month) => $q->whereMonth('our_invoice_date', $month));
            })->get()->map(function (SalesInvoiceLine $line): array {
                $invoice = $line->salesInvoice;
                $date = $invoice->our_invoice_date->format('Y-m-d');
                $amount = (float) $line->line_amount_tl;

                return [
                    'cari_id' => $invoice->customer_cari_id,
                    'cari_unvan' => $invoice->customerCari?->short_name ?: $invoice->customerCari?->name ?: 'Tanımsız Cari',
                    'pending_billing_id' => null,
                    'period_start' => $date,
                    'donem' => $invoice->our_invoice_date->format('m/Y'),
                    'durum' => PendingBilling::STATUS_INVOICED,
                    'sozlesme_no' => $line->feeSubscription->sozlesme_no,
                    'urun_adi' => $line->feeSubscription->product?->name,
                    'hareket_tipi' => 'satis',
                    'hareket_tipi_label' => 'Fiyat farkı satışı',
                    'hareket_tipi_order' => 2,
                    'islem_tarihi' => $date,
                    'islem_tarihi_sort' => $date,
                    'beklenen_alis_tl' => 0.0,
                    'gerceklesen_alis_tl' => 0.0,
                    'fark_alis_tl' => 0.0,
                    'beklenen_satis_tl' => 0.0,
                    'gerceklesen_satis_tl' => $amount,
                    'fark_satis_tl' => -$amount,
                    'alis_fatura_no' => null,
                    'alis_fatura_tarihi' => null,
                    'satis_fatura_no' => $invoice->our_invoice_number,
                    'satis_fatura_tarihi' => $date,
                ];
            });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildBaseQuery(array $filters): Builder
    {
        $query = PendingBilling::query()
            ->with([
                'subscription.customerCari',
                'subscription.product',
                'salesInvoiceLine.salesInvoice',
                'expenseSettlementLine.expenseSettlement',
            ]);

        $statuses = $filters['statuses'] ?? [
            PendingBilling::STATUS_PENDING,
            PendingBilling::STATUS_POSTPONED,
            PendingBilling::STATUS_INVOICED,
            PendingBilling::STATUS_EXPENSED,
        ];
        if (is_array($statuses) && $statuses !== []) {
            $query->whereIn('status', $statuses);
        }

        if ($filters['fee_balance'] ?? false) {
            $query->select('pending_billings.*')
                ->selectRaw(PendingBilling::FEE_BALANCE_EXPRESSION.' as ledger_fee_balance')
                ->where('status', PendingBilling::STATUS_INVOICED)
                ->whereRaw(PendingBilling::FEE_BALANCE_EXPRESSION.' <> 0');
        }

        $cariId = $filters['cari_id'] ?? null;
        if ($cariId !== null && $cariId !== '') {
            $query->whereHas('subscription', function (Builder $builder) use ($cariId): void {
                $builder->where('customer_cari_id', (int) $cariId);
            });
        }

        $productId = $filters['product_id'] ?? null;
        if ($productId !== null && $productId !== '') {
            $query->whereHas('subscription', function (Builder $builder) use ($productId): void {
                $builder->where('product_id', (int) $productId);
            });
        }

        if (isset($filters['subscription_id'])) {
            $query->where('subscription_id', $filters['subscription_id']);
        }

        $contractNo = $filters['contract_no'] ?? null;
        if ($contractNo !== null && $contractNo !== '') {
            $query->whereHas('subscription', function (Builder $builder) use ($contractNo): void {
                $builder->where('sozlesme_no', 'like', '%' . $contractNo . '%');
            });
        }

        $from = $filters['from'] ?? null;
        if ($from) {
            $query->whereDate('period_start', '>=', $from);
        }

        $to = $filters['to'] ?? null;
        if ($to) {
            $query->whereDate('period_start', '<=', $to);
        }

        $periodYear = $filters['period_year'] ?? null;
        if ($periodYear) {
            $query->whereYear('period_start', (int) $periodYear);
        }

        $periodMonth = $filters['period_month'] ?? null;
        if ($periodMonth) {
            $query->whereMonth('period_start', (int) $periodMonth);
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function makeAlisRow(PendingBilling $pendingBilling): array
    {
        $actual = $this->toFloatOrZero($pendingBilling->actual_alis_tl);
        $expected = $this->toFloatOrZero($pendingBilling->expected_alis_tl);
        $expectedAtSale = $pendingBilling->expected_alis_at_sale_tl;

        if ($expectedAtSale !== null) {
            $expected = (float) $expectedAtSale;
        } elseif ($actual > 0) {
            $expected = $actual;
        } elseif (($pendingBilling->expected_alis_tl === null || $pendingBilling->expected_alis_tl === '') && $actual === 0.0) {
            $sub = $pendingBilling->subscription;
            $usdAlis = $sub?->usd_birim_alis !== null && $sub->usd_birim_alis !== '' ? (float) $sub->usd_birim_alis : null;
            $qty = (int) ($sub?->quantity ?? 1);

            if ($usdAlis !== null && $usdAlis > 0 && $qty > 0) {
                if ($sub?->isTry()) {
                    $expected = $usdAlis * $qty;
                } else {
                    $rate = $pendingBilling->exchange_rate_used !== null && $pendingBilling->exchange_rate_used !== ''
                        ? (float) $pendingBilling->exchange_rate_used
                        : $this->getFallbackUsdRate();

                    if ($rate !== null) {
                        $expected = $usdAlis * $qty * $rate;
                    }
                }
            }
        }

        $supplierInvoiceDate = $pendingBilling->supplier_invoice_date?->format('Y-m-d');

        return [
            'cari_id' => $pendingBilling->subscription->customerCari?->id,
            'cari_unvan' => $pendingBilling->subscription->customerCari?->short_name
                ?: $pendingBilling->subscription->customerCari?->name
                ?: 'Tanımsız Cari',
            'pending_billing_id' => $pendingBilling->id,
            'period_start' => $pendingBilling->period_start?->format('Y-m-d'),
            'donem' => $pendingBilling->period_start?->format('m/Y'),
            'durum' => $pendingBilling->status,
            'sozlesme_no' => $pendingBilling->subscription->sozlesme_no,
            'urun_adi' => $pendingBilling->subscription->product?->name,
            'hareket_tipi' => 'alis',
            'hareket_tipi_label' => 'Alış',
            'hareket_tipi_order' => 1,
            'islem_tarihi' => $supplierInvoiceDate ?: $pendingBilling->period_start?->format('Y-m-d'),
            'islem_tarihi_sort' => $supplierInvoiceDate ?: $pendingBilling->period_start?->format('Y-m-d'),
            'beklenen_alis_tl' => $expected,
            'gerceklesen_alis_tl' => $actual,
            'fark_alis_tl' => $actual - $expected,
            'beklenen_satis_tl' => 0.0,
            'gerceklesen_satis_tl' => 0.0,
            'fark_satis_tl' => 0.0,
            'alis_fatura_no' => $pendingBilling->supplier_invoice_number,
            'alis_fatura_tarihi' => $supplierInvoiceDate,
            'satis_fatura_no' => null,
            'satis_fatura_tarihi' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function makeSatisRow(PendingBilling $pendingBilling): array
    {
        $expected = $this->toFloatOrZero($pendingBilling->expected_satis_tl);
        $actual = $this->toFloatOrZero($pendingBilling->actual_satis_tl);
        $salesInvoice = $pendingBilling->salesInvoiceLine?->salesInvoice;
        $salesInvoiceDate = $salesInvoice?->our_invoice_date?->format('Y-m-d');
        $expenseSettlement = $pendingBilling->expenseSettlementLine?->expenseSettlement;
        $settlementDate = $expenseSettlement?->settlement_date?->format('Y-m-d');
        $islemTarihi = $salesInvoiceDate ?: ($settlementDate ?: $pendingBilling->period_start?->format('Y-m-d'));

        return [
            'cari_id' => $pendingBilling->subscription->customerCari?->id,
            'cari_unvan' => $pendingBilling->subscription->customerCari?->short_name
                ?: $pendingBilling->subscription->customerCari?->name
                ?: 'Tanımsız Cari',
            'pending_billing_id' => $pendingBilling->id,
            'period_start' => $pendingBilling->period_start?->format('Y-m-d'),
            'donem' => $pendingBilling->period_start?->format('m/Y'),
            'durum' => $pendingBilling->status,
            'sozlesme_no' => $pendingBilling->subscription->sozlesme_no,
            'urun_adi' => $pendingBilling->subscription->product?->name,
            'hareket_tipi' => 'satis',
            'hareket_tipi_label' => 'Satış',
            'hareket_tipi_order' => 2,
            'islem_tarihi' => $islemTarihi,
            'islem_tarihi_sort' => $islemTarihi,
            'beklenen_alis_tl' => 0.0,
            'gerceklesen_alis_tl' => 0.0,
            'fark_alis_tl' => 0.0,
            'beklenen_satis_tl' => $expected,
            'gerceklesen_satis_tl' => $actual,
            // Sipariş ekranı ile aynı kural: Satış Fark = Beklenen - Gerçekleşen
            'fark_satis_tl' => $this->toFloatOrZero($pendingBilling->ledger_fee_balance ?? ($expected - $actual)),
            'alis_fatura_no' => null,
            'alis_fatura_tarihi' => null,
            'satis_fatura_no' => $salesInvoice?->our_invoice_number ?: $expenseSettlement?->gider_number,
            'satis_fatura_tarihi' => $salesInvoiceDate ?: $settlementDate,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, float|string|null>
     */
    private function calculateTotalsForGroup(Collection $rows, string $cariName): array
    {
        return [
            'cari_unvan' => $cariName,
            'beklenen_alis_tl' => (float) $rows->sum('beklenen_alis_tl'),
            'gerceklesen_alis_tl' => (float) $rows->sum('gerceklesen_alis_tl'),
            'fark_alis_tl' => (float) $rows->sum('fark_alis_tl'),
            'beklenen_satis_tl' => (float) $rows->sum('beklenen_satis_tl'),
            'gerceklesen_satis_tl' => (float) $rows->sum('gerceklesen_satis_tl'),
            'fark_satis_tl' => (float) $rows->sum('fark_satis_tl'),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, float>
     */
    private function calculateGrandTotalsFromRows(Collection $rows): array
    {
        return [
            'beklenen_alis_tl' => (float) $rows->sum('beklenen_alis_tl'),
            'gerceklesen_alis_tl' => (float) $rows->sum('gerceklesen_alis_tl'),
            'fark_alis_tl' => (float) $rows->sum('fark_alis_tl'),
            'beklenen_satis_tl' => (float) $rows->sum('beklenen_satis_tl'),
            'gerceklesen_satis_tl' => (float) $rows->sum('gerceklesen_satis_tl'),
            'fark_satis_tl' => (float) $rows->sum('fark_satis_tl'),
        ];
    }

    private function getFallbackUsdRate(): ?float
    {
        if ($this->fallbackUsdRate !== null) {
            return $this->fallbackUsdRate;
        }

        $usd = ExchangeRate::where('currency_code', 'USD')
            ->where('effective_date', Carbon::today()->toDateString())
            ->first();

        if ($usd?->forex_selling !== null && $usd->forex_selling !== '') {
            $this->fallbackUsdRate = (float) $usd->forex_selling;
            return $this->fallbackUsdRate;
        }

        $usdLast = ExchangeRate::where('currency_code', 'USD')
            ->whereNotNull('forex_selling')
            ->orderByDesc('effective_date')
            ->first();

        $this->fallbackUsdRate = $usdLast?->forex_selling !== null && $usdLast->forex_selling !== ''
            ? (float) $usdLast->forex_selling
            : null;

        return $this->fallbackUsdRate;
    }

    private function toFloatOrZero(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        return (float) $value;
    }
}

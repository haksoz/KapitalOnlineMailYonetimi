<?php

namespace App\Http\Controllers;

use App\Models\Cari;
use App\Models\PendingBilling;
use App\Models\SalesInvoiceLine;
use App\Models\Subscription;
use App\Services\PendingBillingService;
use App\Services\SubscriptionRenewalService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class SubscriptionMonitorController extends Controller
{
    public const STATUS_TAMAMLANDI = 'Tamamlandı';
    public const STATUS_EKSIK_SIPARIS = 'Eksik sipariş var';
    public const STATUS_FATURALANMAMIS = 'Faturalandırılmamış siparişler var';

    public function index(Request $request, PendingBillingService $pendingBillingService, SubscriptionRenewalService $renewalService): View
    {
        $request->validate(['sozlesme_no' => ['nullable', 'string', 'max:255']]);
        $contractNumber = trim((string) $request->input('sozlesme_no', ''));
        $year = (int) $request->input('year', Carbon::today()->year);
        $month = (int) $request->input('month', Carbon::today()->month);
        $statusFilter = $request->input('status', '');
        $purchaseMissingOnly = $request->boolean('alis_eksik') || $statusFilter === 'alis_eksik';
        if ($statusFilter === 'alis_eksik') {
            $statusFilter = '';
        }
        $search = trim((string) $request->input('search', ''));

        $monthStart = Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth();

        // Bu ay ile kesişen abonelikler
        // Geçmiş aylar için iptal edilmiş abonelikleri de dahil et (o dönemde aktiflerdi)
        $isCurrentOrFutureMonth = $monthEnd->gte(Carbon::today()->startOfMonth());

        $subscriptions = Subscription::query()
            ->when($contractNumber !== '', fn ($q) => $q->where('sozlesme_no', 'like', '%'.$contractNumber.'%'))
            ->when($isCurrentOrFutureMonth, function ($q) {
                $q->where('durum', Subscription::DURUM_ACTIVE);
            }, function ($q) {
                $q->whereIn('durum', [Subscription::DURUM_ACTIVE, Subscription::DURUM_CANCELLED]);
            })
            ->whereNotNull('baslangic_tarihi')
            ->whereNotNull('bitis_tarihi')
            ->where('baslangic_tarihi', '<=', $monthEnd)
            ->where('bitis_tarihi', '>', $monthStart)
            ->with(['customerCari', 'product'])
            ->get();

        // Cari bazlı grupla
        $byCustomer = $subscriptions->groupBy('customer_cari_id');

        $customerSummaries = [];
        $customerIds = $byCustomer->keys()->filter()->all();

        // İlgili cariler için bu ayın pending_billings ve faturaları
        if (! empty($customerIds)) {
            $pendingForMonth = PendingBilling::query()
                ->whereBetween('period_start', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->whereHas('subscription', function ($q) use ($customerIds) {
                    $q->whereIn('customer_cari_id', $customerIds);
                })
                ->with(['subscription.customerCari', 'salesInvoiceLine.salesInvoice', 'expenseSettlementLine.expenseSettlement'])
                ->get();

            $pendingBySubscription = $pendingForMonth->groupBy('subscription_id');

            // Geri dönüşümdeki sipariş bu dönem için bilinçli kapatmadır.
            // Abone takipte eksik sipariş gibi görünmez ve yeniden açılmaz.
            $deletedBySubscription = PendingBilling::query()
                ->onlyDeleted()
                ->whereBetween('period_start', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->whereHas('subscription', function ($q) use ($customerIds) {
                    $q->whereIn('customer_cari_id', $customerIds);
                })
                ->get()
                ->groupBy('subscription_id');

            /** @var \Illuminate\Support\Collection<int, SalesInvoiceLine> $invoiceLinesForMonth */
            $invoiceLinesForMonth = SalesInvoiceLine::query()
                ->whereIn('pending_billing_id', $pendingForMonth->pluck('id')->all())
                ->whereHas('salesInvoice', function ($q): void {
                    // Hizmet dönemi seçilen aya aittir; fatura daha sonra kesilmiş olabilir.
                    $q->whereNotNull('our_invoice_date')
                        ->whereNotNull('our_invoice_number')
                        ->whereRaw("TRIM(our_invoice_number) <> ''");
                })
                ->with('salesInvoice')
                ->get();

            $invoicedPendingIds = $invoiceLinesForMonth
                ->pluck('pending_billing_id')
                ->filter()
                ->unique()
                ->values();

            $expensedPendingIds = $pendingForMonth
                ->where('status', PendingBilling::STATUS_EXPENSED)
                ->pluck('id')
                ->values();

            $completedPendingIds = $invoicedPendingIds->merge($expensedPendingIds)->unique()->values();

            foreach ($byCustomer as $customerId => $subs) {
                /** @var \Illuminate\Support\Collection<int, Subscription> $subs */
                /** @var Cari|null $cari */
                $cari = $subs->first()?->customerCari;

                // Bu ay için gerçekten dönem beklenen abonelikler.
                // Takvim kesişmesi yetmez: sipariş, faturalama günü bitişten önceyse açılır.
                // İptal edilmiş ve o ayda dönemi olmayan kayıt eksik sipariş sayılmaz.
                // Otomatik yenilemesi açık aktif abonelik, bitişi bu ay sonuna uzatılınca
                // dönem açılacaksa listede kalır; "Bu ay için siparişleri oluştur" bunu yapar.
                $effectiveSubs = $subs->filter(function (Subscription $sub) use ($year, $month, $pendingBySubscription, $deletedBySubscription, $pendingBillingService, $renewalService): bool {
                    $hasOrderInMonth = $pendingBySubscription->has($sub->id);
                    $periodWasDeleted = $deletedBySubscription->has($sub->id);

                    return $this->subscriptionIsExpectedInMonth(
                        $sub,
                        $year,
                        $month,
                        $hasOrderInMonth,
                        $periodWasDeleted,
                        $pendingBillingService,
                        $renewalService,
                    );
                });

                $subscriptionCount = $effectiveSubs->count();
                if ($subscriptionCount === 0) {
                    // Bu ay için bu carinin hiçbir aboneliği dönem üretmiyor; satırı tamamen atla.
                    continue;
                }

                $expectedPeriods = $subscriptionCount;

                $customerSubscriptionIds = $effectiveSubs->pluck('id')->all();
                $pendingForCustomer = $pendingForMonth->whereIn('subscription_id', $customerSubscriptionIds);
                $pendingCount = $pendingForCustomer->count();

                // Statüsü Faturalandı veya Giderleştirildi olan sipariş sayısı
                $billedCount = $pendingForCustomer
                    ->whereIn('status', [PendingBilling::STATUS_INVOICED, PendingBilling::STATUS_EXPENSED])
                    ->count();

                // Alış faturası atanmış sipariş sayısı (supplier_invoice_number veya supplier_invoice_date dolu)
                $supplierInvoicedCount = $pendingForCustomer->filter(function ($pb) {
                    $hasNumber = $pb->supplier_invoice_number !== null && trim((string) $pb->supplier_invoice_number) !== '';
                    $hasDate = $pb->supplier_invoice_date !== null;

                    return $hasNumber || $hasDate;
                })->count();

                $purchaseMissing = $supplierInvoicedCount < $pendingCount;

                $invoicedCount = $pendingForCustomer
                    ->whereIn('id', $completedPendingIds)
                    ->count();

                $status = self::STATUS_TAMAMLANDI;
                if ($pendingCount < $expectedPeriods) {
                    $status = self::STATUS_EKSIK_SIPARIS;
                } elseif ($invoicedCount < $pendingCount) {
                    $status = self::STATUS_FATURALANMAMIS;
                }

                // O ay için her beklenen abonelik/dönemin tek tek durumu (akordeon detayı)
                $details = [];
                foreach ($effectiveSubs as $sub) {
                    $pb = $pendingForCustomer->firstWhere('subscription_id', $sub->id);
                    $supplierInvoiced = $pb && (
                        ($pb->supplier_invoice_number !== null && trim((string) $pb->supplier_invoice_number) !== '')
                        || $pb->supplier_invoice_date !== null
                    );
                    $salesInvoiced = $pb && $invoicedPendingIds->contains($pb->id);
                    $salesFatInvoiced = $pb && $pb->status === PendingBilling::STATUS_INVOICED;
                    $expensed = $pb && $pb->status === PendingBilling::STATUS_EXPENSED;
                    $giderNumber = $pb?->expenseSettlementLine?->expenseSettlement?->gider_number;

                    $details[] = [
                        'subscription' => $sub,
                        'pending_billing' => $pb,
                        'supplier_invoiced' => $supplierInvoiced,
                        'sales_fat_invoiced' => $salesFatInvoiced,
                        'sales_invoiced' => $salesInvoiced,
                        'expensed' => $expensed,
                        'gider_number' => $giderNumber,
                    ];
                }

                $customerSummaries[] = [
                    'customer' => $cari,
                    'subscription_count' => $subscriptionCount,
                    'expected_periods' => $expectedPeriods,
                    'pending_count' => $pendingCount,
                    'supplier_invoiced_count' => $supplierInvoicedCount,
                    'purchase_missing' => $purchaseMissing,
                    'billed_count' => $billedCount,
                    'invoiced_count' => $invoicedCount,
                    'status' => $status,
                    'details' => $details,
                ];
            }
        }

        $statusMap = [
            'tamamlandi' => self::STATUS_TAMAMLANDI,
            'eksik' => self::STATUS_EKSIK_SIPARIS,
            'faturalanmamis' => self::STATUS_FATURALANMAMIS,
        ];
        if ($purchaseMissingOnly) {
            $customerSummaries = array_values(array_filter($customerSummaries, fn (array $row): bool => $row['purchase_missing']));
        }
        if ($statusFilter !== '' && isset($statusMap[$statusFilter])) {
            $customerSummaries = array_values(array_filter($customerSummaries, function (array $row) use ($statusMap, $statusFilter): bool {
                return ($row['status'] ?? '') === $statusMap[$statusFilter];
            }));
        }

        if ($search !== '') {
            $normalizedSearch = mb_strtolower($search);
            $customerSummaries = array_values(array_filter($customerSummaries, function (array $row) use ($normalizedSearch): bool {
                $cari = $row['customer'];

                return $cari !== null && (
                    str_contains(mb_strtolower((string) $cari->short_name), $normalizedSearch)
                    || str_contains(mb_strtolower((string) $cari->name), $normalizedSearch)
                );
            }));
        }

        // İstatistik kutucukları için toplamlar (filtrelenmiş listeye göre)
        $totals = [
            'customer_count' => count($customerSummaries),
            'subscription_count' => array_sum(array_column($customerSummaries, 'subscription_count')),
            'pending_count' => array_sum(array_column($customerSummaries, 'pending_count')),
            'supplier_invoiced_count' => array_sum(array_column($customerSummaries, 'supplier_invoiced_count')),
            'billed_count' => array_sum(array_column($customerSummaries, 'billed_count')),
            'invoiced_count' => array_sum(array_column($customerSummaries, 'invoiced_count')),
        ];

        usort($customerSummaries, function (array $a, array $b): int {
            return strcmp($a['customer']?->name ?? '', $b['customer']?->name ?? '');
        });

        // Sayfalama (Cari Bazında Durum tablosu)
        $perPage = (int) $request->input('per_page', 15);
        $perPage = $perPage >= 5 && $perPage <= 100 ? $perPage : 15;
        $page = (int) $request->input('page', 1);
        $page = $page < 1 ? 1 : $page;
        $total = count($customerSummaries);
        $offset = ($page - 1) * $perPage;
        $items = array_slice($customerSummaries, $offset, $perPage);
        $customerSummariesPaginated = new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        return view('subscription-monitor.index', [
            'year' => $year,
            'month' => $month,
            'monthStart' => $monthStart,
            'monthEnd' => $monthEnd,
            'statusFilter' => $statusFilter,
            'purchaseMissingOnly' => $purchaseMissingOnly,
            'search' => $search,
            'contractNumber' => $contractNumber,
            'customerSummaries' => $customerSummariesPaginated,
            'totals' => $totals,
        ]);
    }

    /**
     * Seçilen cari için, belirtilen aya kadar eksik dönem siparişlerini oluşturur.
     * Abone Takip listesinde "Bu ay için siparişleri oluştur" ile tetiklenir.
     */
    public function enqueueMissingForCari(Request $request, PendingBillingService $pendingBillingService, SubscriptionRenewalService $renewalService): RedirectResponse
    {
        $validated = $request->validate([
            'customer_cari_id' => ['required', 'integer', 'exists:caris,id'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $year = (int) ($validated['year'] ?? Carbon::today()->year);
        $month = (int) ($validated['month'] ?? Carbon::today()->month);
        $customerCariId = (int) $validated['customer_cari_id'];

        $upToDate = Carbon::create($year, $month, 1)->endOfMonth();

        // Önce bu cariye ait uygun aboneliklerin bitiş tarihlerini bu ay sonuna kadar uzat
        $subscriptionIds = Subscription::query()
            ->where('durum', Subscription::DURUM_ACTIVE)
            ->where('customer_cari_id', $customerCariId)
            ->pluck('id')
            ->all();

        $renewalResult = $renewalService->processRenewalsUpToForSubscriptionIds($upToDate, $subscriptionIds);

        // Ardından yenilenen dönemler dahil eksik siparişleri oluştur
        $added = $pendingBillingService->enqueueMissingPeriodsUpToForCustomer($upToDate, $customerCariId);

        $monthLabel = $upToDate->locale('tr')->translatedFormat('F Y');

        $query = ['year' => $year, 'month' => $month];
        if ($request->filled('status')) {
            $query['status'] = $request->input('status');
        }
        if ($request->boolean('alis_eksik')) {
            $query['alis_eksik'] = 1;
        }

        $renewedCount = count($renewalResult['renewed_ids'] ?? []);
        $extensions = $renewalResult['total_extensions'] ?? 0;
        $renewalPart = $extensions > 0
            ? " Bazı aboneliklerin bitiş tarihleri bu ay sonuna kadar güncellendi ({$extensions} yenileme, {$renewedCount} abonelik)."
            : '';

        return redirect()
            ->route('subscription-monitor.index', $query)
            ->with('success', "{$monthLabel} için bu cariye ait eksik dönem siparişleri oluşturuldu. {$added} kayıt eklendi." . $renewalPart);
    }

    public function enqueueMissingForSubscription(Request $request, Subscription $subscription, PendingBillingService $pendingBillingService): RedirectResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $pending = $pendingBillingService->enqueueMissingPeriodForSubscriptionInMonth(
            $subscription->id, (int) $validated['year'], (int) $validated['month'],
        );
        $monthLabel = Carbon::create((int) $validated['year'], (int) $validated['month'], 1)
            ->locale('tr')->translatedFormat('F Y');

        return redirect()->route('subscription-monitor.index', array_merge(
            $request->only(['status', 'alis_eksik', 'search', 'sozlesme_no', 'per_page', 'page']), $validated,
        ))->with($pending ? 'success' : 'info', $pending
            ? "#{$subscription->id} aboneliği için {$monthLabel} siparişi oluşturuldu."
            : "#{$subscription->id} aboneliği için {$monthLabel} döneminde oluşturulacak eksik sipariş bulunamadı.");
    }

    /**
     * Abonelik seçilen ayın takip listesine girer mi?
     * Siparişi varsa veya mevcut bitişle dönem açılıyorsa girer.
     * Aktif ve otomatik yenilenen abonelik, bitişi ay sonunu geçene kadar uzatılınca
     * dönem açılacaksa da girer.
     */
    private function subscriptionIsExpectedInMonth(
        Subscription $subscription,
        int $year,
        int $month,
        bool $hasOrderInMonth,
        bool $periodWasDeleted,
        PendingBillingService $pendingBillingService,
        SubscriptionRenewalService $renewalService,
    ): bool {
        if (! $hasOrderInMonth && $periodWasDeleted) {
            return false;
        }

        if ($hasOrderInMonth || $pendingBillingService->expectsPeriodInMonth($subscription, $year, $month)) {
            return true;
        }

        if ($subscription->durum !== Subscription::DURUM_ACTIVE || ! $subscription->auto_renew || $subscription->bitis_tarihi === null) {
            return false;
        }

        $monthEnd = Carbon::create($year, $month, 1)->endOfMonth();
        $projectedEnd = $subscription->bitis_tarihi->copy();
        if ($projectedEnd->gt($monthEnd)) {
            return false;
        }

        $guard = 0;
        while ($projectedEnd->lte($monthEnd) && $guard < 240) {
            $next = $renewalService->addPeriod($projectedEnd->copy(), $subscription->taahhut_tipi);
            if ($next->lte($projectedEnd)) {
                break;
            }
            $projectedEnd = $next;
            $guard++;
        }

        return $pendingBillingService->expectsPeriodInMonth($subscription, $year, $month, $projectedEnd);
    }
}


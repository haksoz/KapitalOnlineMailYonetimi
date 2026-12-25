<?php

namespace App\Http\Controllers;

use App\Automation\DomainEvents;
use App\Models\Cari;
use App\Models\ExchangeRate;
use App\Models\PendingBilling;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Services\SalesInvoiceXmlParser;
use App\Services\PendingBillingService;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Illuminate\Support\Facades\DB;

class SalesInvoiceController extends Controller
{
    public function index(Request $request): View
    {
        $search = $request->get('search');
        $paymentStatus = $request->get('payment_status');

        $query = SalesInvoice::query()
            ->with(['customerCari', 'lines.pendingBilling.subscription.product', 'lines.pendingBilling.subscription.quantityChanges', 'lines.pendingBilling.subscription.quantityHistories']);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('our_invoice_number', 'like', '%' . $search . '%')
                  ->orWhere('order_number', 'like', '%' . $search . '%')
                  ->orWhereHas('customerCari', function ($q) use ($search) {
                      $q->where('name', 'like', '%' . $search . '%')
                        ->orWhere('short_name', 'like', '%' . $search . '%');
                  });
            });
        }

        if ($request->filled('customer_cari_id')) {
            $query->where('customer_cari_id', (int) $request->customer_cari_id);
        }

        if ($request->filled('period_year')) {
            $query->whereYear('our_invoice_date', (int) $request->period_year);
        }

        if ($request->filled('period_month')) {
            $query->whereMonth('our_invoice_date', (int) $request->period_month);
        }

        if ($paymentStatus === 'paid') {
            $query->where('is_paid', true);
        } elseif ($paymentStatus === 'unpaid') {
            $query->where('is_paid', false);
        }

        $salesInvoices = $query->latest()->paginate(15)->withQueryString();

        $caris = Cari::whereIn('cari_type', ['customer', 'both'])
            ->orderBy('name')
            ->get(['id', 'name', 'short_name']);

        return view('sales-invoices.index', compact('salesInvoices', 'caris'));
    }

    public function showSalesInvoiceXml(): View
    {
        return view('sales-invoices.sales-invoice-xml');
    }

    public function storeSalesInvoiceXml(Request $request, SalesInvoiceXmlParser $parser): RedirectResponse
    {
        $validated = $request->validate([
            'xml_file' => ['nullable', 'file', 'max:10240', 'required_without:xml_content'],
            'xml_content' => ['nullable', 'string', 'required_without:xml_file'],
        ]);

        $xmlContent = null;
        if (! empty($validated['xml_content'] ?? null)) {
            $xmlContent = (string) $validated['xml_content'];
        } elseif ($request->hasFile('xml_file')) {
            $xmlContent = file_get_contents($validated['xml_file']->getRealPath());
        }

        if ($xmlContent === null || trim($xmlContent) === '') {
            return redirect()
                ->route('sales-invoices.sales-invoice-xml')
                ->withInput()
                ->with('error', 'XML içeriği bulunamadı. Dosya seçin veya XML metnini yapıştırın.');
        }

        try {
            $parsed = $parser->parse($xmlContent);
        } catch (\InvalidArgumentException $e) {
            return redirect()
                ->route('sales-invoices.sales-invoice-xml')
                ->withInput()
                ->with('error', $e->getMessage());
        }

        if ($parsed['customer_vkn'] === null || $parsed['customer_vkn'] === '') {
            return redirect()
                ->route('sales-invoices.sales-invoice-xml')
                ->withInput()
                ->with('error', 'XML’de alıcı (müşteri) VKN/TCKN bulunamadı.');
        }

        $vknNormalized = preg_replace('/\s+/', '', $parsed['customer_vkn']);
        $cari = Cari::where('country_code', 'TR')
            ->whereNotNull('tax_number')
            ->get()
            ->first(fn (Cari $c) => preg_replace('/\s+/', '', (string) $c->tax_number) === $vknNormalized);

        if (! $cari) {
            return redirect()
                ->route('sales-invoices.sales-invoice-xml')
                ->withInput()
                ->with('error', 'Bu VKN/TCKN’e ait cari bulunamadı: ' . $parsed['customer_vkn']);
        }

        $periodYear = null;
        $periodMonth = null;
        if ($parsed['issue_date'] !== null && $parsed['issue_date'] !== '') {
            $dt = \DateTime::createFromFormat('Y-m-d', $parsed['issue_date']);
            if ($dt) {
                $periodYear = (int) $dt->format('Y');
                $periodMonth = (int) $dt->format('n');
            }
        }
        if ($periodYear === null || $periodMonth === null) {
            return redirect()
                ->route('sales-invoices.sales-invoice-xml')
                ->withInput()
                ->with('error', 'XML’de fatura tarihi (IssueDate) bulunamadı veya geçersiz.');
        }

        $sozlesmeNos = $parsed['sozlesme_nos'];
        if ($sozlesmeNos === []) {
            return redirect()
                ->route('sales-invoices.sales-invoice-xml')
                ->withInput()
                ->with('error', 'XML’de *sözleşme no* formatında açıklama bulunamadı (örn. *23452436*).');
        }

        $candidates = SalesInvoice::query()
            ->where(function ($q): void {
                $q->whereNull('our_invoice_number')->orWhere('our_invoice_number', '');
            })
            ->where('customer_cari_id', $cari->id)
            ->whereHas('lines.pendingBilling.subscription', function ($q) use ($sozlesmeNos): void {
                $q->whereIn('sozlesme_no', $sozlesmeNos);
            })
            ->with(['customerCari', 'lines.pendingBilling.subscription'])
            ->orderByDesc('id')
            ->get();

        $request->session()->put('sales_invoice_xml_parsed', [
            'parsed' => $parsed,
            'cari_id' => $cari->id,
            'cari_name' => $cari->short_name ?: $cari->name,
            'candidates' => $candidates->map(fn (SalesInvoice $inv) => [
                'id' => $inv->id,
                'order_number' => $inv->order_number,
                'cari_name' => $inv->customerCari?->short_name ?: $inv->customerCari?->name,
                'total_amount_tl' => $inv->total_amount_tl !== null ? (float) $inv->total_amount_tl : null,
                'line_count' => $inv->lines->count(),
                'sozlesme_nos' => $inv->lines->pluck('pendingBilling.subscription.sozlesme_no')->filter()->unique()->values()->all(),
            ])->all(),
        ]);

        return redirect()->route('sales-invoices.sales-invoice-xml-match-preview');
    }

    public function showSalesInvoiceXmlMatchPreview(Request $request): View|RedirectResponse
    {
        $data = $request->session()->get('sales_invoice_xml_parsed');
        if (! is_array($data) || ! isset($data['parsed'], $data['candidates'])) {
            return redirect()->route('sales-invoices.sales-invoice-xml')
                ->with('error', 'Önizleme verisi yok. XML’i tekrar yükleyin.');
        }

        $parsed = $data['parsed'];
        $candidates = $data['candidates'];
        $xmlTaxExclusive = (float) ($parsed['tax_exclusive_amount'] ?? 0);
        $xmlTaxAmount = (float) ($parsed['tax_amount'] ?? 0);
        $xmlTaxInclusive = (float) ($parsed['tax_inclusive_amount'] ?? 0);

        return view('sales-invoices.sales-invoice-xml-match-preview', [
            'parsed' => $parsed,
            'cariName' => $data['cari_name'] ?? '',
            'candidates' => $candidates,
            'xmlTaxExclusiveAmount' => $xmlTaxExclusive,
            'xmlTaxAmount' => $xmlTaxAmount,
            'xmlTaxInclusiveAmount' => $xmlTaxInclusive,
        ]);
    }

    public function cancelSalesInvoiceXmlMatch(Request $request): RedirectResponse
    {
        $request->session()->forget('sales_invoice_xml_parsed');

        return redirect()->route('sales-invoices.sales-invoice-xml')
            ->with('info', 'Eşleştirme iptal edildi.');
    }

    public function confirmSalesInvoiceXmlMatch(Request $request): RedirectResponse
    {
        $data = $request->session()->get('sales_invoice_xml_parsed');
        if (! is_array($data) || ! isset($data['parsed'], $data['candidates'])) {
            return redirect()->route('sales-invoices.sales-invoice-xml')
                ->with('error', 'Oturum süresi doldu. XML’i tekrar yükleyin.');
        }

        $validated = $request->validate([
            'sales_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'],
        ]);

        $salesInvoiceId = (int) $validated['sales_invoice_id'];
        $allowedIds = array_column($data['candidates'], 'id');
        if (! in_array($salesInvoiceId, $allowedIds, true)) {
            return redirect()->route('sales-invoices.sales-invoice-xml-match-preview')
                ->with('error', 'Seçilen fatura eşleşen listede yok.');
        }

        $parsed = $data['parsed'];
        $salesInvoice = SalesInvoice::findOrFail($salesInvoiceId);

        $invoiceTotalNet = (float) ($parsed['tax_exclusive_amount'] ?? 0);
        $invoiceTotalVat = (float) ($parsed['tax_amount'] ?? 0);
        $invoiceTotalGross = (float) ($parsed['tax_inclusive_amount'] ?? 0);
        $systemTotalNet = (float) ($salesInvoice->total_amount_tl ?? 0);

        $update = [
            'our_invoice_number' => $parsed['invoice_id'] ?? '',
            'our_invoice_date' => $parsed['issue_date'] ?? null,
            'invoice_total_net_tl' => $invoiceTotalNet,
            'invoice_total_vat_tl' => $invoiceTotalVat,
            'invoice_total_gross_tl' => $invoiceTotalGross,
            'invoice_total_diff_tl' => $invoiceTotalNet - $systemTotalNet,
            'invoice_total_diff_reason' => null,
        ];
        if ($salesInvoice->order_number === null || $salesInvoice->order_number === '') {
            $update['order_number'] = SalesInvoice::getNextFaturaTakipNo();
        }
        $issuedNow = blank($salesInvoice->our_invoice_number) && filled($update['our_invoice_number'] ?? null);
        $salesInvoice->update($update);
        $salesInvoice->refreshDueDate();
        if ($issuedNow) {
            app(DomainEvents::class)->invoiceIssued($salesInvoice->fresh(['customerCari', 'lines.pendingBilling.subscription']) ?? $salesInvoice);
        }

        $request->session()->forget('sales_invoice_xml_parsed');

        return redirect()
            ->route('sales-invoices.show', $salesInvoice)
            ->with('success', 'Fatura eşleştirildi. Fatura no ve tarih kaydedildi.');
    }

    public function create(Request $request, PendingBillingService $pendingBillingService): View|RedirectResponse
    {
        $customerCaris = Cari::whereIn('cari_type', ['customer', 'both'])
            ->orderBy('name')
            ->get(['id', 'name', 'short_name']);

        $customerCariId = $request->get('customer_cari_id');
        $pendingBillings = collect();
        $fromSelection = false;

        $ids = $request->get('pending_billing_ids', []);
        if (is_array($ids)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        } else {
            $ids = [];
        }

        if ($ids !== []) {
            $pendingBillings = PendingBilling::query()
                ->with(['subscription.product', 'subscription.customerCari', 'subscription.quantityChanges', 'subscription.quantityHistories'])
                ->whereIn('status', [PendingBilling::STATUS_PENDING, PendingBilling::STATUS_POSTPONED])
                ->whereIn('id', $ids)
                ->orderBy('period_start')
                ->get();

            if ($pendingBillings->isEmpty()) {
                return redirect()->route('pending-billings.index', ['status' => 'pending'])
                    ->with('error', 'Seçilen siparişler bulunamadı veya artık beklemede/ertelenmiş değil.');
            }

            $customerCariIds = $pendingBillings->pluck('subscription.customer_cari_id')->unique()->filter()->values()->all();
            if (count($customerCariIds) > 1) {
                return redirect()->route('pending-billings.index', ['status' => 'pending'])
                    ->with('error', 'Seçilen siparişler farklı müşterilere ait. Aynı müşterinin siparişlerini seçin.');
            }

            $customerCariId = (string) $customerCariIds[0];
            $fromSelection = true;
        } elseif ($customerCariId) {
            $pendingBillings = PendingBilling::query()
                ->with(['subscription.product', 'subscription.customerCari', 'subscription.quantityChanges', 'subscription.quantityHistories'])
                ->where('status', PendingBilling::STATUS_PENDING)
                ->whereHas('subscription', fn ($q) => $q->where('customer_cari_id', $customerCariId))
                ->orderBy('period_start')
                ->get();
        }

        $accumulatedFarkBySubscription = PendingBilling::feeBalancesBySubscription(
            $pendingBillings->pluck('subscription_id')->unique()->values()->all()
        );

        $usdEfektifSelling = $this->getUsdEfektifSelling();
        $saleAmounts = $pendingBillings->mapWithKeys(fn (PendingBilling $billing) => [
            $billing->id => $pendingBillingService->saleAmountForOrder($billing, $usdEfektifSelling),
        ]);

        return view('sales-invoices.create', [
            'customerCaris' => $customerCaris,
            'customerCariId' => $customerCariId,
            'pendingBillings' => $pendingBillings,
            'accumulatedFarkBySubscription' => $accumulatedFarkBySubscription,
            'fromSelection' => $fromSelection,
            'saleAmounts' => $saleAmounts,
        ]);
    }

    private function getUsdEfektifSelling(): ?float
    {
        $usdToday = ExchangeRate::where('currency_code', 'USD')
            ->where('effective_date', now()->toDateString())
            ->first();
        if ($usdToday?->forex_selling !== null && $usdToday->forex_selling !== '') {
            return (float) $usdToday->forex_selling;
        }
        $usdLast = ExchangeRate::where('currency_code', 'USD')
            ->whereNotNull('forex_selling')
            ->orderByDesc('effective_date')
            ->first();

        return $usdLast?->forex_selling !== null && $usdLast->forex_selling !== '' ? (float) $usdLast->forex_selling : null;
    }

    public function store(Request $request, PendingBillingService $pendingBillingService): RedirectResponse
    {
        $validated = $request->validate([
            'customer_cari_id' => ['required', 'exists:caris,id'],
            'pending_billing_ids' => ['required', 'array', 'min:1'],
            'pending_billing_ids.*' => ['required', 'integer', 'exists:pending_billings,id'],
            'line_amounts' => ['required', 'array'],
            'line_amounts.*' => ['required', 'numeric', 'min:0'],
            'add_fark' => ['nullable', 'array'],
            'add_fark.*' => ['integer', 'exists:pending_billings,id'],
        ]);

        $customerCariId = (int) $validated['customer_cari_id'];
        $ids = array_values(array_unique(array_map('intval', $validated['pending_billing_ids'])));
        $rawLineAmounts = $validated['line_amounts'] ?? [];
        $lineAmountsById = [];
        foreach ($ids as $id) {
            if (! array_key_exists((string) $id, $rawLineAmounts) && ! array_key_exists($id, $rawLineAmounts)) {
                return redirect()
                    ->back()
                    ->withInput()
                    ->withErrors(['line_amounts' => 'Seçilen her sipariş için tutar girilmelidir.']);
            }
            $lineAmountsById[$id] = (float) ($rawLineAmounts[$id] ?? $rawLineAmounts[(string) $id]);
        }
        $rawAddFark = $validated['add_fark'] ?? [];
        if (! is_array($rawAddFark)) {
            $rawAddFark = $rawAddFark !== null && $rawAddFark !== '' ? [$rawAddFark] : [];
        }
        $addFarkIds = array_values(array_intersect(
            array_unique(array_filter(array_map('intval', $rawAddFark))),
            $ids
        ));

        return DB::transaction(fn () => $this->invoiceOrders(
            $customerCariId, $ids, $lineAmountsById, $addFarkIds, $pendingBillingService
        ));
    }

    private function invoiceOrders(
        int $customerCariId,
        array $ids,
        array $lineAmountsById,
        array $addFarkIds,
        PendingBillingService $pendingBillingService
    ): RedirectResponse {
        Cari::query()->lockForUpdate()->findOrFail($customerCariId);

        $pendingBillings = PendingBilling::query()
            ->with(['subscription.quantityChanges', 'subscription.quantityHistories'])
            ->whereIn('id', $ids)
            ->where('status', PendingBilling::STATUS_PENDING)
            ->whereHas('subscription', fn ($q) => $q->where('customer_cari_id', $customerCariId))
            ->orderBy('period_start')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($pendingBillings->count() !== count($ids)) {
            return redirect()
                ->route('sales-invoices.create', ['customer_cari_id' => $customerCariId])
                ->with('error', 'Seçilen kayıtlar bulunamadı veya müşteri uyuşmuyor.');
        }

        // Güvenlik için: tek müşteri kuralını backend'de de zorunlu kıl (farklı dönemler birleştirilebilir)
        $customerIds = $pendingBillings
            ->pluck('subscription.customer_cari_id')
            ->filter()
            ->unique()
            ->values();

        if ($customerIds->count() !== 1 || (int) $customerIds[0] !== $customerCariId) {
            return redirect()
                ->route('sales-invoices.create', ['customer_cari_id' => $customerCariId])
                ->with('error', 'Farklı carilere ait siparişler aynı faturaya geçirilemez.');
        }

        $remainingFees = array_map(
            fn ($total) => (int) round($total * 100),
            PendingBilling::feeBalancesBySubscription($pendingBillings->pluck('subscription_id')->unique()->values()->all())
        );
        $usdRate = $this->getUsdEfektifSelling();
        $appliedFees = [];

        // Allocate manual adjustments first so the checkbox can only apply the remainder.
        foreach ($pendingBillings as $pb) {
            $subscriptionId = $pb->subscription_id;
            $balance = $remainingFees[$subscriptionId] ?? 0;
            $suggested = $pendingBillingService->saleAmountForOrder($pb, $usdRate);
            if ($balance === 0 || $suggested === null) {
                continue;
            }

            $direction = $balance <=> 0;
            $entered = (int) round($lineAmountsById[$pb->id] * 100);
            $difference = $entered - (int) round($suggested * 100);
            $applied = $direction * min(abs($balance), max(0, $direction * $difference));
            $appliedFees[$pb->id] = $applied;
            $remainingFees[$subscriptionId] -= $applied;
        }

        // Faturalama anında beklenen alış/satış tutarlarını snapshot olarak kaydet.
        // Böylece kur güncellense bile, faturalanan kayıtların beklenen değerleri değişmez.
        foreach ($pendingBillings as $pb) {
            if ($pb->expectedAmountsNeedQuantityCorrection() || $pb->expected_alis_tl === null || $pb->expected_satis_tl === null) {
                $rate = $pendingBillingService->rateForQuantityCorrection($pb, $usdRate);
                $pendingBillingService->refreshAmountsForRecord($pb, $rate);
            }
        }

        $resolvedLineAmounts = [];
        $total = 0;
        foreach ($pendingBillings as $pb) {
            $base = (int) round($lineAmountsById[$pb->id] * 100);
            $automaticFee = 0;
            if (in_array((int) $pb->id, $addFarkIds, true)) {
                $automaticFee = $remainingFees[$pb->subscription_id] ?? 0;
                $automaticFee = max(-$base, $automaticFee);
                $appliedFees[$pb->id] = ($appliedFees[$pb->id] ?? 0) + $automaticFee;
                $remainingFees[$pb->subscription_id] = 0;
            }
            $resolvedLineAmounts[$pb->id] = ($base + $automaticFee) / 100;
            $total += $base + $automaticFee;
        }

        $salesInvoice = SalesInvoice::create([
            'customer_cari_id' => $customerCariId,
            'total_amount_tl' => $total / 100,
            'order_number' => SalesInvoice::getNextFaturaTakipNo(),
        ]);

        foreach ($pendingBillings as $pb) {
            $lineAmount = $resolvedLineAmounts[$pb->id];
            SalesInvoiceLine::create([
                'sales_invoice_id' => $salesInvoice->id,
                'pending_billing_id' => $pb->id,
                'line_amount_tl' => $lineAmount,
            ]);
            // Faturalandığında fatura tutarı kesinleşen satış olarak kayda yazılır
            $pb->update([
                'status' => PendingBilling::STATUS_INVOICED,
                'period_quantity' => $pb->quantityForPeriod(),
                'expected_alis_at_sale_tl' => $pb->actual_alis_tl ?? $pb->expected_alis_tl,
                'actual_satis_tl' => $lineAmount,
                'applied_fee_difference_tl' => ($appliedFees[$pb->id] ?? 0) / 100,
            ]);
        }

        return redirect()
            ->route('sales-invoices.show', $salesInvoice)
            ->with('success', 'Faturalandırma oluşturuldu. ' . $pendingBillings->count() . ' kayıt faturalandı.');
    }

    public function revert(SalesInvoice $sales_invoice): RedirectResponse
    {
        $revertedCount = 0;
        $reverted = DB::transaction(function () use ($sales_invoice, &$revertedCount): bool {
            Cari::query()->lockForUpdate()->findOrFail($sales_invoice->customer_cari_id);

            $lines = $sales_invoice->lines()
                ->select(['id', 'pending_billing_id'])
                ->lockForUpdate()
                ->get();

            $pendingBillingIds = $lines->pluck('pending_billing_id')->filter()->values()->all();
            if ($pendingBillingIds === []) {
                return false;
            }

            $pendingBillings = PendingBilling::query()
                ->whereIn('id', $pendingBillingIds)
                ->lockForUpdate()
                ->get();

            if ($pendingBillings->count() !== count($pendingBillingIds)
                || $pendingBillings->contains(fn (PendingBilling $pendingBilling): bool => $pendingBilling->status !== PendingBilling::STATUS_INVOICED)) {
                return false;
            }

            PendingBilling::query()
                ->whereIn('id', $pendingBillingIds)
                ->update([
                    'status' => PendingBilling::STATUS_PENDING,
                    'expected_alis_at_sale_tl' => null,
                    'actual_satis_tl' => null,
                    'fee_difference_tl' => null,
                    'applied_fee_difference_tl' => null,
                ]);

            $sales_invoice->lines()->delete();
            $sales_invoice->delete();
            $revertedCount = count($pendingBillingIds);

            return true;
        });

        if (! $reverted) {
            return redirect()
                ->route('sales-invoices.show', $sales_invoice)
                ->with('error', 'Faturalandırma geri alınamadı. Faturaya bağlı siparişlerin durumunu kontrol edin.');
        }

        return redirect()
            ->route('pending-billings.index', ['status' => PendingBilling::STATUS_PENDING])
            ->with('success', $revertedCount . ' sipariş tekrar bekleyen siparişlere alındı.');
    }

    public function show(SalesInvoice $sales_invoice): View
    {
        $sales_invoice->load([
            'customerCari',
            'lines.pendingBilling.subscription.product',
            'lines.pendingBilling.subscription.customerCari',
            'lines.pendingBilling.subscription.quantityChanges',
            'lines.pendingBilling.subscription.quantityHistories',
        ]);

        return view('sales-invoices.show', ['salesInvoice' => $sales_invoice]);
    }

    public function editInvoiceDetails(SalesInvoice $sales_invoice): View
    {
        $sales_invoice->load(['customerCari', 'lines.pendingBilling.subscription']);

        return view('sales-invoices.invoice-details', [
            'salesInvoice' => $sales_invoice,
            'suggestedDueDate' => $sales_invoice->computeDueDate(),
        ]);
    }

    public function updateInvoiceDetails(Request $request, SalesInvoice $sales_invoice): RedirectResponse
    {
        $validated = $request->validate([
            'our_invoice_number' => ['required', 'string', 'max:64'],
            'our_invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'order_number' => ['nullable', 'string', 'max:64'],
            'invoice_total_net_tl' => ['nullable', 'required_with:invoice_total_gross_tl', 'numeric', 'min:0'],
            'invoice_total_gross_tl' => ['nullable', 'required_with:invoice_total_net_tl', 'numeric', 'min:0', 'gte:invoice_total_net_tl'],
            'invoice_total_diff_reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], [
            'invoice_total_net_tl.required_with' => 'KDV hariç toplam da girilmelidir.',
            'invoice_total_gross_tl.required_with' => 'KDV dahil toplam da girilmelidir.',
            'invoice_total_gross_tl.gte' => 'KDV dahil toplam, KDV hariç toplamdan küçük olamaz.',
        ], [
            'invoice_total_net_tl' => 'KDV hariç toplam',
            'invoice_total_gross_tl' => 'KDV dahil toplam',
        ]);

        $orderNumber = $sales_invoice->order_number;
        if (array_key_exists('order_number', $validated)) {
            $orderNumber = trim((string) ($validated['order_number'] ?? ''));
            if ($orderNumber === '') {
                $orderNumber = null;
            }
        }
        if ($orderNumber === null || $orderNumber === '') {
            $orderNumber = SalesInvoice::getNextFaturaTakipNo();
        }

        $invoiceTotalNet = $validated['invoice_total_net_tl'] ?? null;
        $invoiceTotalGross = $validated['invoice_total_gross_tl'] ?? null;
        $invoiceTotalDiff = null;
        $invoiceTotalVat = null;
        if ($invoiceTotalNet !== null && $invoiceTotalGross !== null) {
            $invoiceTotalNet = round((float) $invoiceTotalNet, 2);
            $invoiceTotalGross = round((float) $invoiceTotalGross, 2);
            $invoiceTotalVat = round($invoiceTotalGross - $invoiceTotalNet, 2);
            $baseTotal = $sales_invoice->total_amount_tl !== null ? (float) $sales_invoice->total_amount_tl : 0.0;
            $invoiceTotalDiff = $invoiceTotalNet - $baseTotal;
        }

        $diffReason = $validated['invoice_total_diff_reason'] ?? null;
        if ($invoiceTotalDiff === null || (float) $invoiceTotalDiff === 0.0) {
            // Fark yoksa açıklamayı sıfırla
            $diffReason = null;
        }

        $issuedNow = blank($sales_invoice->our_invoice_number) && filled($validated['our_invoice_number']);

        $sales_invoice->update([
            'our_invoice_number' => $validated['our_invoice_number'],
            'our_invoice_date' => $validated['our_invoice_date'],
            'order_number' => $orderNumber,
            'invoice_total_net_tl' => $invoiceTotalNet,
            'invoice_total_vat_tl' => $invoiceTotalVat,
            'invoice_total_gross_tl' => $invoiceTotalGross,
            'invoice_total_diff_tl' => $invoiceTotalDiff,
            'invoice_total_diff_reason' => $diffReason,
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $sales_invoice->notes,
        ]);

        if (! empty($validated['due_date'] ?? null)) {
            $sales_invoice->update(['due_date' => $validated['due_date']]);
        } else {
            $sales_invoice->refreshDueDate();
        }

        if ($issuedNow) {
            app(DomainEvents::class)->invoiceIssued($sales_invoice->fresh(['customerCari', 'lines.pendingBilling.subscription']) ?? $sales_invoice);
        }

        return redirect()
            ->route('sales-invoices.index')
            ->with('success', 'Fatura bilgisi kaydedildi.');
    }

    public function markPaid(SalesInvoice $sales_invoice): RedirectResponse
    {
        if ($sales_invoice->is_paid) {
            return back()->with('info', 'Fatura zaten ödendi olarak işaretli.');
        }

        $sales_invoice->markAsPaid();
        app(DomainEvents::class)->invoicePaid($sales_invoice->fresh(['customerCari', 'lines.pendingBilling.subscription']) ?? $sales_invoice);

        return back()->with('success', 'Fatura ödendi olarak işaretlendi.');
    }

    public function markUnpaid(SalesInvoice $sales_invoice): RedirectResponse
    {
        if (! $sales_invoice->is_paid) {
            return back()->with('info', 'Fatura zaten ödenmedi olarak işaretli.');
        }

        $sales_invoice->markAsUnpaid();

        return back()->with('success', 'Fatura ödenmedi olarak işaretlendi.');
    }
}

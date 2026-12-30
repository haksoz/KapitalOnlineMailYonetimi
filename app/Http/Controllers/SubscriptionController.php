<?php

namespace App\Http\Controllers;

use App\Automation\DomainEvents;
use App\Models\Cari;
use App\Models\PendingBilling;
use App\Models\Product;
use App\Models\SalesInvoiceLine;
use App\Models\ServiceProvider;
use App\Models\Subscription;
use App\Models\SubscriptionFeeMovement;
use App\Models\SubscriptionQuantityChange;
use App\Models\SubscriptionQuantityHistory;
use App\Services\PendingBillingService;
use App\Services\QuoteSubscriptionService;
use App\Services\SubscriptionProjectionService;
use App\Services\SubscriptionRenewalService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SubscriptionController extends Controller
{
    public function __construct(
        protected SubscriptionProjectionService $projectionService,
        protected SubscriptionRenewalService $renewalService,
        protected PendingBillingService $pendingBillingService
    ) {}

    public function index(Request $request): View
    {
        $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $search = trim((string) $request->input('search', ''));

        $query = Subscription::query()
            ->with([
                'customerCari:id,name,short_name,uuid',
                'providerCari:id,name,short_name,uuid',
                'product:id,name,stock_code',
                'serviceProvider:id,name,code',
            ]);

        if ($request->filled('customer_cari_id')) {
            $query->where('customer_cari_id', $request->customer_cari_id);
        }
        if ($request->filled('durum')) {
            $query->where('durum', $request->durum);
        }
        if ($request->filled('taahhut_tipi')) {
            $query->where('taahhut_tipi', $request->taahhut_tipi);
        }

        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query->where('sozlesme_no', 'like', '%'.$search.'%')
                    ->orWhereHas('customerCari', function (Builder $query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%')
                            ->orWhere('short_name', 'like', '%'.$search.'%');
                    })
                    ->orWhereHas('product', fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%'));
            });
        }

        $this->applyIndexSort($query, $request);

        $subscriptions = $query->paginate(15)->withQueryString();

        $caris = Cari::orderBy('name')->get(['id', 'name', 'short_name']);

        return view('subscriptions.index', compact('subscriptions', 'caris'));
    }

    private function applyIndexSort(Builder $query, Request $request): void
    {
        $sort = (string) $request->query('sort', '');
        $direction = $request->query('direction') === 'desc' ? 'desc' : 'asc';
        $columns = [
            'sozlesme' => 'subscriptions.sozlesme_no',
            'adet' => 'subscriptions.quantity',
            'alis' => 'subscriptions.usd_birim_alis',
            'satis' => 'subscriptions.usd_birim_satis',
            'baslangic' => 'subscriptions.baslangic_tarihi',
            'bitis' => 'subscriptions.bitis_tarihi',
            'durum' => 'subscriptions.durum',
            'otomatik' => 'subscriptions.auto_renew',
        ];

        if (! isset($columns[$sort]) && ! in_array($sort, ['musteri', 'urun', 'kar'], true)) {
            $query->orderByDesc('subscriptions.baslangic_tarihi')->orderByDesc('subscriptions.id');

            return;
        }

        if ($sort === 'musteri') {
            $query->orderByRaw("(SELECT COALESCE(NULLIF(short_name, ''), name) FROM caris WHERE caris.id = subscriptions.customer_cari_id) {$direction}");
        } elseif ($sort === 'urun') {
            $query->orderByRaw("(SELECT name FROM products WHERE products.id = subscriptions.product_id) {$direction}");
        } elseif ($sort === 'kar') {
            $query->orderByRaw("CASE WHEN subscriptions.usd_birim_alis > 0 THEN (subscriptions.usd_birim_satis - subscriptions.usd_birim_alis) / subscriptions.usd_birim_alis END {$direction}");
        } else {
            $query->orderBy($columns[$sort], $direction);
        }

        $query->orderBy('subscriptions.id');
    }

    public function create(Request $request): View
    {
        $request->validate(['quote_item_id' => ['nullable', 'integer', 'exists:quote_items,id']]);
        $quoteItem = $request->filled('quote_item_id') ? app(QuoteSubscriptionService::class)->item((int) $request->input('quote_item_id')) : null;
        $quoteDefaults = $quoteItem ? app(QuoteSubscriptionService::class)->defaults($quoteItem) : [];
        $customerCaris = Cari::whereIn('cari_type', ['customer', 'both'])
            ->orderBy('name')
            ->get(['id', 'name', 'short_name']);
        $providerCaris = Cari::whereIn('cari_type', ['supplier', 'both'])
            ->orderBy('name')
            ->get(['id', 'name', 'short_name']);
        $serviceProviders = ServiceProvider::orderBy('name')->get(['id', 'name', 'code']);
        $products = Product::orderByDesc('id')->get([
            'id', 'name', 'stock_code', 'currency',
            'alis_usd_monthly_commitment', 'satis_usd_monthly_commitment',
            'alis_usd_monthly_no_commitment', 'satis_usd_monthly_no_commitment',
            'alis_usd_yearly_commitment', 'satis_usd_yearly_commitment',
        ]);

        return view('subscriptions.create', compact('customerCaris', 'providerCaris', 'serviceProviders', 'products', 'quoteItem', 'quoteDefaults'));
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['quote_item_id' => ['nullable', 'integer', 'exists:quote_items,id']]);
        $validated = $request->validate([
            'customer_cari_id' => ['required', 'exists:caris,id'],
            'provider_cari_id' => ['nullable', 'exists:caris,id'],
            'service_provider_id' => ['nullable', 'exists:service_providers,id'],
            'product_id' => ['nullable', 'exists:products,id'],
            'quantity' => ['required', 'integer', 'min:1'],
            'sozlesme_no' => ['required', 'string', 'max:64'],
            'baslangic_tarihi' => ['required', 'date'],
            'bitis_tarihi' => ['nullable', 'date'],
            'taahhut_tipi' => ['required', 'string', 'in:monthly_commitment,monthly_no_commitment,annual_commitment'],
            'faturalama_periyodu' => ['required', 'string', 'in:monthly,yearly'],
            'durum' => ['required', 'string', 'in:active,cancelled,pending'],
            'auto_renew' => ['nullable', 'boolean'],
            'usd_birim_alis' => ['nullable', 'numeric', 'min:0'],
            'usd_birim_satis' => ['nullable', 'numeric', 'min:0'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'currency' => ['nullable', 'string', 'in:USD,TRY'],
        ]);
        $validated['auto_renew'] = $request->boolean('auto_renew');
        if (! isset($validated['vat_rate']) || $validated['vat_rate'] === '') {
            $validated['vat_rate'] = 20;
        }

        // Para birimi üründen kilitlenir; ürün yoksa formdan veya USD
        if (! empty($validated['product_id'])) {
            $product = Product::find($validated['product_id']);
            $validated['currency'] = $product?->currency ?? Subscription::CURRENCY_USD;
        } else {
            $validated['currency'] = $validated['currency'] ?? Subscription::CURRENCY_USD;
        }

        // Başlangıç > bitiş ise izin verme
        if (! empty($validated['bitis_tarihi'])) {
            $baslangic = Carbon::parse($validated['baslangic_tarihi']);
            $bitis = Carbon::parse($validated['bitis_tarihi']);
            if ($bitis->lt($baslangic)) {
                return back()
                    ->withInput()
                    ->withErrors(['bitis_tarihi' => 'Bitiş tarihi başlangıç tarihinden önce olamaz.']);
            }
        }

        if (empty($validated['bitis_tarihi'])) {
            $validated['bitis_tarihi'] = $this->renewalService->computeInitialEndDate(
                Carbon::parse($validated['baslangic_tarihi']),
                $validated['taahhut_tipi']
            )->format('Y-m-d');
        }

        if ($request->filled('quote_item_id')) {
            $subscription = app(QuoteSubscriptionService::class)->save((int) $request->input('quote_item_id'), $validated, null, function ($data) {
                $subscription = Subscription::create($data);
                $this->pendingBillingService->addFirstPeriodForSubscription($subscription);
                DB::afterCommit(fn () => app(DomainEvents::class)->subscriptionCreated($subscription->fresh(['customerCari'])));

                return $subscription;
            });

            return redirect()->route('subscriptions.show', $subscription)->with('success', 'Yeni abonelik oluşturuldu; teklif işlemi kaydedildi.');
        }
        $subscription = Subscription::create($validated);
        $this->pendingBillingService->addFirstPeriodForSubscription($subscription);
        app(DomainEvents::class)->subscriptionCreated($subscription->fresh(['customerCari']) ?? $subscription);

        return redirect()->route('subscriptions.index')->with('success', 'Abonelik eklendi.');
    }

    public function show(Subscription $subscription): View
    {
        $subscription->load([
            'customerCari', 'providerCari', 'product', 'serviceProvider',
            'quantityChanges',
            'priceHistories' => fn ($q) => $q->with('changedBy:id,name')->limit(10),
            'quantityHistories' => fn ($q) => $q->with('changedBy:id,name')->limit(10),
        ]);

        $orders = PendingBilling::query()->where('subscription_id', $subscription->id);
        $fees = SubscriptionFeeMovement::query()->where('cari_id', $subscription->customer_cari_id)
            ->whereNull('reverted_at')
            ->where(fn ($query) => $query->where('source_subscription_id', $subscription->id)
                ->orWhere('target_subscription_id', $subscription->id));

        $feeInvoices = (clone $fees)->where('kind', SubscriptionFeeMovement::INVOICE);
        $entries = (clone $orders)->select('id')->selectRaw("'order' as entry_type, period_start as entry_date")->toBase()
            ->unionAll((clone $feeInvoices)->select('id')->selectRaw("'fee' as entry_type, created_at as entry_date")->toBase());
        $orderSummaries = DB::query()->fromSub($entries, 'subscription_entries')
            ->orderByDesc('entry_date')->orderBy('entry_type')->orderByDesc('id')
            ->paginate(15)->withQueryString();

        $ordersOnPage = $orders->whereKey($orderSummaries->getCollection()->where('entry_type', 'order')->pluck('id')->all())
            ->with('salesInvoiceLine.salesInvoice:id,order_number,our_invoice_number')->get()->keyBy('id');
        $feesOnPage = $feeInvoices->whereKey($orderSummaries->getCollection()->where('entry_type', 'fee')->pluck('id')->all())
            ->with('invoice:id,order_number,our_invoice_number,our_invoice_date')->get()->keyBy('id');
        $orderSummaries->setCollection($orderSummaries->getCollection()->map(
            fn ($entry) => $entry->entry_type === 'order' ? $ordersOnPage->get($entry->id) : $feesOnPage->get($entry->id)
        )->filter()->values());

        $openSalesDifference = PendingBilling::feeBalancesBySubscription([$subscription->id])[$subscription->id] ?? 0;
        $feeHistory = $fees->where('kind', '!=', SubscriptionFeeMovement::INVOICE)
            ->forHistory()
            ->latest('id')->paginate(15, pageName: 'fee_page')->withQueryString();

        return view('subscriptions.show', compact('subscription', 'orderSummaries', 'openSalesDifference', 'feeHistory'));
    }

    public function orderSummaryTotals(Subscription $subscription): \Illuminate\Http\JsonResponse
    {
        $rows = PendingBilling::where('subscription_id', $subscription->id)->get();

        $expectedSatis = 0.0;
        $actualAlis = 0.0;
        $actualSatis = 0.0;
        $fark = 0.0;

        foreach ($rows as $pb) {
            if ($pb->expected_satis_tl !== null && $pb->expected_satis_tl !== '') {
                $expectedSatis += (float) $pb->expected_satis_tl;
            }
            if ($pb->actual_alis_tl !== null && $pb->actual_alis_tl !== '') {
                $actualAlis += (float) $pb->actual_alis_tl;
            }
            if ($pb->actual_satis_tl !== null && $pb->actual_satis_tl !== '') {
                $actualSatis += (float) $pb->actual_satis_tl;
            }
            $farkVal = $pb->fee_difference_tl;
            if ($farkVal === null && $pb->expected_satis_tl !== null && $pb->expected_satis_tl !== '' && $pb->actual_satis_tl !== null && $pb->actual_satis_tl !== '') {
                $farkVal = (float) $pb->expected_satis_tl - (float) $pb->actual_satis_tl;
            }
            if ($farkVal !== null) {
                $fark += (float) $farkVal;
            }
        }

        $issuedPriceDifference = (float) SalesInvoiceLine::query()->issuedPriceDifferences()
            ->where('fee_subscription_id', $subscription->id)->sum('line_amount_tl');

        return response()->json([
            'expected_satis_tl' => round($expectedSatis, 2),
            'actual_alis_tl' => round($actualAlis, 2),
            'actual_satis_tl' => round($actualSatis + $issuedPriceDifference, 2),
            'fark_tl' => round($fark - $issuedPriceDifference, 2),
            'issued_price_difference_tl' => round($issuedPriceDifference, 2),
        ]);
    }

    public function showUpdateQuantity(Subscription $subscription): View
    {
        return view('subscriptions.update-quantity', compact('subscription'));
    }

    public function updateQuantity(Request $request, Subscription $subscription): RedirectResponse
    {
        $validated = $request->validate([
            'new_quantity' => ['required', 'integer', 'min:1'],
            'effective_date' => ['required', 'date'],
        ]);

        $previousQuantity = (int) $subscription->quantity;
        $newQuantity = (int) $validated['new_quantity'];

        if ($newQuantity === $previousQuantity) {
            return redirect()
                ->route('subscriptions.show', $subscription)
                ->with('info', 'Adet değişmedi.');
        }

        SubscriptionQuantityChange::create([
            'subscription_id' => $subscription->id,
            'previous_quantity' => $previousQuantity,
            'new_quantity' => $newQuantity,
            'effective_date' => $validated['effective_date'],
        ]);

        $history = SubscriptionQuantityHistory::create([
            'subscription_id' => $subscription->id,
            'previous_quantity' => $previousQuantity,
            'new_quantity' => $newQuantity,
            'effective_date' => $validated['effective_date'],
            'changed_by' => auth()->id(),
            'reason' => null,
        ]);

        $subscription->update(['quantity' => $newQuantity]);
        app(DomainEvents::class)->subscriptionQuantityChanged($subscription->fresh(['customerCari']) ?? $subscription, $history);

        return redirect()
            ->route('subscriptions.show', $subscription)
            ->with('success', 'Ürün adeti güncellendi.');
    }

    public function edit(Request $request, Subscription $subscription): View
    {
        $request->validate(['quote_item_id' => ['nullable', 'integer', 'exists:quote_items,id']]);
        $quoteItem = $request->filled('quote_item_id') ? app(QuoteSubscriptionService::class)->item((int) $request->input('quote_item_id')) : null;
        if ($quoteItem) {
            abort_unless((int) app(QuoteSubscriptionService::class)->source($quoteItem)?->id === (int) $subscription->id, 422, 'Teklif bu aboneliğe ait değil.');
            $subscription->fill(array_merge(app(QuoteSubscriptionService::class)->defaults($quoteItem), ['auto_renew' => true]));
        }
        $customerCaris = Cari::whereIn('cari_type', ['customer', 'both'])
            ->orderBy('name')
            ->get(['id', 'name', 'short_name']);
        $providerCaris = Cari::whereIn('cari_type', ['supplier', 'both'])
            ->orderBy('name')
            ->get(['id', 'name', 'short_name']);
        $serviceProviders = ServiceProvider::orderBy('name')->get(['id', 'name', 'code']);
        $products = Product::orderByDesc('id')->get([
            'id', 'name', 'stock_code', 'currency',
            'alis_usd_monthly_commitment', 'satis_usd_monthly_commitment',
            'alis_usd_monthly_no_commitment', 'satis_usd_monthly_no_commitment',
            'alis_usd_yearly_commitment', 'satis_usd_yearly_commitment',
        ]);

        return view('subscriptions.edit', compact('subscription', 'customerCaris', 'providerCaris', 'serviceProviders', 'products', 'quoteItem'));
    }

    public function update(Request $request, Subscription $subscription): RedirectResponse
    {
        $request->validate(['quote_item_id' => ['nullable', 'integer', 'exists:quote_items,id']]);
        $validated = $request->validate([
            'customer_cari_id' => ['required', 'exists:caris,id'],
            'provider_cari_id' => ['nullable', 'exists:caris,id'],
            'service_provider_id' => ['nullable', 'exists:service_providers,id'],
            'product_id' => ['nullable', 'exists:products,id'],
            'sozlesme_no' => ['required', 'string', 'max:64'],
            'baslangic_tarihi' => ['required', 'date'],
            'bitis_tarihi' => ['nullable', 'date'],
            'taahhut_tipi' => ['required', 'string', 'in:monthly_commitment,monthly_no_commitment,annual_commitment'],
            'faturalama_periyodu' => ['required', 'string', 'in:monthly,yearly'],
            'durum' => ['required', 'string', 'in:active,cancelled,pending'],
            'auto_renew' => ['nullable', 'boolean'],
            'usd_birim_alis' => ['nullable', 'numeric', 'min:0'],
            'usd_birim_satis' => ['nullable', 'numeric', 'min:0'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);
        $validated['auto_renew'] = $request->boolean('auto_renew');
        if (! isset($validated['vat_rate']) || $validated['vat_rate'] === '') {
            $validated['vat_rate'] = 20;
        }

        // Para birimi abonelikte kilitli kalır; ürün değişirse yeni ürünün currency'sini al
        if (! empty($validated['product_id'])) {
            $productIdChanged = (int) $validated['product_id'] !== (int) $subscription->product_id;
            if ($productIdChanged || empty($subscription->currency)) {
                $product = Product::find($validated['product_id']);
                $validated['currency'] = $product?->currency ?? $subscription->currency ?? Subscription::CURRENCY_USD;
            }
        }

        // Başlangıç > bitiş ise izin verme
        if (! empty($validated['bitis_tarihi'])) {
            $baslangic = Carbon::parse($validated['baslangic_tarihi']);
            $bitis = Carbon::parse($validated['bitis_tarihi']);
            if ($bitis->lt($baslangic)) {
                return back()
                    ->withInput()
                    ->withErrors(['bitis_tarihi' => 'Bitiş tarihi başlangıç tarihinden önce olamaz.']);
            }
        }

        if (empty($validated['bitis_tarihi'])) {
            $validated['bitis_tarihi'] = $this->renewalService->computeInitialEndDate(
                Carbon::parse($validated['baslangic_tarihi']),
                $validated['taahhut_tipi']
            )->format('Y-m-d');
        }

        if ($request->filled('quote_item_id')) {
            $quantity = $request->validate(['quantity' => ['required', 'integer', 'min:1']]);
            $validated['quantity'] = $quantity['quantity'];
            app(QuoteSubscriptionService::class)->save((int) $request->input('quote_item_id'), $validated, $subscription, function ($data, $existing) {
                $quantityHistory = null;
                if ((int) $existing->quantity !== (int) $data['quantity']) {
                    $quantityHistory = SubscriptionQuantityHistory::create([
                        'subscription_id' => $existing->id, 'previous_quantity' => $existing->quantity,
                        'new_quantity' => $data['quantity'], 'effective_date' => now('Europe/Istanbul')->toDateString(),
                        'changed_by' => auth()->id(), 'reason' => 'Onaylı tekliften abonelik yenilemesi',
                    ]);
                }
                $existing->update($data);
                if ($quantityHistory) {
                    DB::afterCommit(fn () => app(DomainEvents::class)->subscriptionQuantityChanged($existing->fresh(['customerCari']), $quantityHistory));
                }

                return $existing;
            });

            return redirect()->route('subscriptions.show', $subscription)->with('success', 'Mevcut abonelik yenilemesi kaydedildi. Bitiş tarihi otomatik yenileme sürecinde ilerleyecek.');
        }

        if ($validated['auto_renew'] === true) {
            $end = Carbon::parse($validated['bitis_tarihi'])->startOfDay();
            if ($end->lte(now()->startOfDay())) {
                return back()
                    ->withInput()
                    ->withErrors(['auto_renew' => 'Bitiş tarihi geçmiş/bugün olan abonelikte otomatik yenileme açılamaz. Otomatik yenileme için bitiş tarihini bugünden ileri bir güne güncelleyin.']);
            }
        }

        $wasAutoRenew = (bool) $subscription->auto_renew;
        $subscription->update($validated);
        $fresh = $subscription->fresh(['customerCari']) ?? $subscription;
        if ($wasAutoRenew && ! (bool) $fresh->auto_renew) {
            app(DomainEvents::class)->subscriptionAutoRenewDisabled($fresh);
        }

        return redirect()->route('subscriptions.index')->with('success', 'Abonelik güncellendi.');
    }

    public function cancel(Subscription $subscription): RedirectResponse
    {
        if ($subscription->durum === Subscription::DURUM_CANCELLED) {
            return redirect()
                ->route('subscriptions.show', $subscription)
                ->with('info', 'Bu abonelik zaten iptal edilmiş.');
        }

        if ($subscription->durum === Subscription::DURUM_PENDING) {
            return redirect()
                ->route('subscriptions.show', $subscription)
                ->with('info', 'Bu abonelik için zaten bir iptal talimatı var.');
        }

        $bitis = $subscription->bitis_tarihi;

        $plannedCancelDate = $bitis?->copy() ?? now()->toDateString();

        $wasAutoRenew = (bool) $subscription->auto_renew;
        $subscription->update([
            'durum' => Subscription::DURUM_PENDING,
            'auto_renew' => false,
            'planned_cancel_date' => $plannedCancelDate,
        ]);
        if ($wasAutoRenew) {
            app(DomainEvents::class)->subscriptionAutoRenewDisabled($subscription->fresh(['customerCari']) ?? $subscription);
        }

        return redirect()
            ->route('subscriptions.show', $subscription)
            ->with('success', 'Abonelik, bitiş tarihinde iptal edilmek üzere işaretlendi.');
    }

    public function destroy(Subscription $subscription): RedirectResponse
    {
        if (! in_array($subscription->durum, [Subscription::DURUM_CANCELLED, Subscription::DURUM_PENDING], true)) {
            return redirect()
                ->route('subscriptions.show', $subscription)
                ->with('error', 'Yalnızca iptal edilmiş veya iptali planlanmış abonelikler tamamen silinebilir.');
        }

        $hasSettled = PendingBilling::query()
            ->withDeleted()
            ->where('subscription_id', $subscription->id)
            ->where(function ($q) {
                $q->whereIn('status', [PendingBilling::STATUS_INVOICED, PendingBilling::STATUS_EXPENSED])
                    ->orWhereHas('salesInvoiceLine')
                    ->orWhereHas('expenseSettlementLine');
            })
            ->exists();

        if ($hasSettled) {
            return redirect()
                ->route('subscriptions.show', $subscription)
                ->with('error', 'Bu aboneliğe bağlı faturalanmış veya giderleştirilmiş sipariş var. Muhasebe kayıtlarını korumak için silinemez.');
        }

        $sozlesmeNo = $subscription->sozlesme_no;
        $subscription->delete();

        return redirect()
            ->route('subscriptions.index')
            ->with('success', "Abonelik ({$sozlesmeNo}) ve bağlı sipariş/geçmiş kayıtları tamamen silindi.");
    }

    public function toggleAutoRenew(Request $request, Subscription $subscription): \Illuminate\Http\JsonResponse|RedirectResponse
    {
        $next = ! (bool) $subscription->auto_renew;

        // Kural: Bitişi gelmiş ve durum iptal olmuş aboneliklerde otomatik yenileme tekrar açılamaz.
        if (
            $next === true
            && $subscription->durum === Subscription::DURUM_CANCELLED
            && $subscription->bitis_tarihi !== null
            && $subscription->bitis_tarihi->lte(now()->startOfDay())
        ) {
            $message = 'Bu abonelik bitişi geldiği için iptal olmuş. Otomatik yenileme tekrar açılamaz.';

            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'auto_renew' => (bool) $subscription->auto_renew,
                    'message' => $message,
                ], 422);
            }

            return redirect()
                ->route('subscriptions.index', $request->query())
                ->with('error', $message);
        }

        $subscription->update(['auto_renew' => $next]);

        $fresh = $subscription->fresh(['customerCari']) ?? $subscription;
        if ($next === false) {
            app(DomainEvents::class)->subscriptionAutoRenewDisabled($fresh);
        }

        $label = $fresh->auto_renew ? 'açıldı' : 'kapatıldı';

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'auto_renew' => (bool) $fresh->auto_renew,
                'message' => 'Otomatik yenileme '.$label.'.',
            ]);
        }

        return redirect()
            ->route('subscriptions.index', $request->query())
            ->with('success', 'Otomatik yenileme '.$label.'.');
    }

    public function createProjection(Request $request, Subscription $subscription): RedirectResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $this->projectionService->generateForSubscriptionAndMonth(
            $subscription,
            (int) $validated['year'],
            (int) $validated['month']
        );

        return redirect()
            ->route('subscriptions.show', $subscription)
            ->with('success', $validated['year'].'-'.str_pad($validated['month'], 2, '0', STR_PAD_LEFT).' için beklenen maliyet kaydı oluşturuldu.');
    }
}

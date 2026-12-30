<?php

namespace App\Http\Controllers;

use App\Models\Cari;
use App\Models\Subscription;
use App\Models\SubscriptionFeeMovement;
use App\Rules\CariEmailList;
use App\Services\SubscriptionFeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CariController extends Controller
{
    public function index(Request $request): View
    {
        $query = Cari::query();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('short_name', 'like', "%{$search}%")
                  ->orWhere('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('tax_number', 'like', "%{$search}%");
            });
        }

        $caris = $query
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return view('caris.index', compact('caris'));
    }

    public function show(Request $request, Cari $cari, SubscriptionFeeService $fees): View
    {
        $subscriptions = Subscription::query()
            ->where('customer_cari_id', $cari->id)
            ->with('product:id,name')
            ->orderByDesc('baslangic_tarihi')
            ->orderByDesc('id')
            ->get();

        $ids = $subscriptions->modelKeys();
        $openSalesDifferences = $fees->balances($ids);
        $availableFees = $fees->balances($ids, includeDrafts: true);
        $transfers = $fees->remainingTransfers($cari->id)->keyBy('source_subscription_id');
        $feeHistory = SubscriptionFeeMovement::query()->where('cari_id', $cari->id)
            ->forHistory()
            ->latest('id')->paginate(15, pageName: 'fee_page')->withQueryString();
        $today = today();
        $subscriptions = $subscriptions->map(function (Subscription $subscription) use ($today, $openSalesDifferences, $availableFees) {
            $periodEnded = $subscription->bitis_tarihi?->lte($today);
            [$status, $ended] = match (true) {
                $subscription->durum === Subscription::DURUM_CANCELLED => ['İptal edildi', true],
                $subscription->durum === Subscription::DURUM_PENDING => ['İptal planlandı', false],
                $subscription->baslangic_tarihi?->gt($today) === true => ['Başlamadı', false],
                $periodEnded && ! $subscription->auto_renew => ['Bitti', true],
                $periodEnded => ['Aktif · Yenileme bekleniyor', false],
                default => ['Aktif', false],
            };

            return [
                'subscription' => $subscription,
                'status' => $status,
                'ended' => $ended,
                'openSalesDifference' => ($openSalesDifferences[$subscription->id] ?? 0) / 100.0,
                'availableFeeCents' => $availableFees[$subscription->id] ?? 0,
            ];
        });

        $endedSubscriptions = $subscriptions->where('ended', true);
        $endedTotal = $endedSubscriptions->sum('openSalesDifference');
        $endedIds = $endedSubscriptions->pluck('subscription.id')->all();
        $closedFees = SubscriptionFeeMovement::query()->where('cari_id', $cari->id)
            ->whereIn('source_subscription_id', $endedIds)->whereNull('reverted_at')
            ->where(fn ($query) => $query->where('kind', SubscriptionFeeMovement::WAIVER)
                ->orWhere(fn ($invoiced) => $invoiced
                    ->whereIn('kind', [SubscriptionFeeMovement::INVOICE, SubscriptionFeeMovement::APPLICATION])
                    ->whereHas('invoice', fn ($invoice) => $invoice->whereNotNull('our_invoice_number')->where('our_invoice_number', '!=', ''))))
            ->groupBy('kind')->selectRaw('kind, SUM(amount_cents) as total_cents')->pluck('total_cents', 'kind');
        $waivedFees = $closedFees->get(SubscriptionFeeMovement::WAIVER, 0) / 100.0;
        $invoicedFees = ($closedFees->get(SubscriptionFeeMovement::INVOICE, 0)
            + $closedFees->get(SubscriptionFeeMovement::APPLICATION, 0)) / 100.0;
        $draftFees = round($endedTotal - $endedSubscriptions->sum('availableFeeCents') / 100.0, 2);
        $listFilters = $request->only(['search', 'page']);
        $canDelete = Cari::query()->whereKey($cari->id)->withoutActivity()->exists();
        $transferTargets = $subscriptions->filter(fn (array $row) => ! $row['ended']
            && $row['subscription']->durum === Subscription::DURUM_ACTIVE)->pluck('subscription');

        return view('caris.show', compact('cari', 'subscriptions', 'endedTotal', 'listFilters',
            'canDelete', 'transfers', 'feeHistory', 'transferTargets', 'waivedFees', 'invoicedFees', 'draftFees'));
    }

    public function create(): View
    {
        return view('caris.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatedCariPayload($request);

        Cari::create($validated);

        return redirect()
            ->route('caris.index')
            ->with('success', 'Cari eklendi.');
    }

    public function edit(Cari $cari): View
    {
        return view('caris.edit', compact('cari'));
    }

    public function update(Request $request, Cari $cari): RedirectResponse
    {
        $validated = $this->validatedCariPayload($request);

        $cari->update($validated);

        $destination = $request->boolean('from_details') && $request->user()->isAdmin()
            ? route('caris.show', ['cari' => $cari] + $request->only(['search', 'page']))
            : route('caris.index');

        return redirect($destination)->with('success', 'Cari güncellendi.');
    }

    public function destroy(Request $request, Cari $cari): RedirectResponse
    {
        $listFilters = $request->only(['search', 'page']);

        if (! Cari::query()->whereKey($cari->id)->withoutActivity()->delete()) {
            return redirect()
                ->route('caris.show', ['cari' => $cari] + $listFilters)
                ->with('error', 'İşlem geçmişi bulunan cariler silinemez.');
        }

        return redirect()
            ->route('caris.index', $listFilters)
            ->with('success', 'Cari silindi.');
    }

    public function quickUpdate(Request $request, Cari $cari): JsonResponse
    {
        $updatingEmail = $request->exists('email');
        $updatingNotify = $request->exists('notifications_enabled');
        $updatingTerm = $request->exists('is_vadeli');

        if (! $updatingEmail && ! $updatingNotify && ! $updatingTerm) {
            return response()->json(['message' => 'Güncellenecek alan yok.'], 422);
        }

        $rules = [];
        if ($updatingEmail) {
            $rules['email'] = ['nullable', 'string', 'max:'.CariEmailList::MAX_LENGTH, new CariEmailList];
        }
        if ($updatingNotify) {
            $rules['notifications_enabled'] = ['boolean'];
        }
        if ($updatingTerm) {
            $rules['is_vadeli'] = ['boolean'];
            $rules['odeme_vadesi_gun'] = [
                $request->boolean('is_vadeli') ? 'required' : 'nullable',
                'integer',
                'min:0',
                'max:3650',
            ];
        }

        $validated = $request->validate($rules);

        $payload = [];
        if ($updatingEmail) {
            $payload['email'] = Cari::normalizeEmailList($validated['email'] ?? null);
        }
        if ($updatingNotify || $updatingEmail) {
            $email = array_key_exists('email', $payload) ? $payload['email'] : $cari->email;
            $wantNotify = $updatingNotify
                ? $request->boolean('notifications_enabled')
                : (bool) $cari->notifications_enabled;
            $payload['notifications_enabled'] = $wantNotify && Cari::normalizeEmailList(is_string($email) ? $email : null) !== null;
        }
        if ($updatingTerm) {
            $payload['odeme_vadesi_gun'] = $request->boolean('is_vadeli')
                ? (int) $validated['odeme_vadesi_gun']
                : null;
        }

        $cari->update($payload);
        $cari->refresh();

        return response()->json([
            'ok' => true,
            'email' => $cari->email,
            'notifications_enabled' => $cari->notifications_enabled,
            'can_receive_notifications' => $cari->canReceiveNotifications(),
            'odeme_vadesi_gun' => $cari->odeme_vadesi_gun,
            'has_payment_term' => $cari->hasPaymentTerm(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedCariPayload(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'short_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'string', 'max:'.CariEmailList::MAX_LENGTH, new CariEmailList],
            'notifications_enabled' => ['required', 'boolean'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'tax_number' => ['nullable', 'string', 'max:50'],
            'cari_type' => ['nullable', 'string', 'max:32'],
            'is_vadeli' => ['nullable', 'boolean'],
            'odeme_vadesi_gun' => [$request->boolean('is_vadeli') ? 'required' : 'nullable', 'integer', 'min:0', 'max:3650'],
        ]);

        if (empty($validated['country_code'])) {
            $validated['country_code'] = 'TR';
        }

        $validated['email'] = Cari::normalizeEmailList($validated['email'] ?? null);
        $validated['notifications_enabled'] = $request->boolean('notifications_enabled')
            && $validated['email'] !== null;
        $validated['odeme_vadesi_gun'] = $request->boolean('is_vadeli')
            ? (int) $validated['odeme_vadesi_gun']
            : null;
        unset($validated['is_vadeli']);

        return $validated;
    }
}

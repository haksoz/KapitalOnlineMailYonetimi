<?php

namespace App\Http\Controllers;

use App\Models\Cari;
use App\Models\SalesInvoice;
use App\Models\Subscription;
use App\Models\SubscriptionFeeMovement as Movement;
use App\Services\SubscriptionFeeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CariFeeController extends Controller
{
    public function store(Request $request, Cari $cari, Subscription $subscription, SubscriptionFeeService $fees): RedirectResponse
    {
        abort_unless((int) $subscription->customer_cari_id === (int) $cari->id, 404);

        $data = $request->validate([
            'action' => ['required', 'in:transfer,invoice,waiver'],
            'amount_cents' => ['required', 'integer'],
            'target_subscription_id' => ['required_if:action,transfer', 'nullable', 'integer'],
            'note' => ['exclude_unless:action,waiver', 'required', 'string', 'max:300'],
        ]);

        $invoice = DB::transaction(function () use ($request, $cari, $subscription, $data, $fees) {
            Cari::query()->lockForUpdate()->findOrFail($cari->id);
            $source = $cari->subscriptionsAsCustomer()->lockForUpdate()->findOrFail($subscription->id);
            $this->check($fees->hasEnded($source), 'İşlem yalnızca sona eren aboneliklerde yapılabilir.');

            $amount = $fees->balances([$source->id], includeDrafts: true)[$source->id] ?? 0;
            $this->check($amount !== 0 && $amount === (int) $data['amount_cents'],
                'Kullanılabilir fark değişti. Cariyi yeniden inceleyin.');
            $this->check(! $fees->remainingTransfers($cari->id)->contains('source_subscription_id', $source->id),
                'Bu fark için açık bir devir bulunuyor.');

            $movement = [
                'cari_id' => $cari->id,
                'source_subscription_id' => $source->id,
                'source_contract' => $source->sozlesme_no ?: '#'.$source->id,
                'kind' => $data['action'],
                'amount_cents' => $amount,
                'note' => $data['note'] ?? null,
                'created_by' => $request->user()->id,
            ];

            if ($data['action'] === Movement::TRANSFER) {
                $target = $cari->subscriptionsAsCustomer()->lockForUpdate()->find($data['target_subscription_id']);
                $this->check($target && $target->id !== $source->id
                    && $target->durum === Subscription::DURUM_ACTIVE && ! $fees->hasEnded($target),
                    'Aynı cariye ait ve devam eden bir abonelik seçin.');
                $movement['target_subscription_id'] = $target->id;
                $movement['target_contract'] = $target->sozlesme_no ?: '#'.$target->id;
            }

            $invoice = null;
            if ($data['action'] === Movement::INVOICE) {
                $this->check($amount > 0, 'Ayrı satış faturası yalnızca pozitif fiyat farkı için hazırlanabilir.');
                $invoice = SalesInvoice::create([
                    'customer_cari_id' => $cari->id,
                    'total_amount_tl' => $amount / 100,
                    'order_number' => SalesInvoice::getNextFaturaTakipNo(),
                ]);
                $line = $invoice->lines()->create([
                    'fee_subscription_id' => $source->id,
                    'fee_vat_rate' => $source->vat_rate ?? 20,
                    'line_amount_tl' => $amount / 100,
                ]);
                $movement['sales_invoice_id'] = $invoice->id;
                $movement['sales_invoice_line_id'] = $line->id;
            }

            Movement::create($movement);

            return $invoice;
        }, 3);

        if ($invoice) {
            return redirect()->route('sales-invoices.show', $invoice)->with('success', 'Fiyat farkı faturası hazırlandı.');
        }

        return redirect()->route('caris.show', ['cari' => $cari] + $request->only(['search', 'page']))
            ->with('success', $data['action'] === Movement::TRANSFER ? 'Açık satış farkı devredildi.' : 'Açık satış farkı yansıtmadan kapatıldı.');
    }

    public function cancelTransfer(Request $request, Cari $cari, Movement $movement, SubscriptionFeeService $fees): RedirectResponse
    {
        DB::transaction(function () use ($cari, $movement, $fees): void {
            Cari::query()->lockForUpdate()->findOrFail($cari->id);
            abort_unless((int) $movement->cari_id === (int) $cari->id && $movement->kind === Movement::TRANSFER, 404);
            $transfer = $fees->remainingTransfers($cari->id)->firstWhere('id', $movement->id);
            $this->check($transfer && $transfer->remaining_cents !== 0, 'Kaldırılabilecek açık devir bulunamadı.');
            $this->check($transfer->canCancelTransfer(), 'Faturaya veya taslağa uygulanmış devir kaldırılamaz.');
            $transfer->update(['reverted_at' => now()]);
        }, 3);

        $subscriptionId = $request->integer('from_subscription_id');
        $destination = $subscriptionId > 0
            && in_array($subscriptionId, [(int) $movement->source_subscription_id, (int) $movement->target_subscription_id], true)
            ? route('subscriptions.show', $subscriptionId)
            : route('caris.show', ['cari' => $cari] + $request->only(['search', 'page', 'fee_page']));

        return redirect($destination)->with('success', 'Devir kaldırıldı. Fark kaynak abonelikte yeniden işleme açık.');
    }

    public function reopenWaiver(Request $request, Cari $cari, Movement $movement): RedirectResponse
    {
        abort_unless((int) $movement->cari_id === (int) $cari->id && $movement->kind === Movement::WAIVER, 404);

        $reopened = DB::transaction(function () use ($cari, $movement): bool {
            Cari::query()->lockForUpdate()->findOrFail($cari->id);
            $cari->subscriptionsAsCustomer()->lockForUpdate()->findOrFail($movement->source_subscription_id);

            return Movement::query()->whereKey($movement->id)->whereNull('reverted_at')
                ->update(['reverted_at' => now()]) === 1;
        }, 3);

        $destination = $request->boolean('from_subscription')
            ? route('subscriptions.show', $movement->source_subscription_id)
            : route('caris.show', ['cari' => $cari] + $request->only(['search', 'page', 'fee_page']));

        return redirect($destination)->with(
            $reopened ? 'success' : 'info',
            $reopened ? 'Kapatma geri alındı. Tutar aboneliğin açık satış farkına döndü.' : 'Bu kapatma daha önce geri alınmış.'
        );
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['fee' => $message]);
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\Cari;
use App\Models\PendingBilling;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\Subscription;
use App\Models\SubscriptionFeeMovement;
use App\Models\User;
use App\Services\SubscriptionFeeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionFeeMovementTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): Cari
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]));

        return Cari::create(['name' => 'Solo', 'cari_type' => 'customer']);
    }

    private function subscription(Cari $cari, string $number, bool $ended): Subscription
    {
        return Subscription::create([
            'customer_cari_id' => $cari->id,
            'product_id' => Product::create(['name' => $number === '100X' ? 'Microsoft 365 Standard' : 'Microsoft 365 Standard Teams hariç'])->id,
            'sozlesme_no' => $number,
            'baslangic_tarihi' => today()->subYear(),
            'bitis_tarihi' => $ended ? today()->subDay() : today()->addYear(),
            'durum' => $ended ? Subscription::DURUM_CANCELLED : Subscription::DURUM_ACTIVE,
            'auto_renew' => ! $ended,
            'taahhut_tipi' => Subscription::TAAHHUT_MONTHLY_COMMITMENT,
            'faturalama_periyodu' => Subscription::FATURALAMA_MONTHLY,
            'quantity' => 1,
            'vat_rate' => 10,
        ]);
    }

    private function order(Subscription $subscription, ?int $difference = null): PendingBilling
    {
        return PendingBilling::create([
            'subscription_id' => $subscription->id,
            'period_start' => today()->subMonth()->startOfMonth(),
            'period_end' => today()->subMonth()->endOfMonth(),
            'status' => $difference === null ? PendingBilling::STATUS_PENDING : PendingBilling::STATUS_INVOICED,
            'expected_alis_tl' => 50,
            'expected_satis_tl' => 100,
            'fee_difference_tl' => $difference,
        ]);
    }

    public function test_transfer_to_a_different_product_uses_the_normal_invoice_adjustment_and_records_its_source(): void
    {
        $cari = $this->customer();
        $source = $this->subscription($cari, '100X', true);
        $target = $this->subscription($cari, '200Y', false);
        $other = $this->subscription(Cari::create(['name' => 'Başka cari']), '300Z', false);
        $this->order($source, -125);
        $order = $this->order($target);
        $feeUrl = route('caris.fees.store', [$cari, $source]);

        $this->get(route('caris.show', $cari))->assertOk()
            ->assertSee('Microsoft 365 Standard Teams hariç')
            ->assertDontSee('Ayrı fiyat farkı faturası hazırla');
        $this->post($feeUrl, ['action' => 'transfer', 'amount_cents' => -12500, 'target_subscription_id' => $other->id])
            ->assertSessionHasErrors('fee');
        $this->post($feeUrl, ['action' => 'transfer', 'amount_cents' => -12500, 'target_subscription_id' => $target->id])
            ->assertRedirect(route('caris.show', $cari));
        $transfer = SubscriptionFeeMovement::where('kind', SubscriptionFeeMovement::TRANSFER)->sole();
        $cancelUrl = route('caris.fees.cancel-transfer', [$cari, $transfer]);
        $this->get(route('sales-invoices.create', ['pending_billing_ids' => [$order->id]]))
            ->assertOk()->assertSee('100X devri')->assertSee('125,00');
        $this->get(route('subscriptions.show', $source))->assertOk()
            ->assertSee('Satış farkı geçmişi')->assertSee('Aboneliğe devredildi')->assertSee('200Y')
            ->assertViewHas('orderSummaries', fn ($rows) => $rows->getCollection()->every(fn ($row) => $row instanceof PendingBilling));
        $this->getJson(route('subscriptions.order-summary-totals', $source))
            ->assertOk()->assertJsonPath('fark_tl', -125)->assertJsonPath('actual_satis_tl', 0);

        $params = [
            'customer_cari_id' => $cari->id, 'pending_billing_ids' => [$order->id],
            'line_amounts' => [$order->id => 100], 'add_fark' => [$order->id],
        ];
        $this->post(route('sales-invoices.store'), $params)->assertRedirect();
        $draft = SalesInvoice::sole();
        $this->assertSame('0.00', $draft->total_amount_tl);
        $line = $draft->lines()->sole();
        $this->get(route('sales-invoices.show', $draft))->assertOk()
            ->assertSee('100X sözleşmesinden devir')->assertSee('Önerilen ek açıklama')->assertSee('Açıklamaya ekle');
        $this->assertStringNotContainsString('100X', $line->atmacaLine());
        $this->patch(route('sales-invoices.fee-description', [$draft, $line]), [
            'fee_description' => '100X sözleşmesinden devreden fiyat farkı',
        ])->assertRedirect(route('sales-invoices.show', $draft));
        $this->assertStringContainsString('100X sözleşmesinden devreden fiyat farkı', $line->fresh()->atmacaLine());
        $fees = app(SubscriptionFeeService::class);
        $this->assertSame(-12500, $fees->balances([$source->id])[$source->id]);
        $this->assertSame(-2500, $fees->balances([$source->id], includeDrafts: true)[$source->id]);
        $this->assertSame(0, $fees->balances([$target->id])[$target->id]);
        $this->get(route('subscriptions.show', $source))->assertOk()->assertDontSee('Devri geri al')
            ->assertSee('Fatura taslağına alındı')->assertSee('Taslağa ayrılan -100,00 TL');
        $this->delete($cancelUrl)->assertSessionHasErrors('fee');

        $this->post(route('sales-invoices.revert', $draft))->assertRedirect();
        $this->assertModelMissing($draft);
        $this->assertSame(-12500, $fees->balances([$source->id], includeDrafts: true)[$source->id]);
        $this->assertDatabaseHas('subscription_fee_movements', [
            'kind' => SubscriptionFeeMovement::APPLICATION,
            'amount_cents' => -10000,
            'invoice_reference' => $draft->order_number,
            'sales_invoice_id' => null,
        ]);

        $this->post(route('sales-invoices.store'), $params)->assertRedirect();
        $invoice = SalesInvoice::sole();
        $this->patch(route('sales-invoices.update-invoice-details', $invoice), [
            'our_invoice_number' => 'FAT-DEVR-01', 'our_invoice_date' => today()->toDateString(),
        ])->assertRedirect(route('sales-invoices.index'));
        $this->get(route('subscriptions.show', $target))->assertOk()
            ->assertSee('Satış fatura no')->assertSee('FAT-DEVR-01')->assertSee('Fatura detayları')
            ->assertSee('Kısmen yansıtıldı')
            ->assertViewHas('feeHistory', fn ($history) => $history->total() === 1);
        $this->assertSame(-2500, $fees->balances([$source->id])[$source->id]);
        $this->delete($cancelUrl)->assertSessionHasErrors('fee');
        $this->get(route('caris.show', $cari))->assertOk()
            ->assertSee('Kısmen yansıtıldı')->assertSee('-25,00 TL')->assertSee('FAT-DEVR-01')->assertSee('Geri alındı')
            ->assertDontSee('Devreden fark faturaya uygulandı')
            ->assertViewHas('feeHistory', fn ($history) => $history->total() === 1);
    }

    public function test_unused_transfer_can_be_removed_and_the_source_can_choose_another_action(): void
    {
        $cari = $this->customer();
        $source = $this->subscription($cari, '100X', true);
        $target = $this->subscription($cari, '200Y', false);
        $this->order($source, 125);
        $url = route('caris.fees.store', [$cari, $source]);
        $this->post($url, ['action' => 'transfer', 'amount_cents' => 12500, 'target_subscription_id' => $target->id])
            ->assertRedirect(route('caris.show', $cari));
        $transfer = SubscriptionFeeMovement::sole();

        $this->get(route('caris.show', $cari))->assertOk()
            ->assertSeeInOrder(['Devredildi → 200Y', 'Satış farkı geçmişi', 'Devri geri al']);

        $subscriptionCancelUrl = route('caris.fees.cancel-transfer', [
            'cari' => $cari, 'movement' => $transfer, 'from_subscription_id' => $target->id,
        ]);
        $this->get(route('subscriptions.show', $target))->assertOk()
            ->assertSeeInOrder(['Satış farkı geçmişi', 'Devri geri al', 'Bekleyen ve faturalanan siparişlerin özeti'])
            ->assertSee($subscriptionCancelUrl);

        $this->delete($subscriptionCancelUrl)->assertRedirect(route('subscriptions.show', $target));
        $this->assertNotNull($transfer->fresh()->reverted_at);
        $this->get(route('subscriptions.show', $source))->assertOk()
            ->assertDontSee('Aboneliğe devredildi');
        $this->get(route('caris.show', $cari))->assertOk()
            ->assertSee('Geri alındı')->assertSee('Ayrı fiyat farkı faturası hazırla');
        $this->post($url, ['action' => 'waiver', 'amount_cents' => 12500, 'note' => 'Mutabakat'])
            ->assertRedirect(route('caris.show', $cari));
    }

    public function test_standalone_invoice_reserves_the_difference_until_issued_and_shows_its_description(): void
    {
        $cari = $this->customer();
        $source = $this->subscription($cari, '100X', true);
        $this->order($source, 125)->update(['expected_satis_tl' => 200, 'actual_satis_tl' => 75]);
        $url = route('caris.fees.store', [$cari, $source]);
        $payload = ['action' => 'invoice', 'amount_cents' => 12500];

        $this->post($url, $payload)->assertRedirect();
        $invoice = SalesInvoice::sole();
        $this->assertSame(12.5, $invoice->systemVatTotalTl());
        $line = $invoice->lines()->sole();
        $this->assertNull($line->pending_billing_id);
        $this->get(route('sales-invoices.show', $invoice))->assertOk()
            ->assertSee('Microsoft 365 Standard - Sözleşme: *100X* - Fiyat farkı')
            ->assertSee('Ek açıklama (isteğe bağlı)');
        $this->get(route('subscriptions.show', $source))->assertOk()
            ->assertSee('Bekleyen ve faturalanan siparişlerin özeti')
            ->assertSee('Fiyat farkı faturası')
            ->assertSee('Taslak')
            ->assertSee($invoice->order_number)
            ->assertSee(route('sales-invoices.show', $invoice));
        $descriptionUrl = route('sales-invoices.fee-description', [$invoice, $line]);
        $this->patch($descriptionUrl, ['fee_description' => 'Sözleşme sonu bakiye'])
            ->assertRedirect(route('sales-invoices.show', $invoice));
        $this->assertStringContainsString('Fiyat farkı - Sözleşme sonu bakiye', $line->fresh()->atmacaLine());
        $this->get(route('sales-invoices.index'))->assertOk();
        $this->getJson(route('subscriptions.order-summary-totals', $source))
            ->assertOk()->assertJsonPath('actual_satis_tl', 75)->assertJsonPath('fark_tl', 125);
        $this->post($url, $payload)->assertSessionHasErrors('fee');
        $this->assertDatabaseCount('sales_invoices', 1);

        $this->patch(route('sales-invoices.update-invoice-details', $invoice), [
            'our_invoice_number' => 'FAT-FARK-01', 'our_invoice_date' => today()->toDateString(),
        ])->assertRedirect(route('sales-invoices.index'));
        $this->patch($descriptionUrl, ['fee_description' => 'Başka açıklama'])->assertSessionHasErrors('fee_description');
        $this->assertSame('Sözleşme sonu bakiye', $line->fresh()->description);
        $this->assertSame(0.0, PendingBilling::feeBalancesBySubscription([$source->id])[$source->id]);
        $this->get(route('caris.show', $cari))->assertOk()
            ->assertSee('Ayrı fiyat farkı faturası')->assertSee('FAT-FARK-01')->assertSee('Sözleşme sonu bakiye')
            ->assertViewHas('invoicedFees', 125.0)->assertViewHas('waivedFees', 0.0);
        $this->get(route('subscriptions.show', $source))->assertOk()
            ->assertSee('FAT-FARK-01')->assertSee('Sözleşme sonu bakiye');
        $this->get(route('admin.reports.cari-ledger', ['cari_id' => $cari->id, 'movement_type' => 'satis', 'get_data' => 1]))
            ->assertOk()->assertSee('Fiyat farkı satışı')->assertSee('FAT-FARK-01');
        $this->getJson(route('admin.reports.cari-ledger.totals', ['cari_id' => $cari->id, 'product_id' => $source->product_id]))
            ->assertOk()->assertJsonPath('expected_satis_tl', 200)->assertJsonPath('actual_satis_tl', 200)
            ->assertJsonPath('fark_satis_tl', 0);
        $this->getJson(route('subscriptions.order-summary-totals', $source))
            ->assertOk()->assertJsonPath('actual_satis_tl', 200)->assertJsonPath('fark_tl', 0)
            ->assertJsonPath('issued_price_difference_tl', 125);

        $this->post(route('sales-invoices.revert', $invoice))
            ->assertRedirect(route('subscriptions.show', $source));
        $this->assertModelMissing($invoice);
        $this->assertSame(125.0, PendingBilling::feeBalancesBySubscription([$source->id])[$source->id]);
        $this->assertDatabaseHas('subscription_fee_movements', [
            'kind' => SubscriptionFeeMovement::INVOICE,
            'invoice_reference' => 'FAT-FARK-01',
            'sales_invoice_id' => null,
        ]);
        $this->getJson(route('subscriptions.order-summary-totals', $source))
            ->assertOk()->assertJsonPath('actual_satis_tl', 75)->assertJsonPath('fark_tl', 125);
    }

    public function test_waiver_needs_a_reason_and_closes_the_balance_with_a_history_entry(): void
    {
        $cari = $this->customer();
        $source = $this->subscription($cari, '100X', true);
        $this->order($source, 45);
        $url = route('caris.fees.store', [$cari, $source]);
        $payload = ['action' => 'waiver', 'amount_cents' => 4500];

        $this->post($url, $payload)->assertSessionHasErrors('note');
        $this->post($url, $payload + ['note' => 'Müşteriyle mutabakat'])
            ->assertRedirect(route('caris.show', $cari));
        $this->assertSame(0.0, PendingBilling::feeBalancesBySubscription([$source->id])[$source->id]);
        $this->get(route('caris.show', $cari))->assertOk()
            ->assertSee('Yansıtmadan kapatıldı')->assertSee('Müşteriyle mutabakat')->assertDontSee('İşlem seçin')
            ->assertSee('Kapatmayı geri al')
            ->assertViewHas('waivedFees', 45.0)->assertViewHas('invoicedFees', 0.0)->assertViewHas('endedTotal', 0.0);
        $this->get(route('subscriptions.show', $source))->assertOk()
            ->assertSee('Satış farkı geçmişi')->assertSee('Yansıtmadan kapatıldı')->assertSee('Müşteriyle mutabakat')
            ->assertSee('Kapatmayı geri al')
            ->assertViewHas('orderSummaries', fn ($rows) => $rows->getCollection()->every(fn ($row) => $row instanceof PendingBilling));
        $this->assertDatabaseCount('sales_invoices', 0);

        $movement = SubscriptionFeeMovement::sole();
        $this->delete(route('caris.fees.reopen-waiver', [
            'cari' => $cari, 'movement' => $movement, 'from_subscription' => 1,
        ]))->assertRedirect(route('subscriptions.show', $source));
        $this->assertSame(45.0, PendingBilling::feeBalancesBySubscription([$source->id])[$source->id]);
        $this->delete(route('caris.fees.reopen-waiver', [$cari, $movement]))
            ->assertRedirect(route('caris.show', $cari))->assertSessionHas('info');
        $this->get(route('caris.show', $cari))->assertOk()
            ->assertSee('Geri alındı')->assertSee('Müşteriyle mutabakat')->assertDontSee('Kapatmayı geri al')
            ->assertViewHas('waivedFees', 0.0)->assertViewHas('endedTotal', 45.0);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Cari;
use App\Models\PendingBilling;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PendingBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesInvoiceLineAmountTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    /**
     * @return array{0: Cari, 1: Subscription, 2: PendingBilling}
     */
    private function makePendingOrder(): array
    {
        $customerCari = Cari::create([
            'name' => 'Musteri Fatura',
            'short_name' => 'Musteri Fatura',
            'cari_type' => 'customer',
            'tax_number' => '1122334455',
        ]);

        $subscription = Subscription::create([
            'customer_cari_id' => $customerCari->id,
            'provider_cari_id' => $customerCari->id,
            'sozlesme_no' => 'SOZ-FTN-001',
            'baslangic_tarihi' => '2026-01-01',
            'bitis_tarihi' => '2027-01-01',
            'taahhut_tipi' => Subscription::TAAHHUT_MONTHLY_COMMITMENT,
            'faturalama_periyodu' => Subscription::FATURALAMA_MONTHLY,
            'durum' => Subscription::DURUM_ACTIVE,
            'auto_renew' => true,
            'quantity' => 1,
            'usd_birim_alis' => 10,
            'usd_birim_satis' => 20,
            'vat_rate' => 20,
        ]);

        $pendingBilling = PendingBilling::create([
            'subscription_id' => $subscription->id,
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
            'status' => PendingBilling::STATUS_PENDING,
            'expected_alis_tl' => 100,
            'expected_satis_tl' => 200,
        ]);

        return [$customerCari, $subscription, $pendingBilling];
    }

    public function test_invalid_xml_returns_to_input_with_message_and_preserves_text(): void
    {
        $this->actingAs($this->makeUser())
            ->post(route('sales-invoices.store-sales-invoice-xml'), ['xml_content' => 'yanlışlıkla yazılan metin'])
            ->assertRedirect(route('sales-invoices.sales-invoice-xml'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'Geçerli bir XML'))
            ->assertSessionHasInput('xml_content', 'yanlışlıkla yazılan metin');
        $this->assertDatabaseCount('sales_invoices', 0);
    }

    public function test_postponed_order_uses_period_quantity_for_listing_and_sale(): void
    {
        [, $subscription, $order] = $this->makePendingOrder();
        $subscription->update(['quantity' => 3]);
        $subscription->quantityChanges()->create([
            'previous_quantity' => 10,
            'new_quantity' => 6,
            'effective_date' => '2026-09-01',
        ]);
        $subscription->quantityHistories()->create([
            'previous_quantity' => 6,
            'new_quantity' => 3,
            'effective_date' => '2026-10-01',
        ]);
        $order->update([
            'period_quantity' => null,
            'status' => PendingBilling::STATUS_POSTPONED,
            'exchange_rate_used' => 2,
            'expected_alis_tl' => 60,
            'expected_satis_tl' => 120,
        ]);

        $this->actingAs($this->makeUser())
            ->get(route('pending-billings.index', ['status' => 'postponed']))
            ->assertOk()
            ->assertViewHas('pendingBillings', fn ($orders) => $orders->first()->quantityForPeriod() === 10);

        $this->get(route('sales-invoices.create', ['pending_billing_ids' => [$order->id]]))
            ->assertOk()
            ->assertViewHas('saleAmounts', fn ($amounts) => $amounts[$order->id] === 400.0);

        $service = app(PendingBillingService::class);
        $this->assertTrue($service->refreshAmountsForRecord($order->fresh(), 2));
        $this->assertDatabaseHas('pending_billings', [
            'id' => $order->id,
            'period_quantity' => 10,
            'expected_alis_tl' => 200,
            'expected_satis_tl' => 400,
        ]);
        $this->assertSame(6, $order->fresh()->fill(['period_start' => '2026-09-01'])->quantityForPeriod());
        $this->assertSame(3, $order->fresh()->fill(['period_start' => '2026-10-01'])->quantityForPeriod());

        $order->update(['actual_alis_tl' => 175, 'expected_satis_tl' => 350, 'supplier_invoice_quantity' => 9]);
        $this->assertSame(9, $order->fresh()->quantityForPeriod());
        $this->assertSame(350.0, $service->saleAmountForOrder($order->fresh(), 2));
    }

    public function test_xml_matching_includes_multiple_periods_before_invoice_month(): void
    {
        [$customer, $subscription, $firstPeriod] = $this->makePendingOrder();
        $customer->update(['country_code' => 'TR']);
        $secondPeriod = PendingBilling::create([
            'subscription_id' => $subscription->id,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'status' => PendingBilling::STATUS_PENDING,
        ]);
        $invoice = SalesInvoice::create(['customer_cari_id' => $customer->id, 'total_amount_tl' => 400]);
        foreach ([$firstPeriod, $secondPeriod] as $period) {
            $invoice->lines()->create(['pending_billing_id' => $period->id, 'line_amount_tl' => 200]);
        }
        $otherCustomer = Cari::create(['name' => 'Other', 'cari_type' => 'customer']);
        $otherInvoice = SalesInvoice::create(['customer_cari_id' => $otherCustomer->id]);
        $otherPeriod = $firstPeriod->replicate();
        $otherPeriod->period_start = '2026-06-01';
        $otherPeriod->period_end = '2026-06-30';
        $otherPeriod->save();
        $otherInvoice->lines()->create(['pending_billing_id' => $otherPeriod->id, 'line_amount_tl' => 200]);
        $issuedInvoice = SalesInvoice::create(['customer_cari_id' => $customer->id, 'our_invoice_number' => 'ISSUED']);
        $issuedPeriod = $firstPeriod->replicate();
        $issuedPeriod->period_start = '2026-07-01';
        $issuedPeriod->period_end = '2026-07-31';
        $issuedPeriod->save();
        $issuedInvoice->lines()->create(['pending_billing_id' => $issuedPeriod->id, 'line_amount_tl' => 200]);
        $xml = <<<'XML'
<Invoice xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2">
    <cbc:ID>TEST-XML</cbc:ID>
    <cbc:IssueDate>2026-11-13</cbc:IssueDate>
    <cac:AccountingCustomerParty><cac:Party><cac:PartyIdentification><cbc:ID schemeID="VKN">1122334455</cbc:ID></cac:PartyIdentification></cac:Party></cac:AccountingCustomerParty>
    <cac:InvoiceLine><cac:Item><cbc:Name>Service *SOZ-FTN-001*</cbc:Name></cac:Item></cac:InvoiceLine>
    <cac:LegalMonetaryTotal><cbc:TaxExclusiveAmount currencyID="TRY">400.01</cbc:TaxExclusiveAmount></cac:LegalMonetaryTotal>
</Invoice>
XML;
        $this->actingAs($this->makeUser())
            ->post(route('sales-invoices.store-sales-invoice-xml'), ['xml_content' => $xml])
            ->assertRedirect(route('sales-invoices.sales-invoice-xml-match-preview'))
            ->assertSessionHas('sales_invoice_xml_parsed', fn ($data) => array_column($data['candidates'], 'id') === [$invoice->id]);
        $this->assertNull($invoice->fresh()->our_invoice_number);
    }

    public function test_store_uses_overridden_line_amount_as_actual_satis(): void
    {
        $user = $this->makeUser();
        [$customerCari, , $pendingBilling] = $this->makePendingOrder();

        $response = $this->actingAs($user)->post(route('sales-invoices.store'), [
            'customer_cari_id' => $customerCari->id,
            'pending_billing_ids' => [$pendingBilling->id],
            'line_amounts' => [$pendingBilling->id => 333.25],
        ]);

        $invoice = SalesInvoice::query()->firstOrFail();
        $response->assertRedirect(route('sales-invoices.show', $invoice));
        $this->assertEquals(333.25, (float) $invoice->total_amount_tl);

        $pendingBilling->refresh();
        $this->assertSame(PendingBilling::STATUS_INVOICED, $pendingBilling->status);
        $this->assertEquals(333.25, (float) $pendingBilling->actual_satis_tl);
        $this->assertDatabaseHas('sales_invoice_lines', [
            'sales_invoice_id' => $invoice->id,
            'pending_billing_id' => $pendingBilling->id,
            'line_amount_tl' => 333.25,
        ]);
    }

    public function test_late_supplier_invoice_updates_sale_target_and_preserves_purchase_estimate(): void
    {
        [$customer, , $order] = $this->makePendingOrder();

        $this->actingAs($this->makeUser())->post(route('sales-invoices.store'), [
            'customer_cari_id' => $customer->id,
            'pending_billing_ids' => [$order->id],
            'line_amounts' => [$order->id => 200],
        ])->assertRedirect();

        $this->post(route('pending-billings.store-supplier-invoice', $order), [
            'supplier_invoice_number' => 'ALS-001',
            'supplier_invoice_date' => '2026-09-01',
            'quantity' => 1,
            'actual_alis_tl' => 110,
        ])->assertRedirect();

        $this->get(route('admin.reports.cari-ledger.totals', ['cari_id' => $customer->id]))
            ->assertOk()
            ->assertJson([
                'expected_alis_tl' => 100,
                'actual_alis_tl' => 110,
                'fark_alis_tl' => 10,
                'expected_satis_tl' => 220,
                'actual_satis_tl' => 200,
                'fark_satis_tl' => 20,
            ]);

        $this->assertSame('20.00', $order->fresh()->fee_difference_tl);
    }

    public function test_store_adds_only_the_remaining_fark_on_top_of_overridden_amount(): void
    {
        $user = $this->makeUser();
        [$customerCari, $subscription, $pendingBilling] = $this->makePendingOrder();

        $prior = PendingBilling::create([
            'subscription_id' => $subscription->id,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'status' => PendingBilling::STATUS_INVOICED,
            'expected_alis_tl' => 100,
            'expected_satis_tl' => 200,
            'actual_satis_tl' => 180,
            'fee_difference_tl' => 25,
        ]);
        $this->assertTrue($prior->exists);

        $response = $this->actingAs($user)->post(route('sales-invoices.store'), [
            'customer_cari_id' => $customerCari->id,
            'pending_billing_ids' => [$pendingBilling->id],
            'line_amounts' => [$pendingBilling->id => 210],
            'add_fark' => [$pendingBilling->id],
        ]);

        $invoice = SalesInvoice::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('sales-invoices.show', $invoice));
        $this->assertEquals(225.0, (float) $invoice->total_amount_tl);

        $pendingBilling->refresh();
        $this->assertEquals(225.0, (float) $pendingBilling->actual_satis_tl);
        $this->assertSame('25.00', $pendingBilling->applied_fee_difference_tl);
        $this->assertDatabaseHas('sales_invoice_lines', [
            'pending_billing_id' => $pendingBilling->id,
            'line_amount_tl' => 225,
        ]);
    }

    public function test_manual_amounts_can_split_and_clear_prior_fee_balance_across_periods(): void
    {
        [$customer, $subscription, $november] = $this->makePendingOrder();
        $november->update(['period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
        $december = $november->replicate()->fill(['period_start' => '2026-12-01', 'period_end' => '2026-12-31']);
        $december->save();
        $prior = $november->replicate()->fill([
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => PendingBilling::STATUS_INVOICED,
            'fee_difference_tl' => 44,
        ]);
        $prior->save();

        $this->actingAs($this->makeUser())
            ->post(route('sales-invoices.store'), [
                'customer_cari_id' => $customer->id,
                'pending_billing_ids' => [$november->id, $december->id],
                'line_amounts' => [$november->id => 222, $december->id => 222],
            ])
            ->assertRedirect();

        $invoice = SalesInvoice::query()->sole();
        $this->assertSame('444.00', $invoice->total_amount_tl);
        $this->assertSame('22.00', $november->fresh()->applied_fee_difference_tl);
        $this->assertSame('22.00', $december->fresh()->applied_fee_difference_tl);
        $this->assertSame(0.0, PendingBilling::feeBalancesBySubscription([$subscription->id])[$subscription->id]);

        $november->refresh()->update(['fee_difference_tl' => -22]);
        $this->assertSame(0.0, PendingBilling::feeBalancesBySubscription([$subscription->id])[$subscription->id]);

        $this->post(route('sales-invoices.revert', $invoice))->assertRedirect();
        $this->assertSame(44.0, PendingBilling::feeBalancesBySubscription([$subscription->id])[$subscription->id]);
        $this->assertNull($november->fresh()->applied_fee_difference_tl);
    }

    public function test_prior_invoices_without_recorded_fees_can_reduce_the_next_invoice(): void
    {
        [$customer, $subscription, $order] = $this->makePendingOrder();
        $order->update(['period_start' => '2026-12-03', 'expected_satis_tl' => 3180.87]);

        foreach ([
            ['2026-09-03', 3066.08, 3006.32, 59.76],
            ['2026-10-03', 3066.08, 3125.84, null],
            ['2026-11-03', 3120.06, 3179.82, null],
        ] as [$period, $expected, $actual, $fee]) {
            PendingBilling::create([
                'subscription_id' => $subscription->id,
                'period_start' => $period,
                'period_end' => $period,
                'status' => PendingBilling::STATUS_INVOICED,
                'expected_satis_tl' => $expected,
                'actual_satis_tl' => $actual,
                'fee_difference_tl' => $fee,
            ]);
        }

        $this->assertEqualsWithDelta(-59.76, PendingBilling::feeBalancesBySubscription([$subscription->id])[$subscription->id], 0.001);

        $this->actingAs($this->makeUser())->post(route('sales-invoices.store'), [
            'customer_cari_id' => $customer->id,
            'pending_billing_ids' => [$order->id],
            'line_amounts' => [$order->id => 3180.87],
            'add_fark' => [$order->id],
        ])->assertRedirect();

        $this->assertSame('3121.11', $order->fresh()->actual_satis_tl);
        $this->assertSame('-59.76', $order->fresh()->applied_fee_difference_tl);
        $this->assertEqualsWithDelta(0, PendingBilling::feeBalancesBySubscription([$subscription->id])[$subscription->id], 0.001);
    }

    public function test_store_rejects_negative_line_amount(): void
    {
        $user = $this->makeUser();
        [$customerCari, , $pendingBilling] = $this->makePendingOrder();

        $response = $this->actingAs($user)->from(route('sales-invoices.create', [
            'pending_billing_ids' => [$pendingBilling->id],
        ]))->post(route('sales-invoices.store'), [
            'customer_cari_id' => $customerCari->id,
            'pending_billing_ids' => [$pendingBilling->id],
            'line_amounts' => [$pendingBilling->id => -10],
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('line_amounts.'.$pendingBilling->id);
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('sales_invoice_lines', 0);
    }
}

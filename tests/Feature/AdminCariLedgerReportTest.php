<?php

namespace Tests\Feature;

use App\Models\Cari;
use App\Models\PendingBilling;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCariLedgerReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_cari_ledger_report_with_group_totals(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $customerCari = Cari::create([
            'name' => 'Musteri A',
            'short_name' => 'Musteri A',
            'cari_type' => 'customer',
            'tax_number' => '1234567890',
        ]);

        $subscription = Subscription::create([
            'customer_cari_id' => $customerCari->id,
            'provider_cari_id' => $customerCari->id,
            'sozlesme_no' => 'SOZ-001',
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
            'period_start' => '2026-02-01',
            'period_end' => '2026-02-28',
            'status' => PendingBilling::STATUS_INVOICED,
            'expected_alis_tl' => 100,
            'actual_alis_tl' => 110,
            'expected_satis_tl' => 200,
            'actual_satis_tl' => 180,
            'supplier_invoice_number' => 'ALS-001',
            'supplier_invoice_date' => '2026-02-15',
        ]);

        $salesInvoice = SalesInvoice::create([
            'customer_cari_id' => $customerCari->id,
            'our_invoice_number' => 'SAT-001',
            'our_invoice_date' => '2026-02-20',
            'total_amount_tl' => 180,
        ]);

        SalesInvoiceLine::create([
            'sales_invoice_id' => $salesInvoice->id,
            'pending_billing_id' => $pendingBilling->id,
            'line_amount_tl' => 180,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.reports.cari-ledger', ['get_data' => 1]));

        $response->assertOk();
        $response->assertSee('Cari Hesap Dökümü');
        $response->assertSee('Finansal Toplamlar');
        $response->assertDontSee('Musteri A Dip Toplam');
        $response->assertSee('ALS-001');
        $response->assertSee('SAT-001');
        $response->assertSee('10,00');
        $response->assertSee('20,00');
        $response->assertSee('Giderleştirildi');
    }

    public function test_cari_inspection_and_ledger_show_the_same_open_sales_balance(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $cari = Cari::create(['name' => 'Solo', 'cari_type' => 'customer']);
        $ended = Subscription::create([
            'customer_cari_id' => $cari->id,
            'provider_cari_id' => $cari->id,
            'sozlesme_no' => '100X',
            'baslangic_tarihi' => today()->subYear(),
            'bitis_tarihi' => today(),
            'auto_renew' => false,
            'taahhut_tipi' => Subscription::TAAHHUT_MONTHLY_COMMITMENT,
            'faturalama_periyodu' => Subscription::FATURALAMA_MONTHLY,
            'durum' => Subscription::DURUM_ACTIVE,
            'quantity' => 1,
        ]);
        $active = $ended->replicate()->fill([
            'sozlesme_no' => '100X-2',
            'bitis_tarihi' => today()->subDay(),
            'auto_renew' => true,
        ]);
        $active->save();

        foreach ([
            [$ended, PendingBilling::STATUS_INVOICED, 45, null],
            [$ended, PendingBilling::STATUS_INVOICED, null, 15],
            [$ended, PendingBilling::STATUS_PENDING, 800, null],
            [$active, PendingBilling::STATUS_INVOICED, 90, null],
        ] as $index => [$subscription, $status, $difference, $applied]) {
            PendingBilling::create([
                'subscription_id' => $subscription->id,
                'period_start' => today()->subMonths($index + 1)->startOfMonth(),
                'period_end' => today()->subMonths($index + 1)->endOfMonth(),
                'status' => $status,
                'fee_difference_tl' => $difference,
                'applied_fee_difference_tl' => $applied,
            ]);
        }

        $this->actingAs($admin)->get(route('caris.index', ['search' => 'Solo']))
            ->assertOk()
            ->assertSee(route('caris.show', ['cari' => $cari, 'search' => 'Solo']));

        $ledgerParams = [
            'cari_id' => $cari->id,
            'movement_type' => 'satis',
            'statuses' => [PendingBilling::STATUS_INVOICED],
            'fee_balance' => 1,
            'subscription_id' => $ended->id,
            'get_data' => 1,
        ];
        $this->get(route('caris.show', $cari))
            ->assertOk()
            ->assertViewHas('endedTotal', 30.0)
            ->assertSee('90,00 TL')
            ->assertSee('Aktif · Yenileme bekleniyor')
            ->assertSee(route('subscriptions.show', $ended))
            ->assertDontSee('Fark hareketleri')
            ->assertDontSee('Cariyi sil');

        $this->delete(route('caris.destroy', $cari))
            ->assertRedirect(route('caris.show', $cari))
            ->assertSessionHas('error');
        $this->assertModelExists($cari);

        $this->get(route('subscriptions.show', $ended))
            ->assertOk()
            ->assertViewHas('openSalesDifference', 30.0)
            ->assertSee('Açık satış farkı')
            ->assertSee('30,00 TL');

        $this->get(route('admin.reports.cari-ledger', $ledgerParams))
            ->assertOk()
            ->assertViewHas('report', fn (array $report) => $report['rows']->count() === 2
                && $report['rows']->sum('fark_satis_tl') === 30.0);

        $this->getJson(route('admin.reports.cari-ledger.totals', $ledgerParams))
            ->assertOk()
            ->assertJsonPath('fark_satis_tl', 30);
    }

    public function test_admin_can_edit_cari_from_inspection_and_return_to_its_details(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $cari = Cari::create([
            'name' => 'Solo',
            'email' => 'solo@example.com',
            'cari_type' => 'customer',
        ]);
        $parameters = ['cari' => $cari, 'search' => 'Solo'];
        $detailsUrl = route('caris.show', $parameters);
        $editUrl = route('caris.show', $parameters + ['edit' => 1]);
        $updateUrl = route('caris.update', $parameters + ['from_details' => 1]);

        $this->actingAs($admin)->get($detailsUrl)
            ->assertOk()
            ->assertSee('solo@example.com')
            ->assertSee($editUrl)
            ->assertSee('Abonelikler');

        $this->get($editUrl)
            ->assertOk()
            ->assertSee($updateUrl)
            ->assertSee('Abonelikler');

        $this->from($editUrl)->patch($updateUrl, ['name' => ''])
            ->assertRedirect($editUrl)
            ->assertSessionHasErrors('name');

        $this->followingRedirects()->patch($updateUrl, [
            'name' => 'Solo',
            'short_name' => 'Solo TR',
            'email' => 'info@example.com',
            'notifications_enabled' => false,
            'is_vadeli' => false,
            'cari_type' => 'customer',
        ])->assertOk()
            ->assertSee('Cari güncellendi.')
            ->assertSee('Solo TR')
            ->assertSee('info@example.com')
            ->assertSee(route('caris.index', ['search' => 'Solo']));
    }

    public function test_only_an_admin_can_delete_an_unused_cari_from_inspection(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $user = User::factory()->create(['role' => User::ROLE_USER, 'is_active' => true]);
        $cari = Cari::create(['name' => 'Yeni Cari']);
        $parameters = ['cari' => $cari, 'search' => 'Yeni'];
        $deleteUrl = route('caris.destroy', $parameters);

        $this->actingAs($user)->delete($deleteUrl)->assertForbidden();
        $this->assertModelExists($cari);

        $this->actingAs($admin)->get(route('caris.index', ['search' => 'Yeni']))
            ->assertOk()
            ->assertDontSee('Bu cariyi silmek istediğinize emin misiniz?');

        $this->get(route('caris.show', $parameters))
            ->assertOk()
            ->assertSee($deleteUrl)
            ->assertSee('Cariyi sil');

        $this->delete($deleteUrl)->assertRedirect(route('caris.index', ['search' => 'Yeni']));
        $this->assertModelMissing($cari);
    }

    public function test_admin_can_export_cari_ledger_report_as_excel(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.reports.cari-ledger.export'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.ms-excel; charset=UTF-8');
        $response->assertSee('Cari', false);
        $response->assertSee('Genel Dip Toplam');
    }
}

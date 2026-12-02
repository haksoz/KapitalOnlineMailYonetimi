<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductPriceDatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_list_shows_only_the_latest_price_change_date(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $product = Product::create(['name' => 'Test ürünü']);
        $productWithoutHistory = Product::create(['name' => 'Geçmişi olmayan ürün']);

        $this->travelTo(now()->setDate(2026, 11, 24)->setTime(10, 0));
        $product->update(['alis_usd_monthly_commitment' => 10]);

        $this->travelTo(now()->setDate(2026, 11, 25)->setTime(11, 0));
        $product->update(['satis_usd_monthly_commitment' => 20]);

        $this->travelTo(now()->setDate(2026, 11, 26)->setTime(12, 0));
        $product->update(['satis_usd_yearly_commitment' => 120]);

        $this->travelTo(now()->setDate(2026, 11, 27)->setTime(13, 0));
        $product->update(['name' => 'Adı güncellenen ürün']);

        $response = $this->actingAs($user)->get(route('products.index'));

        $response->assertOk()
            ->assertSee('Güncelleme Tarihi')
            ->assertSee('26.11.2026')
            ->assertDontSee('12:00')
            ->assertDontSee('25.11.2026')
            ->assertDontSee('24.11.2026')
            ->assertDontSee('27.11.2026');

        $listedProducts = $response->viewData('products')->getCollection();
        $this->assertNull($listedProducts->find($productWithoutHistory->id)->latest_price_change_at);
    }
}

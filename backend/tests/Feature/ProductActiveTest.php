<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductSku;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductActiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_product_list_excludes_inactive_products()
    {
        $active = Product::factory()->create(['is_active' => true]);
        $inactive = Product::factory()->create(['is_active' => false]);

        $response = $this->getJson('/api/products');

        $response->assertStatus(200);
        $ids = collect($response->json())->pluck('id');

        $this->assertTrue($ids->contains($active->id));
        $this->assertFalse($ids->contains($inactive->id));
    }

    public function test_checkout_rejects_inactive_product()
    {
        $product = Product::factory()->create(['is_active' => false]);
        ProductSku::create([
            'product_id' => $product->id,
            'sku' => 'INACTIVE-SKU',
            'price' => 100000,
            'stock' => 10,
            'variant_ids' => [],
        ]);

        $response = $this->postJson('/api/checkout', [
            'checkout_name' => 'Tester',
            'phone_number' => '08123456789',
            'qobilah' => 'QOBILAH A',
            'payment_method' => 'cash',
            'items' => [
                [
                    'product_id' => $product->id,
                    'variant_ids' => [],
                    'quantity' => 1,
                    'recipient_name' => 'Tester',
                ],
            ],
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString($product->name, $response->json('message'));
        $this->assertDatabaseCount('orders', 0);
        $this->assertEquals(10, ProductSku::first()->stock);
    }

    public function test_admin_cannot_add_inactive_product_to_order()
    {
        Sanctum::actingAs(User::factory()->create());

        $product = Product::factory()->create(['is_active' => false]);
        ProductSku::create([
            'product_id' => $product->id,
            'sku' => 'INACTIVE-SKU',
            'price' => 100000,
            'stock' => 10,
            'variant_ids' => [],
        ]);
        $order = Order::factory()->create();

        $response = $this->postJson("/api/admin/orders/{$order->id}/items", [
            'product_id' => $product->id,
            'variant_ids' => [],
            'quantity' => 1,
            'recipient_name' => 'Tester',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString($product->name, $response->json('message'));
        $this->assertDatabaseCount('order_items', 0);
        $this->assertEquals(10, ProductSku::first()->stock);
    }

    public function test_admin_can_toggle_product_active_status()
    {
        Sanctum::actingAs(User::factory()->create());

        $product = Product::factory()->create(['is_active' => true]);

        $response = $this->putJson("/api/admin/products/{$product->id}", [
            'is_active' => false,
        ]);

        $response->assertStatus(200);
        $this->assertFalse($product->fresh()->is_active);
    }
}

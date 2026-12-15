<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductSku;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\WaMessage;
use App\Models\WaMonitoredGroup;
use App\Models\WaOrderCandidate;
use App\Models\WaSummaryRun;
use App\Services\IntegrationSettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WablasIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        foreach (['manage settings', 'manage orders'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        $this->admin->givePermissionTo(['manage settings', 'manage orders']);
        Sanctum::actingAs($this->admin);
    }

    private function configureIntegration(array $productIds): string
    {
        $settings = app(IntegrationSettingsService::class);
        $settings->update([
            'wablas_enabled' => true,
            'wablas_token' => 'test-token',
            'wablas_secret_key' => 'test-secret',
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_api_key' => 'test-ai-key',
            'ai_model' => 'gemini-2.5-flash',
            'ai_redact_phone' => true,
            'ai_redact_name' => false,
            'ai_timezone' => 'Asia/Jakarta',
            'wablas_monitored_products' => collect($productIds)
                ->map(fn ($id) => ['product_id' => $id, 'aliases' => 'kaos'])
                ->all(),
        ]);

        return $settings->all()['wablas_webhook_secret'];
    }

    public function test_gate_permission_checks_pass_for_admin(): void
    {
        // Middleware `permission:*` checks permissions through the Gate (canAny),
        // not just hasPermissionTo(), so verify the Gate path too.
        $this->assertTrue($this->admin->hasPermissionTo('manage settings'));
        $this->assertTrue($this->admin->can('manage settings'));
        $this->assertTrue($this->admin->can('manage orders'));
    }

    public function test_wablas_connection_test_uses_token_only_and_accepts_unsaved_values(): void
    {
        $product = Product::factory()->create();
        $this->configureIntegration([$product->id]);

        Http::fake([
            'jogja.wablas.com/api/device/info*' => Http::response([
                'status' => true,
                'data' => ['name' => 'Device', 'status' => 'connected'],
            ]),
        ]);

        $response = $this->postJson('/api/admin/integration-settings/test-wablas', [
            'wablas_token' => 'fresh-token',
            'wablas_base_url' => 'https://jogja.wablas.com',
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/device/info')
                && $request['token'] === 'fresh-token';
        });
    }

    public function test_gemini_connection_test_accepts_unsaved_key_and_model(): void
    {
        $product = Product::factory()->create();
        $this->configureIntegration([$product->id]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => '{"ok": true}']]]]],
            ]),
        ]);

        $response = $this->postJson('/api/admin/integration-settings/test-gemini', [
            'ai_api_key' => 'fresh-key',
            'ai_model' => 'gemini-2.0-flash',
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'gemini-2.0-flash:generateContent')
                && $request->hasHeader('x-goog-api-key', 'fresh-key')
                && !str_contains($request->url(), 'fresh-key');
        });
    }

    public function test_settings_endpoint_masks_secrets(): void
    {
        $product = Product::factory()->create();
        $this->configureIntegration([$product->id]);

        $response = $this->getJson('/api/admin/integration-settings');

        $response->assertOk()
            ->assertJsonPath('settings.has_wablas_token', true)
            ->assertJsonPath('settings.has_ai_api_key', true)
            ->assertJsonPath('settings.wablas_token', '')
            ->assertJsonPath('settings.ai_api_key', '');

        $this->assertStringNotContainsString('test-token', $response->getContent());
        $this->assertStringNotContainsString('test-ai-key', $response->getContent());
        $this->assertStringContainsString('/api/webhooks/wablas/', $response->json('webhook_url'));
    }

    public function test_webhook_discovers_group_and_stores_messages_when_active(): void
    {
        $product = Product::factory()->create();
        $secret = $this->configureIntegration([$product->id]);

        $payload = [
            'id' => 'MSG-1',
            'pushName' => 'Budi',
            'isGroup' => true,
            'group' => [
                'sender' => '6281111111111',
                'subject' => 'Grup Pesanan',
                'owner' => '6280000000',
                'desc' => '',
                'participants' => [],
            ],
            'message' => 'Pesan kaos 2 pcs',
            'phone' => '120363000000000001',
            'messageType' => 'text',
            'deviceId' => 'DEV1',
            'sender' => '6280000000',
            'isFromMe' => false,
            'timestamp' => '2026-12-14T03:00:00Z',
        ];

        $this->postJson("/api/webhooks/wablas/{$secret}", $payload)->assertOk();

        $group = WaMonitoredGroup::where('group_id', '120363000000000001')->firstOrFail();
        $this->assertFalse($group->is_active);
        $this->assertSame('Grup Pesanan', $group->name);
        $this->assertDatabaseCount('wa_messages', 0);

        $this->putJson("/api/admin/wablas/groups/{$group->id}", ['is_active' => true])->assertOk();

        $payload['id'] = 'MSG-2';
        $this->postJson("/api/webhooks/wablas/{$secret}", $payload)->assertOk();
        // Duplicate delivery is ignored.
        $this->postJson("/api/webhooks/wablas/{$secret}", $payload)->assertOk();

        $this->assertDatabaseCount('wa_messages', 1);
        $this->assertDatabaseHas('wa_messages', [
            'wablas_message_id' => 'MSG-2',
            'group_name' => 'Grup Pesanan',
            'sender_name' => 'Budi',
        ]);
    }

    public function test_wrong_webhook_secret_returns_404(): void
    {
        $this->postJson('/api/webhooks/wablas/wrong-secret', ['id' => 'X'])->assertNotFound();
    }

    public function test_summarize_redacts_phone_and_rehydrates_candidate(): void
    {
        $product = Product::factory()->create(['base_price' => 50000, 'is_active' => true]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Ukuran L',
            'type' => 'ukuran',
            'price_adjustment' => 10000,
        ]);
        $sku = ProductSku::create([
            'product_id' => $product->id,
            'sku' => 'KAOS-L',
            'price' => 60000,
            'stock' => 10,
            'variant_ids' => [$variant->id],
        ]);

        $secret = $this->configureIntegration([$product->id]);
        $group = WaMonitoredGroup::create([
            'group_id' => 'G1',
            'name' => 'Grup Test',
            'is_active' => true,
        ]);

        $sentAt = Carbon::parse('2026-12-14 10:00:00', 'Asia/Jakarta')->utc();
        WaMessage::create([
            'wablas_message_id' => 'M1',
            'group_id' => 'G1',
            'group_name' => 'Grup Test',
            'sender_phone' => '6281111111111',
            'sender_name' => 'Budi',
            'message_type' => 'text',
            'body' => 'Pesan kaos 2 pcs ukuran L, HP saya 0812-3456-7890, qobilah A',
            'is_from_me' => false,
            'sent_at' => $sentAt,
            'raw_payload' => '{}',
        ]);

        $aiResponse = [
            'orders' => [
                [
                    'checkout_name' => 'Budi',
                    'phone_number' => '[[PHONE_2]]',
                    'qobilah' => 'QOBILAH A',
                    'payment_method' => 'transfer',
                    'format_source' => 'free_form',
                    'confidence' => 0.9,
                    'notes' => 'Test order',
                    'excerpt' => 'Pesan kaos 2 pcs',
                    'source_message_ids' => ['1'],
                    'items' => [
                        [
                            'product_id' => $product->id,
                            'sku' => 'KAOS-L',
                            'matched_name' => $product->name,
                            'variant_ids' => [$variant->id],
                            'recipient_name' => 'Budi',
                            'quantity' => 2,
                            'price_hint' => 60000,
                            'confidence' => 0.95,
                        ],
                    ],
                ],
            ],
            'unmatched_mentions' => [],
        ];

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($aiResponse)]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
            ], 200),
        ]);

        $exitCode = \Illuminate\Support\Facades\Artisan::call('wablas:summarize', [
            '--date' => '2026-12-14',
            '--group' => 'G1',
            '--force' => true,
        ]);
        $this->assertSame(0, $exitCode, \Illuminate\Support\Facades\Artisan::output());

        // Raw phone never sent to Gemini; token was sent instead.
        Http::assertSent(function ($request) {
            $body = $request->body();

            return str_contains($body, '[[PHONE_2]]')
                && !str_contains($body, '0812-3456-7890')
                && !str_contains($body, '081234567890') && !str_contains($body, '6281111111111');
        });

        $candidate = WaOrderCandidate::with('items')->firstOrFail();
        $this->assertSame('0812-3456-7890', $candidate->phone_number);
        $this->assertSame('transfer', $candidate->payment_method);
        $this->assertSame('needs_review', $candidate->status);
        $this->assertCount(1, $candidate->items);
        $this->assertSame($product->id, $candidate->items[0]->product_id);
        $this->assertSame('KAOS-L', $candidate->items[0]->sku);
        $this->assertSame('ready', $candidate->items[0]->resolution_status);

        // Re-running the same group+date reuses the same run and supersedes the old candidate.
        $rerunExit = \Illuminate\Support\Facades\Artisan::call('wablas:summarize', [
            '--date' => '2026-12-14',
            '--group' => 'G1',
            '--force' => true,
        ]);
        $this->assertSame(0, $rerunExit, \Illuminate\Support\Facades\Artisan::output());
        $this->assertSame(1, WaSummaryRun::where('group_id', 'G1')->count());
        $this->assertSame(2, WaOrderCandidate::count());
        $this->assertSame(1, WaOrderCandidate::where('status', 'superseded')->count());

        $visible = $this->getJson('/api/admin/wa-order-candidates')->assertOk()->json('candidates');
        $this->assertCount(1, $visible);
    }

    public function test_summarize_saves_conversation_summary_even_without_orders_or_products(): void
    {
        $this->configureIntegration([]);
        WaMonitoredGroup::create([
            'group_id' => 'G2',
            'name' => 'Grup Umum',
            'is_active' => true,
        ]);

        WaMessage::create([
            'wablas_message_id' => 'M-GEN-1',
            'group_id' => 'G2',
            'group_name' => 'Grup Umum',
            'sender_phone' => '6281111111111',
            'sender_name' => 'Siti',
            'message_type' => 'text',
            'body' => 'Selamat pagi semua, besok acara kumpul jam 8 ya',
            'is_from_me' => false,
            'sent_at' => Carbon::parse('2026-12-14 09:00:00', 'Asia/Jakarta')->utc(),
            'raw_payload' => '{}',
        ]);

        $aiResponse = [
            'summary' => 'Grup membahas jadwal kumpul acara besok pagi.',
            'conversation_summary' => 'Anggota mengingatkan acara kumpul besok jam 8 pagi.',
            'order_summary' => '',
            'topics' => ['acara', 'jadwal'],
            'orders' => [],
        ];

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($aiResponse)]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 80, 'candidatesTokenCount' => 40],
            ], 200),
        ]);

        $exitCode = \Illuminate\Support\Facades\Artisan::call('wablas:summarize', [
            '--date' => '2026-12-14',
            '--group' => 'G2',
            '--force' => true,
        ]);
        $this->assertSame(0, $exitCode, \Illuminate\Support\Facades\Artisan::output());

        // Non-order conversation message is still sent to AI (no keyword prefilter).
        Http::assertSent(function ($request) {
            return str_contains($request->body(), 'besok acara kumpul jam 8');
        });

        $this->assertDatabaseHas('wa_summary_runs', [
            'group_id' => 'G2',
            'status' => 'completed',
            'message_count' => 1,
            'summary' => 'Grup membahas jadwal kumpul acara besok pagi.',
            'conversation_summary' => 'Anggota mengingatkan acara kumpul besok jam 8 pagi.',
        ]);
        $this->assertDatabaseCount('wa_order_candidates', 0);

        $response = $this->getJson('/api/admin/chat-summaries');
        $response->assertOk()
            ->assertJsonPath('runs.0.group_id', 'G2')
            ->assertJsonPath('runs.0.summary', 'Grup membahas jadwal kumpul acara besok pagi.');
    }

    public function test_candidate_items_can_be_split_and_merged(): void
    {
        $product = Product::factory()->create(['is_active' => true]);

        $source = WaOrderCandidate::create([
            'group_id' => 'G-SPLIT',
            'candidate_date' => '2026-12-14',
            'checkout_name' => 'Koordinator',
            'phone_number' => '628123456789',
            'qobilah' => 'QOBILAH A',
            'payment_method' => 'transfer',
            'status' => 'approved',
        ]);
        $itemA = $source->items()->create([
            'product_id' => $product->id,
            'recipient_name' => 'Hikam',
            'quantity' => 1,
        ]);
        $itemB = $source->items()->create([
            'product_id' => $product->id,
            'recipient_name' => 'Sadra',
            'quantity' => 1,
        ]);

        // Split one item into its own candidate.
        $split = $this->postJson("/api/admin/wa-order-candidates/{$source->id}/items/{$itemB->id}/split");
        $split->assertOk();
        $newId = $split->json('candidate.id');
        $this->assertNotSame($source->id, $newId);
        $this->assertDatabaseHas('wa_order_candidates', [
            'id' => $newId,
            'checkout_name' => 'Sadra',
            'status' => 'needs_review',
        ]);
        $this->assertDatabaseHas('wa_order_candidate_items', [
            'id' => $itemB->id,
            'candidate_id' => $newId,
        ]);
        $this->assertSame(1, $source->fresh()->items()->count());
        $this->assertSame('needs_review', $source->fresh()->status);

        // Merge the split candidate back into the source.
        $merge = $this->postJson('/api/admin/wa-order-candidates/merge', [
            'candidate_ids' => [$source->id, $newId],
        ]);
        $merge->assertOk();
        $this->assertSame(2, $source->fresh()->items()->count());
        $this->assertDatabaseHas('wa_order_candidates', [
            'id' => $newId,
            'status' => 'superseded',
        ]);

        // Split all items back into separate candidates.
        $splitAll = $this->postJson("/api/admin/wa-order-candidates/{$source->id}/split-all");
        $splitAll->assertOk();
        $this->assertCount(2, $splitAll->json('candidates'));
        $this->assertDatabaseHas('wa_order_candidates', [
            'id' => $source->id,
            'status' => 'superseded',
        ]);
        $this->assertDatabaseCount('wa_order_candidates', 4);
    }

    public function test_candidate_items_can_be_moved_to_new_or_existing_order(): void
    {
        $product = Product::factory()->create(['is_active' => true]);

        $source = WaOrderCandidate::create([
            'group_id' => 'G-MOVE',
            'candidate_date' => '2026-12-14',
            'checkout_name' => 'Koordinator',
            'payment_method' => 'cash',
            'status' => 'approved',
        ]);
        $itemHikam = $source->items()->create([
            'product_id' => $product->id,
            'recipient_name' => 'Hikam',
            'quantity' => 1,
        ]);
        $itemSadra = $source->items()->create([
            'product_id' => $product->id,
            'recipient_name' => 'Sadra',
            'quantity' => 1,
        ]);
        $itemAnas = $source->items()->create([
            'product_id' => $product->id,
            'recipient_name' => 'Anas',
            'quantity' => 1,
        ]);

        // Move one item into a brand-new order.
        $newOrder = $this->postJson("/api/admin/wa-order-candidates/{$source->id}/move-items", [
            'item_ids' => [$itemSadra->id],
        ]);
        $newOrder->assertOk();
        $newId = $newOrder->json('target.id');
        $this->assertNotSame($source->id, $newId);
        $this->assertDatabaseHas('wa_order_candidates', [
            'id' => $newId,
            'checkout_name' => 'Sadra',
            'status' => 'needs_review',
        ]);
        $this->assertDatabaseHas('wa_order_candidate_items', [
            'id' => $itemSadra->id,
            'candidate_id' => $newId,
        ]);
        $this->assertSame(2, $source->fresh()->items()->count());
        $this->assertSame('needs_review', $source->fresh()->status);

        // Move another item into that existing order.
        $moveToExisting = $this->postJson("/api/admin/wa-order-candidates/{$source->id}/move-items", [
            'item_ids' => [$itemAnas->id],
            'target_candidate_id' => $newId,
        ]);
        $moveToExisting->assertOk();
        $this->assertSame(2, WaOrderCandidate::findOrFail($newId)->items()->count());

        // Moving the last item leaves the source superseded.
        $moveLast = $this->postJson("/api/admin/wa-order-candidates/{$source->id}/move-items", [
            'item_ids' => [$itemHikam->id],
            'target_candidate_id' => $newId,
        ]);
        $moveLast->assertOk();
        $this->assertSame('superseded', $source->fresh()->status);
        $this->assertSame(3, WaOrderCandidate::findOrFail($newId)->items()->count());
        $this->assertSame('needs_review', WaOrderCandidate::findOrFail($newId)->status);
    }

    public function test_summary_candidate_detects_existing_order_and_blocks_duplicate_import(): void
    {
        $product = Product::factory()->create(['is_active' => true]);

        $order = Order::factory()->create([
            'checkout_name' => 'Anas',
            'phone_number' => '081299999999',
            'qobilah' => 'QOBILAH A',
            'payment_method' => 'cash',
            'status' => 'paid',
            'total_amount' => 50000,
            'grand_total' => 50000,
            'created_at' => Carbon::parse('2026-12-14 10:00:00'),
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'recipient_name' => 'Anas',
            'unit_price_at_order' => 50000,
            'quantity' => 1,
        ]);

        $candidate = WaOrderCandidate::create([
            'group_id' => 'G-DUP',
            'candidate_date' => '2026-12-14',
            'checkout_name' => 'Anas',
            'phone_number' => null,
            'qobilah' => 'QOBILAH A',
            'payment_method' => 'cash',
            'status' => 'needs_review',
        ]);
        $candidate->items()->create([
            'product_id' => $product->id,
            'recipient_name' => 'Anas',
            'quantity' => 1,
        ]);

        // Listing refreshes duplicate detection against existing orders (name + item match).
        $list = $this->getJson('/api/admin/wa-order-candidates');
        $list->assertOk();
        $row = collect($list->json('candidates'))->firstWhere('id', $candidate->id);
        $this->assertTrue($row['duplicate_flag']);
        $this->assertSame($order->id, $row['duplicate_of_order_id']);
        $this->assertDatabaseHas('wa_order_candidates', [
            'id' => $candidate->id,
            'duplicate_flag' => 1,
            'duplicate_of_order_id' => $order->id,
        ]);

        // Import is blocked until admin confirms duplicate override.
        $candidate->update(['phone_number' => '081234567890', 'status' => 'approved']);
        $this->postJson("/api/admin/wa-order-candidates/{$candidate->id}/import")
            ->assertStatus(422)
            ->assertJsonPath('requires_confirmation', true);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_candidate_variant_selection_is_validated_like_storefront(): void
    {
        $product = Product::factory()->create(['base_price' => 50000, 'is_active' => true]);
        $variantL = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'L',
            'type' => 'ukuran',
            'price_adjustment' => 0,
        ]);
        $variantXL = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'type' => 'ukuran',
            'price_adjustment' => 10000,
        ]);
        ProductSku::create([
            'product_id' => $product->id,
            'sku' => 'TEST-L',
            'price' => 50000,
            'stock' => 5,
            'variant_ids' => [$variantL->id],
        ]);

        $candidate = WaOrderCandidate::create([
            'group_id' => 'G-VARIANT',
            'candidate_date' => '2026-12-14',
            'checkout_name' => 'Budi',
            'phone_number' => '081234567890',
            'qobilah' => 'QOBILAH A',
            'payment_method' => 'cash',
            'status' => 'needs_review',
        ]);
        $item = $candidate->items()->create([
            'product_id' => $product->id,
            'recipient_name' => 'Budi',
            'quantity' => 1,
        ]);

        // Missing required variant type.
        $this->putJson("/api/admin/wa-order-candidates/{$candidate->id}", [
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'recipient_name' => 'Budi',
                'quantity' => 1,
                'variant_ids' => [],
            ]],
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Silakan pilih varian ukuran'));

        // More than one variant for the same type.
        $this->putJson("/api/admin/wa-order-candidates/{$candidate->id}", [
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'recipient_name' => 'Budi',
                'quantity' => 1,
                'variant_ids' => [$variantL->id, $variantXL->id],
            ]],
        ])->assertStatus(422);

        // Combination without matching SKU is rejected.
        $this->putJson("/api/admin/wa-order-candidates/{$candidate->id}", [
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'recipient_name' => 'Budi',
                'quantity' => 1,
                'variant_ids' => [$variantXL->id],
            ]],
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'tidak tersedia'));

        // Valid combination is saved with its resolved SKU.
        $this->putJson("/api/admin/wa-order-candidates/{$candidate->id}", [
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'recipient_name' => 'Budi',
                'quantity' => 1,
                'variant_ids' => [$variantL->id],
            ]],
        ])->assertOk();
        $this->assertDatabaseHas('wa_order_candidate_items', [
            'id' => $item->id,
            'sku' => 'TEST-L',
            'resolution_status' => 'ready',
        ]);

        // Import also rejects an invalid variant combination.
        $item->update(['variant_ids' => [$variantXL->id], 'sku' => null, 'resolution_status' => 'ready']);
        $candidate->update(['status' => 'approved']);
        $this->postJson("/api/admin/wa-order-candidates/{$candidate->id}/import")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'tidak tersedia'));
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_summary_can_be_deleted_and_imported_candidates_are_kept_without_run(): void
    {
        $order = Order::factory()->create([
            'checkout_name' => 'Existing',
            'phone_number' => '081200000000',
            'qobilah' => 'QOBILAH A',
            'payment_method' => 'cash',
            'status' => 'new',
        ]);

        $run = WaSummaryRun::create([
            'summary_date' => '2026-12-14',
            'group_id' => 'G-DEL',
            'status' => 'completed',
            'trigger' => 'manual',
            'summary' => 'Ringkasan',
            'conversation_summary' => 'Obrolan umum',
            'order_summary' => 'Pesanan',
        ]);

        $nonImported = WaOrderCandidate::create([
            'summary_run_id' => $run->id,
            'group_id' => 'G-DEL',
            'candidate_date' => '2026-12-14',
            'checkout_name' => 'Budi',
            'status' => 'needs_review',
        ]);
        $nonImported->items()->create([
            'recipient_name' => 'Budi',
            'quantity' => 1,
        ]);

        $imported = WaOrderCandidate::create([
            'summary_run_id' => $run->id,
            'group_id' => 'G-DEL',
            'candidate_date' => '2026-12-14',
            'checkout_name' => 'Existing',
            'status' => 'imported',
            'imported_order_id' => $order->id,
        ]);

        // Clear general conversation summary only.
        $this->deleteJson("/api/admin/chat-summaries/{$run->id}/conversation-summary")->assertOk();
        $this->assertDatabaseHas('wa_summary_runs', [
            'id' => $run->id,
            'conversation_summary' => null,
        ]);

        // Delete the whole summary: non-imported candidates removed, imported detached.
        $this->deleteJson("/api/admin/chat-summaries/{$run->id}")->assertOk();
        $this->assertDatabaseMissing('wa_summary_runs', ['id' => $run->id]);
        $this->assertDatabaseMissing('wa_order_candidates', ['id' => $nonImported->id]);
        $this->assertDatabaseHas('wa_order_candidates', [
            'id' => $imported->id,
            'status' => 'imported',
            'summary_run_id' => null,
        ]);

        // Imported candidate cannot be deleted; non-imported can.
        $this->deleteJson("/api/admin/wa-order-candidates/{$imported->id}")->assertStatus(422);

        $deletable = WaOrderCandidate::create([
            'group_id' => 'G-DEL',
            'candidate_date' => '2026-12-14',
            'checkout_name' => 'Hapus Saya',
            'status' => 'needs_review',
        ]);
        $this->deleteJson("/api/admin/wa-order-candidates/{$deletable->id}")->assertOk();
        $this->assertDatabaseMissing('wa_order_candidates', ['id' => $deletable->id]);
    }

    public function test_import_creates_order_and_rollback_restores_stock(): void
    {
        $product = Product::factory()->create(['base_price' => 50000, 'is_active' => true]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'L',
            'type' => 'ukuran',
            'price_adjustment' => 10000,
        ]);
        $sku = ProductSku::create([
            'product_id' => $product->id,
            'sku' => 'KAOS-L',
            'price' => 60000,
            'stock' => 10,
            'variant_ids' => [$variant->id],
        ]);

        $candidate = WaOrderCandidate::create([
            'group_id' => 'G1',
            'candidate_date' => '2026-12-14',
            'checkout_name' => 'Budi',
            'phone_number' => '081234567890',
            'qobilah' => 'QOBILAH A',
            'payment_method' => 'transfer',
            'status' => 'approved',
        ]);
        $candidate->items()->create([
            'product_id' => $product->id,
            'sku' => 'KAOS-L',
            'recipient_name' => 'Budi',
            'quantity' => 2,
            'variant_ids' => [$variant->id],
            'resolution_status' => 'ready',
        ]);

        $response = $this->postJson("/api/admin/wa-order-candidates/{$candidate->id}/import");
        $response->assertOk()
            ->assertJsonPath('message', 'Pesanan berhasil diimport');

        $order = Order::with('items')->firstOrFail();
        $this->assertSame('Budi', $order->checkout_name);
        $this->assertEquals(120000, (float) $order->grand_total);
        $this->assertSame(8, (int) $sku->fresh()->stock);
        $this->assertDatabaseHas('wa_order_candidates', [
            'id' => $candidate->id,
            'status' => 'imported',
            'imported_order_id' => $order->id,
        ]);

        // Import twice is blocked.
        $this->postJson("/api/admin/wa-order-candidates/{$candidate->id}/import")->assertStatus(422);

        $rollback = $this->postJson("/api/admin/wa-order-candidates/{$candidate->id}/rollback");
        $rollback->assertOk();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(10, (int) $sku->fresh()->stock);
        $this->assertDatabaseHas('wa_order_candidates', [
            'id' => $candidate->id,
            'status' => 'rejected',
        ]);
        $this->assertNotNull($candidate->fresh()->rolled_back_at);
    }
}

<?php

namespace App\Services;

use App\Events\NewOrderReceived;
use App\Models\MemberDataPool;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductSku;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\WaOrderCandidate;
use Illuminate\Support\Facades\DB;

class OrderImportService
{
    public function __construct(private OrderEditService $orderEditService)
    {
    }

    public function import(WaOrderCandidate $candidate, User $editor): Order
    {
        $order = DB::transaction(function () use ($candidate, $editor) {
            $candidate = WaOrderCandidate::with('items')
                ->lockForUpdate()
                ->findOrFail($candidate->id);

            if ($candidate->status === 'imported' || $candidate->imported_order_id) {
                throw new \RuntimeException('Kandidat ini sudah pernah diimport.');
            }

            if (in_array($candidate->status, ['rejected', 'duplicate', 'superseded'], true)) {
                throw new \RuntimeException('Status kandidat tidak mengizinkan import.');
            }

            $missing = [];
            if (!$candidate->checkout_name) {
                $missing[] = 'nama pemesan';
            }
            if (!$candidate->phone_number) {
                $missing[] = 'nomor HP';
            }
            if (!$candidate->qobilah) {
                $missing[] = 'qobilah';
            }
            if (!in_array($candidate->payment_method, ['transfer', 'cash'], true)) {
                $missing[] = 'metode pembayaran';
            }
            if ($candidate->items->isEmpty()) {
                $missing[] = 'item pesanan';
            }
            if (!empty($missing)) {
                throw new \RuntimeException('Data belum lengkap: ' . implode(', ', $missing));
            }

            $totalAmount = 0;
            $prepared = [];

            foreach ($candidate->items as $item) {
                if (!$item->product_id) {
                    throw new \RuntimeException('Ada item yang belum dipilihkan produknya.');
                }
                if (!$item->recipient_name) {
                    throw new \RuntimeException('Nama penerima wajib diisi untuk semua item.');
                }
                $quantity = max(1, (int) $item->quantity);

                $product = Product::findOrFail($item->product_id);
                if (!$product->is_active) {
                    throw new \RuntimeException("Produk {$product->name} sedang dinonaktifkan.");
                }

                $variantIds = array_map('intval', $item->variant_ids ?? []);
                sort($variantIds);

                $variants = ProductVariant::whereIn('id', $variantIds)
                    ->where('product_id', $product->id)
                    ->get();

                if ($variants->count() !== count($variantIds)) {
                    throw new \RuntimeException("Varian tidak valid untuk produk {$product->name}.");
                }

                $variantAdjustment = $variants->sum('price_adjustment');
                $unitPrice = (float) $product->base_price + (float) $variantAdjustment;
                $skuCode = null;

                $productSkus = ProductSku::where('product_id', $product->id)
                    ->lockForUpdate()
                    ->get();
                $sku = $productSkus->first(function ($s) use ($variantIds) {
                    $ids = $s->variant_ids ?? [];
                    sort($ids);

                    return $ids == $variantIds;
                });

                if ($sku) {
                    if ((int) $sku->stock < $quantity) {
                        throw new \RuntimeException(
                            "Stock tidak cukup untuk {$product->name} (SKU: {$sku->sku}). Tersedia: {$sku->stock}"
                        );
                    }
                    $sku->decrement('stock', $quantity);
                    $skuCode = $sku->sku;
                    if ($sku->price !== null && (float) $sku->price > 0) {
                        $unitPrice = (float) $sku->price;
                    }
                }

                $totalAmount += $unitPrice * $quantity;
                $prepared[] = [
                    'item' => $item,
                    'product' => $product,
                    'variants' => $variants,
                    'sku_code' => $skuCode,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                ];
            }

            $order = Order::create([
                'checkout_name' => $candidate->checkout_name,
                'phone_number' => $candidate->phone_number,
                'qobilah' => $candidate->qobilah,
                'payment_method' => $candidate->payment_method,
                'status' => 'new',
                'total_amount' => $totalAmount,
                'discount_amount' => 0,
                'grand_total' => $totalAmount,
                'last_edited_by' => $editor->id,
                'last_edited_at' => now(),
            ]);

            foreach ($prepared as $p) {
                $orderItem = $order->items()->create([
                    'product_id' => $p['product']->id,
                    'sku' => $p['sku_code'],
                    'recipient_name' => $p['item']->recipient_name,
                    'unit_price_at_order' => $p['unit_price'],
                    'quantity' => $p['quantity'],
                ]);

                foreach ($p['variants'] as $variant) {
                    $orderItem->variants()->attach($variant->id, [
                        'price_at_order' => $variant->price_adjustment,
                    ]);
                }
            }

            $this->updateMemberPool($candidate->phone_number, $candidate->checkout_name, $candidate->qobilah);

            $processedRecipients = [$candidate->checkout_name];
            foreach ($prepared as $p) {
                $recipientName = $p['item']->recipient_name;
                if (in_array($recipientName, $processedRecipients, true)) {
                    continue;
                }
                $this->updateMemberPool(null, $recipientName, null);
                $processedRecipients[] = $recipientName;
            }

            $candidate->update([
                'status' => 'imported',
                'imported_order_id' => $order->id,
                'import_error' => null,
                'reviewed_by' => $editor->id,
                'reviewed_at' => now(),
            ]);

            return $order->fresh(['items.product', 'items.variants']);
        });

        try {
            broadcast(new NewOrderReceived($order));
        } catch (\Throwable) {
            // Broadcasting failure should not fail an already committed import.
        }

        return $order;
    }

    public function rollback(WaOrderCandidate $candidate, User $editor): void
    {
        DB::transaction(function () use ($candidate, $editor) {
            $candidate = WaOrderCandidate::lockForUpdate()->findOrFail($candidate->id);

            if (!$candidate->imported_order_id) {
                throw new \RuntimeException('Kandidat ini tidak memiliki order hasil import.');
            }

            $order = Order::with('items')->find($candidate->imported_order_id);

            if ($order) {
                if ($order->status !== 'cancelled') {
                    // Reuses existing cancel flow which restores stock and writes edit log.
                    $this->orderEditService->updateInfo($order, ['status' => 'cancelled'], $editor);
                }

                $names = collect([$order->checkout_name])
                    ->merge($order->items->pluck('recipient_name'))
                    ->filter()
                    ->unique()
                    ->values();

                MemberDataPool::whereIn('name', $names)->get()->each(function (MemberDataPool $member) {
                    $member->order_count = max(0, (int) $member->order_count - 1);
                    $member->save();
                });
            }

            $candidate->update([
                'status' => 'rejected',
                'rolled_back_at' => now(),
                'import_error' => 'Import dibatalkan oleh admin',
                'reviewed_by' => $editor->id,
                'reviewed_at' => now(),
            ]);
        });
    }

    private function updateMemberPool(?string $phone, ?string $name, ?string $qobilah): void
    {
        if (!$name) {
            return;
        }

        $member = null;

        if ($phone) {
            $member = MemberDataPool::where('phone_number', $phone)->first();

            if (!$member) {
                $existingByName = MemberDataPool::where('name', $name)->first();
                if ($existingByName && is_null($existingByName->phone_number)) {
                    $member = $existingByName;
                }
            }
        } else {
            $member = MemberDataPool::where('name', $name)->first();
        }

        if (!$member) {
            $member = new MemberDataPool();
            $member->name = $name;
        }

        if ($phone) {
            $member->phone_number = $phone;
        }
        if ($qobilah) {
            $member->qobilah = $qobilah;
        }
        $member->order_count = ($member->order_count ?? 0) + 1;
        $member->save();
    }
}

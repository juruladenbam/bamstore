<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductSku;
use App\Models\WaOrderCandidate;
use App\Models\WaOrderCandidateItem;
use App\Services\OrderImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WaOrderCandidateController extends Controller
{
    public function __construct(private OrderImportService $importService)
    {
    }

    public function index(Request $request)
    {
        $query = WaOrderCandidate::query()
            ->with([
                'items.product.variants',
                'items.product.skus',
                'importedOrder:id,order_number,status,total_amount,grand_total',
                'duplicateOfOrder:id,order_number',
                'duplicateOfCandidate:id,candidate_date,checkout_name',
                'reviewer:id,name',
            ]);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('group_id')) {
            $query->where('group_id', $request->group_id);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('candidate_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('candidate_date', '<=', $request->date_to);
        }
        if ($request->boolean('duplicates_only')) {
            $query->where('duplicate_flag', true);
        }

        $candidates = $query
            ->orderByDesc('candidate_date')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json([
            'candidates' => $candidates,
            'statuses' => WaOrderCandidate::STATUSES,
        ]);
    }

    public function update(Request $request, WaOrderCandidate $candidate)
    {
        if ($candidate->status === 'imported') {
            return response()->json(['message' => 'Kandidat yang sudah diimport tidak dapat diedit.'], 422);
        }

        $validated = $request->validate([
            'checkout_name' => 'nullable|string|max:255',
            'phone_number' => 'nullable|string|max:50',
            'qobilah' => 'nullable|string|max:255',
            'payment_method' => 'nullable|in:transfer,cash',
            'notes' => 'nullable|string',
            'format_source' => 'nullable|string|max:50',
            'items' => 'sometimes|array',
            'items.*.id' => 'nullable|integer',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.sku' => 'nullable|string|max:255',
            'items.*.recipient_name' => 'nullable|string|max:255',
            'items.*.quantity' => 'sometimes|integer|min:1',
            'items.*.variant_ids' => 'nullable|array',
            'items.*.variant_ids.*' => 'exists:product_variants,id',
            'items.*.matched_name' => 'nullable|string|max:255',
        ]);

        try {
            DB::transaction(function () use ($candidate, $validated) {
                $candidate->fill(collect($validated)->except('items')->all());
                $candidate->save();

                foreach ($validated['items'] ?? [] as $itemData) {
                    if (!empty($itemData['id'])) {
                        $item = WaOrderCandidateItem::where('candidate_id', $candidate->id)
                            ->findOrFail($itemData['id']);
                    } else {
                        $item = new WaOrderCandidateItem(['candidate_id' => $candidate->id]);
                    }

                    $productId = $itemData['product_id'] ?? null;
                    $variantIds = array_map('intval', $itemData['variant_ids'] ?? []);
                    $skuCode = $itemData['sku'] ?? null;

                    if (!$productId && $skuCode) {
                        $skuFound = ProductSku::where('sku', $skuCode)->first();
                        if ($skuFound) {
                            $productId = $skuFound->product_id;
                        }
                    }

                    $product = $productId ? Product::with('variants', 'skus')->find($productId) : null;

                    if ($product) {
                        $validVariantIds = $product->variants->pluck('id')->all();
                        $variantIds = array_values(array_filter(
                            $variantIds,
                            fn ($id) => in_array($id, $validVariantIds, true)
                        ));
                        sort($variantIds);

                        $matchedSku = $product->skus->first(function ($s) use ($variantIds) {
                            $ids = $s->variant_ids ?? [];
                            sort($ids);

                            return $ids == $variantIds;
                        });

                        if ($skuCode) {
                            $givenSku = $product->skus->first(
                                fn ($s) => strcasecmp((string) $s->sku, (string) $skuCode) === 0
                            );
                            $skuCode = $givenSku?->sku;
                            if (!$givenSku && $matchedSku) {
                                $skuCode = $matchedSku->sku;
                            }
                        } elseif ($matchedSku) {
                            $skuCode = $matchedSku->sku;
                        }
                    } else {
                        $productId = null;
                        $variantIds = [];
                        $skuCode = null;
                    }

                    $recipient = $itemData['recipient_name'] ?? $item->recipient_name;
                    $quantity = max(1, (int) ($itemData['quantity'] ?? $item->quantity ?? 1));

                    $item->fill([
                        'product_id' => $productId,
                        'sku' => $skuCode,
                        'matched_name' => $itemData['matched_name'] ?? $item->matched_name,
                        'recipient_name' => $recipient,
                        'quantity' => $quantity,
                        'variant_ids' => $variantIds ?: null,
                    ]);

                    $ready = $productId !== null && !empty($recipient) && $quantity >= 1;
                    $item->resolution_status = $ready ? 'ready' : 'needs_review';
                    $item->save();
                }
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['message' => 'Item kandidat tidak ditemukan.'], 422);
        }

        return response()->json([
            'message' => 'Kandidat berhasil diperbarui',
            'candidate' => $candidate->fresh(['items.product.variants', 'items.product.skus']),
        ]);
    }

    public function approve(Request $request, WaOrderCandidate $candidate)
    {
        if ($candidate->status === 'imported') {
            return response()->json(['message' => 'Kandidat sudah diimport.'], 422);
        }

        if ($error = $this->completenessError($candidate)) {
            return response()->json(['message' => $error], 422);
        }

        $candidate->update([
            'status' => 'approved',
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        return response()->json([
            'message' => 'Kandidat disetujui',
            'candidate' => $candidate->fresh(['items.product.variants']),
        ]);
    }

    public function reject(Request $request, WaOrderCandidate $candidate)
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        if ($candidate->status === 'imported') {
            return response()->json(['message' => 'Kandidat sudah diimport. Gunakan rollback import.'], 422);
        }

        $notes = $candidate->notes;
        if (!empty($validated['reason'])) {
            $notes = trim(($notes ? $notes . "\n" : '') . 'Ditolak: ' . $validated['reason']);
        }

        $candidate->update([
            'status' => 'rejected',
            'notes' => $notes,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        return response()->json([
            'message' => 'Kandidat ditolak',
            'candidate' => $candidate->fresh(),
        ]);
    }

    public function markDuplicate(Request $request, WaOrderCandidate $candidate)
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
            'duplicate_of_order_id' => 'nullable|exists:orders,id',
            'duplicate_of_candidate_id' => 'nullable|exists:wa_order_candidates,id',
        ]);

        if ($candidate->status === 'imported') {
            return response()->json(['message' => 'Kandidat sudah diimport. Gunakan rollback import.'], 422);
        }

        $candidate->update([
            'status' => 'duplicate',
            'duplicate_flag' => true,
            'duplicate_reason' => $validated['reason'] ?? $candidate->duplicate_reason ?? 'Ditandai duplikat oleh admin',
            'duplicate_of_order_id' => $validated['duplicate_of_order_id'] ?? $candidate->duplicate_of_order_id,
            'duplicate_of_candidate_id' => $validated['duplicate_of_candidate_id'] ?? $candidate->duplicate_of_candidate_id,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        return response()->json([
            'message' => 'Kandidat ditandai sebagai duplikat',
            'candidate' => $candidate->fresh(),
        ]);
    }

    public function import(Request $request, WaOrderCandidate $candidate)
    {
        try {
            $order = $this->importService->import($candidate, $request->user());
        } catch (\Throwable $e) {
            $candidate->update(['import_error' => $e->getMessage()]);

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Pesanan berhasil diimport',
            'order' => $order,
            'candidate' => $candidate->fresh(['items']),
        ]);
    }

    public function rollback(Request $request, WaOrderCandidate $candidate)
    {
        try {
            $this->importService->rollback($candidate, $request->user());
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Import berhasil dibatalkan, stok dikembalikan',
            'candidate' => $candidate->fresh(['items']),
        ]);
    }

    private function completenessError(WaOrderCandidate $candidate): ?string
    {
        $candidate->loadMissing('items');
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
        foreach ($candidate->items as $index => $item) {
            if (!$item->product_id) {
                $missing[] = 'produk item #' . ($index + 1);
            }
            if (!$item->recipient_name) {
                $missing[] = 'penerima item #' . ($index + 1);
            }
        }

        return empty($missing) ? null : 'Data belum lengkap: ' . implode(', ', $missing);
    }
}

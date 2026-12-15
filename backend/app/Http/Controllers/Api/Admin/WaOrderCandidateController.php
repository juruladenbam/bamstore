<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductSku;
use App\Models\WaOrderCandidate;
use App\Models\WaOrderCandidateItem;
use App\Services\OrderImportService;
use App\Services\ProductVariantValidator;
use App\Services\WaOrderDuplicateDetector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WaOrderCandidateController extends Controller
{
    public function __construct(
        private OrderImportService $importService,
        private ProductVariantValidator $variantValidator,
        private WaOrderDuplicateDetector $duplicateDetector
    ) {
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
        } else {
            $query->where('status', '!=', 'superseded');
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

        foreach ($candidates as $candidate) {
            $detection = $this->duplicateDetector->detect($candidate);
            $candidate->setAttribute('matched_order_number', $detection['order_number']);
            $candidate->setAttribute('duplicate_flag', $detection['duplicate_flag']);
            $candidate->setAttribute('duplicate_reason', $detection['reason']);
            $candidate->setAttribute('duplicate_of_order_id', $detection['order_id']);
            $candidate->setAttribute('duplicate_of_candidate_id', $detection['candidate_id']);
        }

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

                foreach ($validated['items'] ?? [] as $itemIndex => $itemData) {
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
                        try {
                            $resolved = $this->variantValidator->resolve($product, $variantIds);
                        } catch (\RuntimeException $e) {
                            throw new \RuntimeException('Item #' . ($itemIndex + 1) . ': ' . $e->getMessage());
                        }

                        $variantIds = $resolved['variant_ids'];
                        $skuCode = $resolved['sku']?->sku;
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
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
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
        $detection = $this->duplicateDetector->detect($candidate);
        if ($detection['duplicate_flag'] && !$request->boolean('force')) {
            return response()->json([
                'message' => ($detection['reason'] ?: 'Kandidat ini terdeteksi duplikat.') . ' Yakin tetap import?',
                'requires_confirmation' => true,
                'duplicate' => $detection,
            ], 422);
        }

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

    public function merge(Request $request)
    {
        $validated = $request->validate([
            'candidate_ids' => 'required|array|min:2',
            'candidate_ids.*' => 'exists:wa_order_candidates,id',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['candidate_ids'])));
        $candidates = WaOrderCandidate::with('items')->whereIn('id', $ids)->get();

        if ($candidates->count() !== count($ids)) {
            return response()->json(['message' => 'Sebagian kandidat tidak ditemukan.'], 422);
        }

        foreach ($candidates as $candidate) {
            if ($candidate->status === 'imported') {
                return response()->json([
                    'message' => "Kandidat #{$candidate->id} sudah diimport. Batalkan import terlebih dahulu.",
                ], 422);
            }
            if ($candidate->status === 'superseded') {
                return response()->json([
                    'message' => "Kandidat #{$candidate->id} sudah digabung atau digantikan.",
                ], 422);
            }
        }

        $groupIds = $candidates->pluck('group_id')->filter()->unique();
        $dates = $candidates->map(fn ($c) => $c->candidate_date?->toDateString())->filter()->unique();
        if ($groupIds->count() > 1 || $dates->count() > 1) {
            return response()->json([
                'message' => 'Hanya kandidat dari grup dan tanggal yang sama yang bisa digabungkan.',
            ], 422);
        }

        $target = $candidates->sortByDesc(fn ($c) => $c->items->count())->first();

        DB::transaction(function () use ($candidates, $target, $request) {
            foreach ($candidates as $candidate) {
                if ($candidate->id === $target->id) {
                    continue;
                }

                $candidate->items()->update(['candidate_id' => $target->id]);
                $candidate->update([
                    'status' => 'superseded',
                    'ai_notes' => trim(
                        ($candidate->ai_notes ? $candidate->ai_notes . "\n" : '')
                        . 'Digabungkan ke kandidat #' . $target->id
                    ),
                    'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(),
                ]);
            }

            $target->update([
                'status' => 'needs_review',
                'reviewed_by' => null,
                'reviewed_at' => null,
                'import_error' => null,
            ]);
        });

        return response()->json([
            'message' => 'Kandidat berhasil digabungkan menjadi satu pesanan',
            'candidate' => $target->fresh(['items.product.variants', 'items.product.skus']),
        ]);
    }

    public function splitItem(Request $request, WaOrderCandidate $candidate, WaOrderCandidateItem $item)
    {
        if ((int) $item->candidate_id !== (int) $candidate->id) {
            return response()->json(['message' => 'Item bukan milik kandidat ini.'], 422);
        }
        if ($candidate->status === 'imported') {
            return response()->json(['message' => 'Kandidat sudah diimport. Batalkan import terlebih dahulu.'], 422);
        }
        if ($candidate->items()->count() <= 1) {
            return response()->json(['message' => 'Kandidat hanya memiliki satu item, tidak bisa dipisah lagi.'], 422);
        }

        $newCandidate = null;

        try {
            DB::transaction(function () use ($candidate, $item, $request, &$newCandidate) {
                $candidate = WaOrderCandidate::with('items')->lockForUpdate()->findOrFail($candidate->id);
                $item = WaOrderCandidateItem::where('candidate_id', $candidate->id)->findOrFail($item->id);

                if ($candidate->items->count() <= 1) {
                    throw new \RuntimeException('Kandidat hanya memiliki satu item.');
                }

                $newCandidate = $this->createSplitCandidate($candidate, $item, 'Dipisahkan dari kandidat #' . $candidate->id);

                $item->update([
                    'candidate_id' => $newCandidate->id,
                    'recipient_name' => $item->recipient_name ?: $newCandidate->checkout_name,
                ]);

                $candidate->update([
                    'status' => 'needs_review',
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'import_error' => null,
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Item dipisahkan menjadi pesanan baru',
            'candidate' => $newCandidate?->fresh(['items.product.variants', 'items.product.skus']),
            'source' => $candidate->fresh(['items.product.variants', 'items.product.skus']),
        ]);
    }

    public function splitAll(Request $request, WaOrderCandidate $candidate)
    {
        if ($candidate->status === 'imported') {
            return response()->json(['message' => 'Kandidat sudah diimport. Batalkan import terlebih dahulu.'], 422);
        }
        if ($candidate->status === 'superseded') {
            return response()->json(['message' => 'Kandidat sudah digabung atau digantikan.'], 422);
        }
        if ($candidate->items()->count() <= 1) {
            return response()->json(['message' => 'Kandidat hanya memiliki satu item, tidak perlu dipecah.'], 422);
        }

        $created = [];

        DB::transaction(function () use ($candidate, $request, &$created) {
            $candidate = WaOrderCandidate::with('items')->lockForUpdate()->findOrFail($candidate->id);

            foreach ($candidate->items as $item) {
                $new = $this->createSplitCandidate($candidate, $item, 'Dipecah dari kandidat #' . $candidate->id);
                $item->update([
                    'candidate_id' => $new->id,
                    'recipient_name' => $item->recipient_name ?: $new->checkout_name,
                ]);
                $created[] = $new;
            }

            $candidate->update([
                'status' => 'superseded',
                'ai_notes' => trim(
                    ($candidate->ai_notes ? $candidate->ai_notes . "\n" : '')
                    . 'Dipecah menjadi ' . count($created) . ' pesanan terpisah.'
                ),
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
        });

        return response()->json([
            'message' => 'Kandidat dipecah menjadi ' . count($created) . ' pesanan',
            'candidates' => collect($created)->map(
                fn ($candidate) => $candidate->fresh(['items.product.variants', 'items.product.skus'])
            )->values(),
        ]);
    }

    private function createSplitCandidate(
        WaOrderCandidate $source,
        WaOrderCandidateItem $item,
        string $note
    ): WaOrderCandidate {
        $name = $item->recipient_name ?: $source->checkout_name;

        return WaOrderCandidate::create([
            'summary_run_id' => $source->summary_run_id,
            'group_id' => $source->group_id,
            'group_name' => $source->group_name,
            'candidate_date' => $source->candidate_date?->toDateString(),
            'checkout_name' => $name,
            'phone_number' => null,
            'qobilah' => null,
            'payment_method' => $source->payment_method,
            'format_source' => $source->format_source,
            'confidence' => $item->confidence ?? $source->confidence,
            'status' => 'needs_review',
            'notes' => $note,
            'excerpt' => $source->excerpt,
            'source_message_ids' => $source->source_message_ids,
        ]);
    }

    public function moveItems(Request $request, WaOrderCandidate $candidate)
    {
        $validated = $request->validate([
            'item_ids' => 'required|array|min:1',
            'item_ids.*' => 'integer|exists:wa_order_candidate_items,id',
            'target_candidate_id' => 'nullable|integer|exists:wa_order_candidates,id',
            'new_checkout_name' => 'nullable|string|max:255',
        ]);

        if ($candidate->status === 'imported') {
            return response()->json(['message' => 'Kandidat sudah diimport. Batalkan import terlebih dahulu.'], 422);
        }
        if ($candidate->status === 'superseded') {
            return response()->json(['message' => 'Kandidat sudah digabung atau digantikan.'], 422);
        }

        $itemIds = array_values(array_unique(array_map('intval', $validated['item_ids'])));
        $existingItems = WaOrderCandidateItem::where('candidate_id', $candidate->id)
            ->whereIn('id', $itemIds)
            ->get();

        if ($existingItems->count() !== count($itemIds)) {
            return response()->json(['message' => 'Sebagian item tidak ditemukan pada kandidat ini.'], 422);
        }

        $targetId = $validated['target_candidate_id'] ?? null;
        if ($targetId !== null && (int) $targetId === (int) $candidate->id) {
            return response()->json(['message' => 'Target pesanan harus berbeda dari kandidat ini.'], 422);
        }

        $target = null;

        try {
            DB::transaction(function () use (
                $candidate,
                $itemIds,
                $targetId,
                $validated,
                $request,
                &$target
            ) {
                $source = WaOrderCandidate::with('items')->lockForUpdate()->findOrFail($candidate->id);
                $lockedItems = WaOrderCandidateItem::where('candidate_id', $source->id)
                    ->whereIn('id', $itemIds)
                    ->lockForUpdate()
                    ->get();

                if ($lockedItems->count() !== count($itemIds)) {
                    throw new \RuntimeException('Item sudah berubah, muat ulang halaman.');
                }

                if ($targetId !== null) {
                    $target = WaOrderCandidate::lockForUpdate()->findOrFail($targetId);

                    if (in_array($target->status, ['imported', 'superseded'], true)) {
                        throw new \RuntimeException('Pesanan tujuan tidak bisa diubah.');
                    }
                    if ((string) $source->group_id !== (string) $target->group_id) {
                        throw new \RuntimeException('Hanya bisa memindahkan item ke pesanan dari grup yang sama.');
                    }
                    if ($source->candidate_date?->toDateString() !== $target->candidate_date?->toDateString()) {
                        throw new \RuntimeException('Hanya bisa memindahkan item ke pesanan dari tanggal yang sama.');
                    }
                } else {
                    $names = $lockedItems->pluck('recipient_name')
                        ->filter()
                        ->map(fn ($name) => trim((string) $name))
                        ->filter()
                        ->unique();

                    $name = trim((string) ($validated['new_checkout_name'] ?? ''));
                    if ($name === '') {
                        if ($names->count() === 1) {
                            $name = (string) $names->first();
                        } elseif ($names->count() > 1) {
                            $name = 'Pesanan gabungan';
                        } else {
                            $name = $source->checkout_name;
                        }
                    }

                    $target = WaOrderCandidate::create([
                        'summary_run_id' => $source->summary_run_id,
                        'group_id' => $source->group_id,
                        'group_name' => $source->group_name,
                        'candidate_date' => $source->candidate_date?->toDateString(),
                        'checkout_name' => $name,
                        'phone_number' => null,
                        'qobilah' => null,
                        'payment_method' => $source->payment_method,
                        'format_source' => $source->format_source,
                        'confidence' => $lockedItems->max('confidence') ?? $source->confidence,
                        'status' => 'needs_review',
                        'notes' => 'Pesanan baru dari pemindahan item kandidat #' . $source->id,
                        'excerpt' => $source->excerpt,
                        'source_message_ids' => $source->source_message_ids,
                    ]);
                }

                foreach ($lockedItems as $item) {
                    $item->update([
                        'candidate_id' => $target->id,
                        'recipient_name' => $item->recipient_name ?: $target->checkout_name,
                    ]);
                }

                $remaining = $source->items()->count();

                if ($remaining === 0) {
                    $source->update([
                        'status' => 'superseded',
                        'ai_notes' => trim(
                            ($source->ai_notes ? $source->ai_notes . "\n" : '')
                            . 'Semua item dipindahkan ke pesanan #' . $target->id
                        ),
                        'reviewed_by' => $request->user()->id,
                        'reviewed_at' => now(),
                    ]);
                } else {
                    $source->update([
                        'status' => 'needs_review',
                        'reviewed_by' => null,
                        'reviewed_at' => null,
                        'import_error' => null,
                    ]);
                }

                $target->update([
                    'status' => 'needs_review',
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'import_error' => null,
                ]);
            });
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $targetId !== null
                ? 'Item berhasil dipindahkan ke pesanan tujuan'
                : 'Item berhasil dijadikan pesanan baru',
            'target' => $target?->fresh(['items.product.variants', 'items.product.skus']),
            'source' => $candidate->fresh(['items.product.variants', 'items.product.skus']),
        ]);
    }

    public function destroy(WaOrderCandidate $candidate)
    {
        if ($candidate->status === 'imported') {
            return response()->json([
                'message' => 'Kandidat sudah diimport. Batalkan import terlebih dahulu sebelum menghapus.',
            ], 422);
        }

        DB::transaction(function () use ($candidate) {
            $candidate = WaOrderCandidate::lockForUpdate()->findOrFail($candidate->id);
            $candidate->items()->delete();
            $candidate->delete();
        });

        return response()->json(['message' => 'Kandidat pesanan berhasil dihapus']);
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

<?php

namespace App\Services;

use App\Models\MemberDataPool;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductSku;
use App\Models\WaMessage;
use App\Models\WaMonitoredGroup;
use App\Models\WaOrderCandidate;
use App\Models\WaOrderCandidateItem;
use App\Models\WaSummaryRun;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class ChatOrderSummarizer
{
    public const PROMPT_VERSION = 'v1';

    public function __construct(
        private IntegrationSettingsService $settings,
        private WaOrderDuplicateDetector $duplicateDetector
    ) {
    }

    public function summarize(string $groupId, Carbon $date, string $trigger = 'manual', bool $force = false): WaSummaryRun
    {
        $dateString = $date->toDateString();
        $lock = Cache::lock("wablas:summarize:{$groupId}:{$dateString}", 300);

        if (!$lock->get()) {
            throw new \RuntimeException('Ringkasan untuk grup dan tanggal ini sedang diproses.');
        }

        try {
            $settings = $this->settings->all();
            $tz = $settings['ai_timezone'] ?: 'Asia/Jakarta';

            $group = WaMonitoredGroup::where('group_id', $groupId)->first();

            $existingRuns = WaSummaryRun::where('group_id', $groupId)
                ->whereDate('summary_date', $dateString)
                ->orderByDesc('id')
                ->get();

            if (!$force) {
                $existingCompleted = $existingRuns->firstWhere('status', 'completed');
                if ($existingCompleted) {
                    return $existingCompleted;
                }
            }

            $run = $existingRuns->first();

            if ($run) {
                // Consolidate any older duplicate runs into the reused run.
                foreach ($existingRuns->slice(1) as $oldRun) {
                    WaOrderCandidate::where('summary_run_id', $oldRun->id)
                        ->where('status', '!=', 'imported')
                        ->update(['status' => 'superseded']);
                    WaOrderCandidate::where('summary_run_id', $oldRun->id)
                        ->where('status', 'imported')
                        ->update(['summary_run_id' => $run->id]);
                    $oldRun->delete();
                }

                // Old non-imported candidates are replaced by the new extraction.
                WaOrderCandidate::where('summary_run_id', $run->id)
                    ->where('status', '!=', 'imported')
                    ->update(['status' => 'superseded']);

                $run->update([
                    'status' => 'processing',
                    'trigger' => $trigger,
                    'ai_provider' => $settings['ai_provider'] ?: 'gemini',
                    'ai_model' => $settings['ai_model'] ?: 'gemini-3.8-flash',
                    'prompt_version' => self::PROMPT_VERSION,
                    'message_count' => 0,
                    'token_usage' => null,
                    'redaction_map' => null,
                    'summary' => null,
                    'conversation_summary' => null,
                    'order_summary' => null,
                    'topics' => null,
                    'error' => null,
                    'started_at' => now(),
                    'finished_at' => null,
                ]);
            } else {
                $run = WaSummaryRun::create([
                    'summary_date' => $dateString,
                    'group_id' => $groupId,
                    'status' => 'processing',
                    'trigger' => $trigger,
                    'ai_provider' => $settings['ai_provider'] ?: 'gemini',
                    'ai_model' => $settings['ai_model'] ?: 'gemini-3.8-flash',
                    'prompt_version' => self::PROMPT_VERSION,
                    'started_at' => now(),
                ]);
            }

            try {
                return $this->process($run, $group, $date, $tz, $settings);
            } catch (\Throwable $e) {
                Log::error('Wablas summarization failed', [
                    'run_id' => $run->id,
                    'group_id' => $groupId,
                    'date' => $dateString,
                    'error' => $e->getMessage(),
                ]);
                $run->update([
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                    'finished_at' => now(),
                ]);

                return $run->fresh();
            }
        } finally {
            $lock->release();
        }
    }

    private function process(
        WaSummaryRun $run,
        ?WaMonitoredGroup $group,
        Carbon $date,
        string $tz,
        array $settings
    ): WaSummaryRun {
        if (empty($settings['ai_enabled'])) {
            throw new \RuntimeException('Integrasi AI belum diaktifkan');
        }

        $apiKey = trim((string) ($settings['ai_api_key'] ?? ''));
        if ($apiKey === '') {
            throw new \RuntimeException('API key Gemini belum diisi');
        }

        $monitored = $this->resolveMonitoredProducts($group, $settings);

        $start = Carbon::parse($date->toDateString(), $tz)->startOfDay()->utc();
        $end = Carbon::parse($date->toDateString(), $tz)->endOfDay()->utc();

        $messages = WaMessage::query()
            ->where('group_id', $run->group_id)
            ->whereBetween('sent_at', [$start, $end])
            ->orderBy('sent_at')
            ->orderBy('id')
            ->get();

        if ($messages->isEmpty()) {
            $run->update([
                'status' => 'completed',
                'message_count' => 0,
                'finished_at' => now(),
            ]);

            return $run->fresh();
        }

        $products = empty($monitored)
            ? collect()
            : Product::with(['variants', 'skus'])->whereIn('id', $monitored)->get();

        $aliasesByProduct = $this->aliasesByProduct($settings, $group);
        $selectedMessages = $messages;

        $redactPhone = (bool) $settings['ai_redact_phone'];
        $redactName = (bool) $settings['ai_redact_name'];
        $redactQobilah = (bool) $settings['ai_redact_qobilah'];

        $redactor = new PiiRedactor();

        if ($redactQobilah) {
            $qobilahValues = MemberDataPool::query()
                ->whereNotNull('qobilah')
                ->where('qobilah', '!=', '')
                ->distinct()
                ->limit(200)
                ->pluck('qobilah');
            foreach ($qobilahValues as $q) {
                $redactor->registerQobilah($q);
            }
        }

        // First pass: register names/phones so they can be replaced consistently.
        foreach ($selectedMessages as $message) {
            if ($message->is_from_me) {
                continue;
            }
            if ($redactName) {
                $redactor->registerName($message->sender_name);
            }
            if ($redactPhone) {
                $redactor->registerPhone($message->sender_phone);
            }
        }

        // Second pass: build transcript.
        $lines = [];
        foreach ($selectedMessages as $message) {
            $time = $message->sent_at
                ? $message->sent_at->copy()->timezone($tz)->format('Y-m-d H:i')
                : '-';

            if ($message->is_from_me) {
                $name = 'Admin';
                $phone = null;
            } else {
                $name = $message->sender_name ?: 'Peserta';
                if ($redactName) {
                    $name = $redactor->registerName($name) ?? $name;
                }
                $phone = $message->sender_phone;
                if ($redactPhone && $phone) {
                    $phone = $redactor->registerPhone($phone);
                }
            }

            $body = $message->body;
            if ($message->message_type !== 'text' && ($body === null || trim((string) $body) === '')) {
                $body = '[media:' . $message->message_type . ']';
            }
            $body = $redactor->redactBody($body, $redactPhone, $redactName, $redactQobilah) ?? '';

            $senderLabel = $phone ? "{$name} ({$phone})" : $name;
            $lines[] = "[#{$message->id}] [{$time}] {$senderLabel}: {$body}";
        }

        $catalog = $products->map(function (Product $product) use ($aliasesByProduct) {
            return [
                'product_id' => $product->id,
                'name' => $product->name,
                'base_price' => (float) $product->base_price,
                'aliases' => $aliasesByProduct[$product->id] ?? [],
                'variants' => $product->variants->map(fn ($v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                    'type' => $v->type,
                    'price_adjustment' => (float) $v->price_adjustment,
                ])->values()->all(),
                'skus' => $product->skus->map(fn (ProductSku $s) => [
                    'sku' => $s->sku,
                    'price' => $s->price !== null ? (float) $s->price : null,
                    'variant_ids' => $s->variant_ids ?? [],
                ])->values()->all(),
            ];
        })->values()->all();

        $systemPrompt = $this->buildSystemPrompt($settings);
        $client = new GeminiClient($apiKey, $settings['ai_model'] ?: 'gemini-3.8-flash');

        $chunks = $this->chunkTranscriptLines($lines);
        $tokenUsage = [];
        $finalData = [];

        if (count($chunks) === 1) {
            $userPrompt = $this->buildUserPrompt(
                $group,
                $date,
                $tz,
                $chunks[0],
                $catalog
            );
            $result = $client->generateJson($systemPrompt, $userPrompt, self::responseSchema());
            $finalData = $result['data'];
            $tokenUsage = $this->mergeTokenUsage($tokenUsage, $result['usage'] ?? []);
        } else {
            $chunkSummaries = [];
            $ordersFromChunks = [];
            $totalChunks = count($chunks);

            foreach ($chunks as $index => $chunkLines) {
                $userPrompt = $this->buildUserPrompt(
                    $group,
                    $date,
                    $tz,
                    $chunkLines,
                    $catalog,
                    'Bagian ' . ($index + 1) . ' dari ' . $totalChunks
                );
                $result = $client->generateJson($systemPrompt, $userPrompt, self::responseSchema());
                $chunkData = $result['data'];
                $tokenUsage = $this->mergeTokenUsage($tokenUsage, $result['usage'] ?? []);

                foreach ((array) ($chunkData['orders'] ?? []) as $order) {
                    if (is_array($order)) {
                        $ordersFromChunks[] = $order;
                    }
                }

                $chunkSummaries[] = [
                    'summary' => $chunkData['summary'] ?? '',
                    'conversation_summary' => $chunkData['conversation_summary'] ?? '',
                    'order_summary' => $chunkData['order_summary'] ?? '',
                    'topics' => $chunkData['topics'] ?? [],
                ];
            }

            $mergePrompt = "Berikut ringkasan per bagian dari chat grup tanggal {$date->toDateString()}:\n"
                . json_encode($chunkSummaries, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
                . "\n\nGabungkan menjadi satu summary, conversation_summary (obrolan umum non-pesanan), "
                . "order_summary (pembahasan seputar pesanan), dan topics yang unik. Jangan menambah fakta baru.";

            $mergeResult = $client->generateJson(
                'Kamu adalah asisten perangkum percakapan grup WhatsApp berbahasa Indonesia. Kembalikan hanya JSON sesuai skema.',
                $mergePrompt,
                self::summaryOnlySchema()
            );
            $finalData = $mergeResult['data'];
            $finalData['orders'] = $ordersFromChunks;
            $tokenUsage = $this->mergeTokenUsage($tokenUsage, $mergeResult['usage'] ?? []);
        }

        $data = is_array($finalData) ? $finalData : [];
        $rawOrders = is_array($data['orders'] ?? null) ? $data['orders'] : [];

        $allowedProductIds = $products->pluck('id')->all();
        $productsById = $products->keyBy('id');

        foreach ($rawOrders as $rawOrder) {
            if (!is_array($rawOrder)) {
                continue;
            }
            $this->createCandidate($run, $group, $date, $rawOrder, $redactor, $allowedProductIds, $productsById);
        }

        $topics = is_array($data['topics'] ?? null)
            ? array_values(array_filter(array_map(function ($topic) use ($redactor) {
                $text = trim((string) $redactor->rehydrate($topic));

                return $text === '' ? null : $text;
            }, $data['topics'])))
            : [];

        $run->update([
            'status' => 'completed',
            'summary' => $this->nullableString($redactor->rehydrate($data['summary'] ?? null)),
            'conversation_summary' => $this->nullableString($redactor->rehydrate($data['conversation_summary'] ?? null)),
            'order_summary' => $this->nullableString($redactor->rehydrate($data['order_summary'] ?? null)),
            'topics' => $topics,
            'message_count' => $selectedMessages->count(),
            'token_usage' => $tokenUsage ?: null,
            'redaction_map' => Crypt::encryptString(json_encode($redactor->getMap(), JSON_UNESCAPED_UNICODE)),
            'finished_at' => now(),
        ]);

        return $run->fresh(['candidates.items']);
    }

    private function createCandidate(
        WaSummaryRun $run,
        ?WaMonitoredGroup $group,
        Carbon $date,
        array $rawOrder,
        PiiRedactor $redactor,
        array $allowedProductIds,
        $productsById
    ): WaOrderCandidate {
        $data = $redactor->rehydrate($rawOrder);

        $aiNotes = [];
        $phone = $this->nullableString($data['phone_number'] ?? null);
        if ($redactor->containsToken($phone)) {
            $aiNotes[] = 'Nomor HP berisi token tidak dikenal; perlu diisi manual.';
            $phone = null;
        }

        $paymentMethod = $this->nullableString($data['payment_method'] ?? null);
        if ($paymentMethod !== null) {
            $paymentMethod = strtolower($paymentMethod);
            if (!in_array($paymentMethod, ['transfer', 'cash'], true)) {
                $paymentMethod = null;
            }
        }

        $confidence = isset($data['confidence']) && is_numeric($data['confidence'])
            ? max(0, min(1, (float) $data['confidence']))
            : null;

        $checkoutName = $this->nullableString($data['checkout_name'] ?? null);
        if ($redactor->containsToken($checkoutName)) {
            $aiNotes[] = 'Nama berisi token tidak dikenal; perlu diisi manual.';
        }

        $candidate = WaOrderCandidate::create([
            'summary_run_id' => $run->id,
            'group_id' => $run->group_id,
            'group_name' => $group?->name,
            'candidate_date' => $date->toDateString(),
            'checkout_name' => $checkoutName,
            'phone_number' => $phone,
            'qobilah' => $this->nullableString($data['qobilah'] ?? null),
            'payment_method' => $paymentMethod,
            'format_source' => $this->nullableString($data['format_source'] ?? null),
            'confidence' => $confidence,
            'status' => 'needs_review',
            'notes' => $this->nullableString($data['notes'] ?? null),
            'excerpt' => $this->truncate($this->nullableString($data['excerpt'] ?? null), 1000),
            'source_message_ids' => is_array($data['source_message_ids'] ?? null)
                ? array_values(array_map('strval', $data['source_message_ids']))
                : null,
            'ai_notes' => $aiNotes ? implode(' ', $aiNotes) : null,
            'raw_ai_json' => json_encode($rawOrder, JSON_UNESCAPED_UNICODE),
        ]);

        $rawItems = is_array($data['items'] ?? null) ? $data['items'] : [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            $this->createItem($candidate, $rawItem, $allowedProductIds, $productsById, $aiNotes);
        }

        if (empty($rawItems)) {
            $aiNotes[] = 'Tidak ada item terdeteksi.';
        }

        if ($aiNotes) {
            $candidate->update(['ai_notes' => implode(' ', array_unique($aiNotes))]);
        }

        $this->duplicateDetector->detect($candidate);

        return $candidate->fresh('items');
    }

    private function createItem(
        WaOrderCandidate $candidate,
        array $rawItem,
        array $allowedProductIds,
        $productsById,
        array &$aiNotes
    ): void {
        $productId = isset($rawItem['product_id']) && is_numeric($rawItem['product_id'])
            ? (int) $rawItem['product_id']
            : null;
        if ($productId !== null && !in_array($productId, $allowedProductIds, true)) {
            $productId = null;
        }

        $skuCode = $this->nullableString($rawItem['sku'] ?? null);
        $product = $productId ? $productsById->get($productId) : null;

        // If product_id missing, try to resolve from SKU.
        if (!$product && $skuCode) {
            foreach ($productsById as $p) {
                if ($p->skus->contains(fn ($s) => strcasecmp((string) $s->sku, $skuCode) === 0)) {
                    $product = $p;
                    $productId = $p->id;
                    break;
                }
            }
        }

        $variantIds = [];
        if ($product && is_array($rawItem['variant_ids'] ?? null)) {
            $validIds = $product->variants->pluck('id')->all();
            $variantIds = array_values(array_filter(
                array_map('intval', $rawItem['variant_ids']),
                fn ($id) => in_array($id, $validIds, true)
            ));
        }

        // Fallback: resolve variant labels by name.
        if ($product && empty($variantIds) && is_array($rawItem['variant_labels'] ?? null)) {
            foreach ($rawItem['variant_labels'] as $label) {
                $match = $product->variants->first(fn ($v) => strcasecmp((string) $v->name, (string) $label) === 0);
                if ($match) {
                    $variantIds[] = $match->id;
                }
            }
        }

        // Resolve SKU from variants when not given or invalid.
        $sku = null;
        if ($product) {
            $sortedVariants = $variantIds;
            sort($sortedVariants);
            $matchedSku = $product->skus->first(function ($s) use ($sortedVariants) {
                $ids = $s->variant_ids ?? [];
                sort($ids);

                return $ids == $sortedVariants;
            });
            if ($skuCode) {
                $given = $product->skus->first(fn ($s) => strcasecmp((string) $s->sku, $skuCode) === 0);
                if ($given) {
                    $sku = $given;
                } elseif (!$matchedSku) {
                    $skuCode = null;
                }
            }
            if (!$sku && $matchedSku) {
                $sku = $matchedSku;
            }
        }

        $recipient = $this->nullableString($rawItem['recipient_name'] ?? null);
        if ($candidate->checkout_name && !$recipient) {
            $recipient = $candidate->checkout_name;
        }

        $quantity = isset($rawItem['quantity']) && is_numeric($rawItem['quantity'])
            ? max(1, (int) $rawItem['quantity'])
            : 1;

        $ready = $product !== null && $recipient !== null && $quantity >= 1;
        if (!$product) {
            $aiNotes[] = 'Ada item yang belum cocok dengan katalog produk.';
        }

        WaOrderCandidateItem::create([
            'candidate_id' => $candidate->id,
            'product_id' => $product?->id,
            'sku' => $sku?->sku,
            'matched_name' => $this->nullableString($rawItem['matched_name'] ?? null),
            'recipient_name' => $recipient,
            'quantity' => $quantity,
            'price_hint' => isset($rawItem['price_hint']) && is_numeric($rawItem['price_hint'])
                ? (float) $rawItem['price_hint']
                : null,
            'variant_ids' => $variantIds ?: null,
            'variant_labels' => is_array($rawItem['variant_labels'] ?? null)
                ? array_values($rawItem['variant_labels'])
                : null,
            'confidence' => isset($rawItem['confidence']) && is_numeric($rawItem['confidence'])
                ? max(0, min(1, (float) $rawItem['confidence']))
                : null,
            'resolution_status' => $ready ? 'ready' : 'needs_review',
        ]);
    }

    private function detectDuplicates(WaOrderCandidate $candidate): void
    {
        $phone = $candidate->phone_number;
        if (!$phone) {
            return;
        }

        $variants = $this->phoneVariants($phone);
        if (empty($variants)) {
            return;
        }

        $date = $candidate->candidate_date
            ? Carbon::parse($candidate->candidate_date->toDateString())
            : Carbon::now();

        $order = Order::query()
            ->whereIn('phone_number', $variants)
            ->whereBetween('created_at', [
                $date->copy()->subDays(3)->startOfDay(),
                $date->copy()->addDays(3)->endOfDay(),
            ])
            ->latest('id')
            ->first();

        if ($order) {
            $candidate->update([
                'duplicate_flag' => true,
                'duplicate_reason' => 'Nomor HP sama dengan pesanan ' . ($order->order_number ?: '#' . $order->id),
                'duplicate_of_order_id' => $order->id,
                'duplicate_of_candidate_id' => null,
            ]);

            return;
        }

        $other = WaOrderCandidate::query()
            ->where('id', '!=', $candidate->id)
            ->whereIn('phone_number', $variants)
            ->whereNotIn('status', ['rejected', 'superseded'])
            ->whereDate('candidate_date', '>=', $date->copy()->subDays(3)->toDateString())
            ->whereDate('candidate_date', '<=', $date->copy()->addDays(3)->toDateString())
            ->latest('id')
            ->first();

        if ($other) {
            $candidate->update([
                'duplicate_flag' => true,
                'duplicate_reason' => 'Nomor HP sama dengan kandidat #' . $other->id
                    . ($other->candidate_date ? ' (' . $other->candidate_date->toDateString() . ')' : ''),
                'duplicate_of_candidate_id' => $other->id,
                'duplicate_of_order_id' => null,
            ]);
        }
    }

    /** @return array<int,string> */
    private function phoneVariants(string $phone): array
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if ($digits === '') {
            return [];
        }

        $variants = [$phone, $digits];
        if (str_starts_with($digits, '0')) {
            $variants[] = '62' . substr($digits, 1);
        } elseif (str_starts_with($digits, '62')) {
            $variants[] = '0' . substr($digits, 2);
        } elseif (str_starts_with($digits, '8')) {
            $variants[] = '62' . $digits;
            $variants[] = '0' . $digits;
        }

        return array_values(array_unique($variants));
    }

    /** @return array<int,int> */
    private function resolveMonitoredProducts(?WaMonitoredGroup $group, array $settings): array
    {
        if ($group && is_array($group->product_ids) && !empty($group->product_ids)) {
            return array_map('intval', $group->product_ids);
        }

        $items = $settings['wablas_monitored_products'] ?? [];
        $ids = [];
        foreach ((array) $items as $item) {
            if (is_array($item) && isset($item['product_id'])) {
                $ids[] = (int) $item['product_id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array<int,array<int,string>> */
    private function aliasesByProduct(array $settings, ?WaMonitoredGroup $group): array
    {
        $result = [];
        $items = $settings['wablas_monitored_products'] ?? [];

        if ($group && is_array($group->product_ids) && !empty($group->product_ids)) {
            // Group override only selects products; global aliases still apply.
        }

        foreach ((array) $items as $item) {
            if (!is_array($item) || !isset($item['product_id'])) {
                continue;
            }
            $pid = (int) $item['product_id'];
            $aliases = array_filter(array_map('trim', explode(',', (string) ($item['aliases'] ?? ''))));
            if (!empty($aliases)) {
                $result[$pid] = array_values(array_unique($aliases));
            }
        }

        return $result;
    }

    /** @return array<int,string> */
    private function buildKeywords($products, array $aliasesByProduct): array
    {
        $keywords = [];

        foreach ($products as $product) {
            $keywords[] = mb_strtolower($product->name);
            foreach (preg_split('/\s+/', mb_strtolower($product->name)) ?: [] as $word) {
                if (mb_strlen($word) >= 4) {
                    $keywords[] = $word;
                }
            }
            foreach ($aliasesByProduct[$product->id] ?? [] as $alias) {
                $keywords[] = mb_strtolower($alias);
            }
            foreach ($product->skus as $sku) {
                if ($sku->sku) {
                    $keywords[] = mb_strtolower($sku->sku);
                }
            }
            foreach ($product->variants as $variant) {
                if ($variant->name && mb_strlen($variant->name) >= 4) {
                    $keywords[] = mb_strtolower($variant->name);
                }
            }
        }

        return array_values(array_unique(array_filter($keywords)));
    }

    private function selectRelevantMessages($messages, array $keywords)
    {
        if (empty($keywords)) {
            return $messages->count() <= 200 ? $messages : collect();
        }

        $matchedIndexes = [];
        foreach ($messages as $index => $message) {
            $body = mb_strtolower((string) $message->body);
            if ($body === '') {
                continue;
            }
            foreach ($keywords as $keyword) {
                if (str_contains($body, $keyword)) {
                    $matchedIndexes[] = $index;
                    break;
                }
            }
        }

        if (empty($matchedIndexes)) {
            return $messages->count() <= 200 ? $messages : collect();
        }

        $window = 8;
        $selected = [];
        $indexes = array_values($messages->keys()->all());
        foreach ($matchedIndexes as $idx) {
            $start = max(0, $idx - $window);
            $end = min(count($indexes) - 1, $idx + $window);
            for ($i = $start; $i <= $end; $i++) {
                $selected[$i] = true;
            }
        }

        $selectedIndexes = array_keys($selected);
        sort($selectedIndexes);

        $result = [];
        foreach (array_slice($selectedIndexes, 0, 500) as $idx) {
            $result[] = $messages[$indexes[$idx]];
        }

        return collect($result);
    }

    private function buildSystemPrompt(array $settings): string
    {
        $template = trim((string) ($settings['wablas_message_template'] ?? ''));

        $prompt = <<<PROMPT
Kamu adalah asisten perangkum percakapan grup WhatsApp berbahasa Indonesia.

Tugasmu ada dua:
1. MERANGKUM seluruh percakapan pada tanggal tersebut, apa pun topiknya:
   - summary: ringkasan menyeluruh secara singkat.
   - conversation_summary: hal yang dibicarakan di luar pemesanan (info acara, tanya jawab, obrolan umum, dll).
   - order_summary: hal yang berkaitan dengan pemesanan, pembayaran, pengiriman, atau produk.
   - topics: daftar topik singkat.
2. MENGEKSTRAK kandidat pesanan HANYA bila ada niat atau format pemesanan yang jelas, baik dari template resmi maupun ditulis bebas. Jika tidak ada pesanan, kembalikan orders: [] — jangan memaksakan data terstruktur dari obrolan biasa.

Aturan penting:
- Kembalikan HANYA JSON sesuai skema, tanpa penjelasan di luar JSON.
- Produk pesanan HARUS dipilih dari katalog yang diberikan bila tersedia. Gunakan product_id, sku, dan variant_ids yang ada di katalog.
- Jika katalog kosong atau produk tidak cocok, isi product_id = null, sku = null, matched_name dengan nama yang disebut pemesan.
- Harga final dan total akan dihitung sistem; field price_hint hanya perkiraan bila disebut di chat.
- Jangan mengarang data. Jika nama, nomor HP, qobilah, atau jumlah tidak disebut, biarkan null.
- Nomor HP dan nama yang disamarkan muncul sebagai token seperti [[PHONE_1]] atau [[NAME_1]]. Salin token tersebut apa adanya pada field terkait. Jangan membuat token baru.
- Satu pesan bisa berisi beberapa pesanan (misalnya untuk beberapa penerima). Pisahkan menjadi order terpisah bila jelas berbeda, atau beberapa item dalam satu order bila satu pemesan.
- Pesan bisa mengikuti template resmi maupun ditulis bebas oleh anggota (bubble chat biasa). Tangani keduanya.
- Untuk template berupa daftar bernomor/section (misalnya "• Pendek", "• Panjang", "• Kaos Anak"):
  * Setiap baris biasanya berisi NAMA PEMESAN + UKURAN/VARIAN, contoh "Hikam XL" berarti nama Hikam, ukuran XL, quantity 1. Token seperti "2xl", "XXL", "XXXL", "3XL" adalah UKURAN, bukan quantity.
  * Quantity default 1 kecuali disebut eksplisit (misal "2 pcs", "x2", "2 buah").
  * Nama pengirim template yang berisi daftar banyak nama adalah koordinator/reseller, BUKAN pemesan. checkout_name diambil dari nama di tiap baris, bukan nama pengirim.
  * Baris dengan nama pemesan yang sama (tidak peka huruf besar/kecil) digabung menjadi SATU order. Nama berbeda menjadi order terpisah.
  * Dalam satu order, baris dengan produk DAN varian/ukuran yang sama persis digabung menjadi satu item dan quantity-nya dijumlahkan. Ukuran/varian berbeda menjadi item terpisah.
  * phone_number dan qobilah dibiarkan null kecuali disebut eksplisit di pesan.
- Jika pesan jelas ditulis oleh pemesan sendiri (bukan daftar banyak nama), checkout_name boleh memakai nama pengirim; phone_number dan qobilah tetap hanya diisi bila disebut.
- format_source diisi "template" bila jelas mengikuti template, atau "free_form" bila pesan bebas.
- Sertakan source_message_ids berisi id pesan (angka pada tanda [#123]) yang menjadi sumber data.
- payment_method hanya "transfer", "cash", atau null.
- confidence antara 0 dan 1.
PROMPT;

        if ($template !== '') {
            $prompt .= "\n\nTemplate pesan grup yang biasa dipakai:\n" . $template;
        }

        return $prompt;
    }

    private function buildUserPrompt(
        ?WaMonitoredGroup $group,
        Carbon $date,
        string $tz,
        array $lines,
        array $catalog,
        ?string $partLabel = null
    ): string {
        $groupName = $group?->name ?: ($group?->group_id ?: '-');
        $dateString = $date->toDateString();
        $transcript = implode("\n", $lines);
        $catalogJson = json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $partInfo = $partLabel ? "\nBagian: {$partLabel}" : '';

        return "Grup: {$groupName}\nTanggal: {$dateString} (timezone {$tz}){$partInfo}\n\n"
            . "Katalog produk yang dipantau (JSON):\n{$catalogJson}\n\n"
            . "Transkrip chat:\n{$transcript}\n\n"
            . "Rangkum seluruh percakapan di atas (conversation_summary untuk obrolan umum, order_summary untuk pembahasan pesanan, summary ringkasan keseluruhan, topics daftar topik) dan ekstrak pesanan bila ada. Kembalikan JSON sesuai skema.";
    }

    public static function responseSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'summary' => ['type' => 'STRING'],
                'conversation_summary' => ['type' => 'STRING', 'nullable' => true],
                'order_summary' => ['type' => 'STRING', 'nullable' => true],
                'topics' => [
                    'type' => 'ARRAY',
                    'items' => ['type' => 'STRING'],
                ],
                'orders' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'checkout_name' => ['type' => 'STRING', 'nullable' => true],
                            'phone_number' => ['type' => 'STRING', 'nullable' => true],
                            'qobilah' => ['type' => 'STRING', 'nullable' => true],
                            'payment_method' => ['type' => 'STRING', 'nullable' => true],
                            'format_source' => ['type' => 'STRING', 'nullable' => true],
                            'notes' => ['type' => 'STRING', 'nullable' => true],
                            'excerpt' => ['type' => 'STRING', 'nullable' => true],
                            'confidence' => ['type' => 'NUMBER', 'nullable' => true],
                            'source_message_ids' => [
                                'type' => 'ARRAY',
                                'items' => ['type' => 'STRING'],
                            ],
                            'items' => [
                                'type' => 'ARRAY',
                                'items' => [
                                    'type' => 'OBJECT',
                                    'properties' => [
                                        'product_id' => ['type' => 'INTEGER', 'nullable' => true],
                                        'sku' => ['type' => 'STRING', 'nullable' => true],
                                        'matched_name' => ['type' => 'STRING', 'nullable' => true],
                                        'variant_ids' => [
                                            'type' => 'ARRAY',
                                            'items' => ['type' => 'INTEGER'],
                                        ],
                                        'variant_labels' => [
                                            'type' => 'ARRAY',
                                            'items' => ['type' => 'STRING'],
                                        ],
                                        'recipient_name' => ['type' => 'STRING', 'nullable' => true],
                                        'quantity' => ['type' => 'INTEGER'],
                                        'price_hint' => ['type' => 'NUMBER', 'nullable' => true],
                                        'confidence' => ['type' => 'NUMBER', 'nullable' => true],
                                    ],
                                    'required' => ['quantity'],
                                ],
                            ],
                        ],
                        'required' => ['items'],
                    ],
                ],
                'unmatched_mentions' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'text' => ['type' => 'STRING'],
                            'reason' => ['type' => 'STRING'],
                        ],
                    ],
                ],
            ],
            'required' => ['summary', 'orders'],
        ];
    }

    public static function summaryOnlySchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'summary' => ['type' => 'STRING'],
                'conversation_summary' => ['type' => 'STRING', 'nullable' => true],
                'order_summary' => ['type' => 'STRING', 'nullable' => true],
                'topics' => [
                    'type' => 'ARRAY',
                    'items' => ['type' => 'STRING'],
                ],
            ],
            'required' => ['summary'],
        ];
    }

    /**
     * @param array<int,string> $lines
     * @return array<int,array<int,string>>
     */
    private function chunkTranscriptLines(array $lines): array
    {
        $totalChars = array_sum(array_map('mb_strlen', $lines));
        if (count($lines) <= 120 && $totalChars <= 22000) {
            return [$lines];
        }

        $chunks = [];
        $current = [];
        $currentChars = 0;

        foreach ($lines as $line) {
            $len = mb_strlen($line) + 1;
            if (!empty($current) && (count($current) >= 80 || $currentChars + $len > 15000)) {
                $chunks[] = $current;
                $current = [];
                $currentChars = 0;
            }
            $current[] = $line;
            $currentChars += $len;
        }

        if (!empty($current)) {
            $chunks[] = $current;
        }

        return $chunks ?: [[]];
    }

    private function mergeTokenUsage(array $total, array $usage): array
    {
        foreach ($usage as $key => $value) {
            if (is_numeric($value)) {
                $total[$key] = ($total[$key] ?? 0) + $value;
            } else {
                $total[$key] = $value;
            }
        }

        return $total;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string) $value);

        return $str === '' ? null : $str;
    }

    private function truncate(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit) : $value;
    }
}

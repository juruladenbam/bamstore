<?php

namespace App\Services;

use App\Models\Order;
use App\Models\WaOrderCandidate;
use Carbon\Carbon;

class WaOrderDuplicateDetector
{
    /**
     * Detect whether a candidate matches an existing order or another candidate.
     *
     * @return array{duplicate_flag: bool, reason: ?string, order_id: ?int, order_number: ?string, candidate_id: ?int}
     */
    public function detect(WaOrderCandidate $candidate, bool $persist = true): array
    {
        $result = [
            'duplicate_flag' => false,
            'reason' => null,
            'order_id' => null,
            'order_number' => null,
            'candidate_id' => null,
        ];

        if (in_array($candidate->status, ['imported', 'superseded'], true)) {
            return $result;
        }

        $candidate->loadMissing('items');

        $candidateDate = $candidate->candidate_date
            ? Carbon::parse($candidate->candidate_date->toDateString())
            : Carbon::now();
        $start = $candidateDate->copy()->subDays(3)->startOfDay();
        $end = $candidateDate->copy()->addDays(3)->endOfDay();

        $phoneVariants = $this->phoneVariants($candidate->phone_number);
        $nameKey = $this->normalize($candidate->checkout_name);

        // 1) Match existing orders.
        $order = Order::query()
            ->with('items.product:id,name')
            ->where('status', '!=', 'cancelled')
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->first(function (Order $order) use ($phoneVariants, $nameKey, $candidate) {
                $orderPhoneVariants = $this->phoneVariants($order->phone_number);
                if (!empty($phoneVariants) && !empty($orderPhoneVariants)
                    && !empty(array_intersect($phoneVariants, $orderPhoneVariants))) {
                    return true;
                }

                if ($nameKey !== '' && $nameKey === $this->normalize($order->checkout_name)
                    && $this->itemsOverlapWithOrder($candidate, $order)) {
                    return true;
                }

                return false;
            });

        if ($order) {
            $orderLabel = $order->order_number ?: ('#' . $order->id);
            $result = [
                'duplicate_flag' => true,
                'reason' => 'Sudah ada di pesanan ' . $orderLabel . ' (nomor HP/nama/item cocok)',
                'order_id' => $order->id,
                'order_number' => $orderLabel,
                'candidate_id' => null,
            ];
        } else {
            // 2) Match another candidate on the same ±3 day window.
            $other = WaOrderCandidate::query()
                ->with('items')
                ->where('id', '!=', $candidate->id)
                ->whereNotIn('status', ['rejected', 'superseded'])
                ->whereDate('candidate_date', '>=', $start->toDateString())
                ->whereDate('candidate_date', '<=', $end->toDateString())
                ->orderByDesc('id')
                ->limit(300)
                ->get()
                ->first(function (WaOrderCandidate $other) use ($phoneVariants, $nameKey, $candidate) {
                    $otherPhoneVariants = $this->phoneVariants($other->phone_number);
                    if (!empty($phoneVariants) && !empty($otherPhoneVariants)
                        && !empty(array_intersect($phoneVariants, $otherPhoneVariants))) {
                        return true;
                    }

                    if ($nameKey !== '' && $nameKey === $this->normalize($other->checkout_name)
                        && $this->itemsOverlapWithCandidate($candidate, $other)) {
                        return true;
                    }

                    return false;
                });

            if ($other) {
                $result = [
                    'duplicate_flag' => true,
                    'reason' => 'Kemungkinan duplikat dengan kandidat #' . $other->id
                        . ($other->candidate_date ? ' (' . $other->candidate_date->toDateString() . ')' : ''),
                    'order_id' => null,
                    'order_number' => null,
                    'candidate_id' => $other->id,
                ];
            }
        }

        if ($persist) {
            $updates = [
                'duplicate_flag' => $result['duplicate_flag'],
                'duplicate_reason' => $result['reason'],
                'duplicate_of_order_id' => $result['order_id'],
                'duplicate_of_candidate_id' => $result['candidate_id'],
            ];

            $changed = (bool) $candidate->duplicate_flag !== $updates['duplicate_flag']
                || $candidate->duplicate_reason !== $updates['duplicate_reason']
                || (int) ($candidate->duplicate_of_order_id ?? 0) !== (int) ($updates['duplicate_of_order_id'] ?? 0)
                || (int) ($candidate->duplicate_of_candidate_id ?? 0) !== (int) ($updates['duplicate_of_candidate_id'] ?? 0);

            if ($changed) {
                $candidate->forceFill($updates)->save();
            }
        }

        return $result;
    }

    private function itemsOverlapWithOrder(WaOrderCandidate $candidate, Order $order): bool
    {
        $candidateItems = $candidate->items;
        $orderItems = $order->items;

        if ($candidateItems->isEmpty()) {
            return true;
        }

        foreach ($candidateItems as $ci) {
            foreach ($orderItems as $oi) {
                if (!$this->sameProduct($ci, $oi)) {
                    continue;
                }

                $ciName = $this->normalize($ci->recipient_name ?: $candidate->checkout_name);
                $oiName = $this->normalize($oi->recipient_name ?: $order->checkout_name);
                if ($ciName === '' || $oiName === '' || $ciName === $oiName) {
                    return true;
                }
            }
        }

        return false;
    }

    private function itemsOverlapWithCandidate(WaOrderCandidate $candidate, WaOrderCandidate $other): bool
    {
        $candidateItems = $candidate->items;
        $otherItems = $other->items;

        if ($candidateItems->isEmpty() || $otherItems->isEmpty()) {
            return true;
        }

        foreach ($candidateItems as $ci) {
            foreach ($otherItems as $oi) {
                if (!$this->sameProduct($ci, $oi)) {
                    continue;
                }

                $ciName = $this->normalize($ci->recipient_name ?: $candidate->checkout_name);
                $oiName = $this->normalize($oi->recipient_name ?: $other->checkout_name);
                if ($ciName === '' || $oiName === '' || $ciName === $oiName) {
                    return true;
                }
            }
        }

        return false;
    }

    private function sameProduct($candidateItem, $orderItem): bool
    {
        if ($candidateItem->product_id && $orderItem->product_id
            && (int) $candidateItem->product_id === (int) $orderItem->product_id) {
            return true;
        }

        if ($candidateItem->sku && $orderItem->sku
            && strcasecmp((string) $candidateItem->sku, (string) $orderItem->sku) === 0) {
            return true;
        }

        if ($candidateItem->matched_name && $orderItem->product
            && $this->normalize($candidateItem->matched_name) === $this->normalize($orderItem->product->name)) {
            return true;
        }

        return false;
    }

    /** @return array<int,string> */
    private function phoneVariants(?string $phone): array
    {
        if (!$phone) {
            return [];
        }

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

    private function normalize(?string $value): string
    {
        $text = mb_strtolower(trim((string) $value));

        return preg_replace('/\s+/', ' ', $text) ?? $text;
    }
}

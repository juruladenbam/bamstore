<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductSku;
use Illuminate\Support\Collection;

class ProductVariantValidator
{
    /**
     * Validate a variant selection the same way the storefront does:
     * - all variant ids must belong to the product
     * - only one variant per type (e.g. one size, one color)
     * - all variant types must be selected when the product has variants
     * - a matching SKU must exist when the product has variants
     *
     * @param array<int|string> $variantIds
     * @return array{variants: Collection<int, \App\Models\ProductVariant>, sku: ?ProductSku, variant_ids: array<int,int>}
     */
    public function resolve(Product $product, array $variantIds, bool $lockSkus = false): array
    {
        $variantIds = array_values(array_unique(array_map('intval', $variantIds)));
        sort($variantIds);

        $productVariants = $product->relationLoaded('variants')
            ? $product->variants
            : $product->variants()->get();

        $variants = $productVariants->whereIn('id', $variantIds)->values();
        if ($variants->count() !== count($variantIds)) {
            throw new \RuntimeException("Varian tidak valid untuk produk {$product->name}.");
        }

        $types = $productVariants->groupBy(fn ($variant) => $variant->type ?: 'General');
        $selectedByType = $variants->groupBy(fn ($variant) => $variant->type ?: 'General');

        foreach ($selectedByType as $type => $selected) {
            if ($selected->count() > 1) {
                throw new \RuntimeException(
                    "Hanya boleh memilih satu varian untuk tipe {$type} pada produk {$product->name}."
                );
            }
        }

        if ($types->isNotEmpty()) {
            $missing = $types->keys()->filter(fn ($type) => !$selectedByType->has($type))->values();
            if ($missing->isNotEmpty()) {
                throw new \RuntimeException(
                    "Silakan pilih varian {$missing->implode(', ')} untuk produk {$product->name}."
                );
            }
        }

        $skuQuery = ProductSku::where('product_id', $product->id);
        if ($lockSkus) {
            $skuQuery->lockForUpdate();
        }
        $skus = $skuQuery->get();

        $sku = $skus->first(function (ProductSku $candidate) use ($variantIds) {
            $ids = array_map('intval', $candidate->variant_ids ?? []);
            sort($ids);

            return $ids == $variantIds;
        });

        if ($types->isNotEmpty() && !$sku) {
            throw new \RuntimeException(
                "Kombinasi varian yang dipilih tidak tersedia untuk produk {$product->name}."
            );
        }

        return [
            'variants' => $variants,
            'sku' => $sku,
            'variant_ids' => $variantIds,
        ];
    }
}

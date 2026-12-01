<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Tenant\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchaseProductSearchController extends Controller
{
    /**
     * Busca productos estándar e insumos comprables por nombre, SKU o SKU de talla para el negocio activo.
     * Incluye productos y tallas con stock en 0 y excluye estrictamente platos preparados ('dish').
     */
    public function __invoke(Request $request): JsonResponse
    {
        $rawSearch = trim((string) $request->input('q', ''));
        $business = app(TenantManager::class)->get()
            ?? (session('current_business_id') ? Business::find(session('current_business_id')) : null);
        $businessId = $business?->id ?? (int) session('current_business_id');

        $isRestaurant = $business?->isRestaurant() ?? false;
        $isRetail = ! $isRestaurant;

        $exactVariant = null;
        if ($isRetail && $rawSearch !== '' && $businessId > 0) {
            $exactVariant = ProductVariant::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('sku', $rawSearch)
                ->where('is_active', true)
                ->whereHas('product', function ($pq) use ($businessId) {
                    $pq->where('business_id', $businessId)
                        ->where('is_active', true)
                        ->where(function ($pt) {
                            $pt->whereNull('product_type')
                                ->orWhere('product_type', 'standard');
                        });
                })
                ->first();
        }

        $query = Product::where('is_active', true)
            ->where(function ($q) use ($isRestaurant) {
                $q->whereNull('product_type')
                    ->orWhere('product_type', 'standard');

                if ($isRestaurant) {
                    $q->orWhere('product_type', 'raw_material');
                }
            });

        if ($rawSearch !== '') {
            $escaped = addcslashes($rawSearch, '%_\\');

            $query->where(function ($q) use ($escaped, $rawSearch, $isRetail) {
                $q->where('sku', $rawSearch)
                    ->orWhere('name', 'like', "%{$escaped}%")
                    ->orWhere('sku', 'like', "%{$escaped}%");

                if ($isRetail) {
                    $q->orWhereHas('activeVariants', function ($vq) use ($escaped, $rawSearch) {
                        $vq->where('sku', $rawSearch)
                            ->orWhere('sku', 'like', "%{$escaped}%");
                    });
                }
            });
        }

        $products = $query->select([
            'id',
            'business_id',
            'name',
            'sku',
            'product_type',
            'base_unit',
            'stock',
            'initial_stock',
            'cost_price',
            'cost_per_unit',
            'cost_reference_qty',
            'cost_reference_label',
            'sale_price',
            'wholesale_price',
            'wholesale_min_qty',
            'tax_rate',
            'has_variants',
        ])
            ->with(['activeVariants'])
            ->orderBy('name')
            ->limit(25)
            ->get();

        if ($exactVariant) {
            $matchedId = (int) $exactVariant->product_id;
            $products = $products->sortByDesc(fn ($p) => (int) $p->id === $matchedId)->values();
        }

        $payload = $products->map(function (Product $p) use ($business, $isRetail, $exactVariant) {
            $isRaw = $p->isRawMaterial();
            $unitCost = round($p->getBaseUnitCost(), 6);
            $effectiveTaxRate = $p->effectiveTaxRate($business);
            $hasVariants = $isRetail && ! $isRaw && (bool) $p->has_variants;

            $variantsPayload = $hasVariants
                ? $p->activeVariants->map(fn ($v) => [
                    'id' => $v->id,
                    'size_label' => $v->size_label,
                    'sku' => $v->sku,
                    'stock' => (float) $v->stock,
                    'min_stock' => (float) $v->min_stock,
                ])->values()->all()
                : [];

            return [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'product_type' => $p->product_type ?? 'standard',
                'is_raw_material' => $isRaw,
                'base_unit' => $p->base_unit ?? 'unit',
                'unit_abbreviation' => $p->unitAbbreviation(),
                'stock' => (float) ($p->stock ?? 0),
                'cost_price' => (float) ($p->cost_price ?? 0),
                'cost_per_unit' => $unitCost,
                'cost_reference_qty' => (float) ($p->cost_reference_qty ?? 1),
                'cost_reference_label' => $p->cost_reference_label,
                'sale_price' => (float) ($p->sale_price ?? 0),
                'wholesale_price' => ($isRetail && ! $isRaw && $p->hasWholesalePrice()) ? (float) $p->wholesale_price : null,
                'wholesale_min_qty' => ($isRetail && ! $isRaw && $p->hasWholesalePrice() && $p->wholesale_min_qty !== null) ? (float) $p->wholesale_min_qty : null,
                'tax_rate' => $p->tax_rate !== null ? (float) $p->tax_rate : $effectiveTaxRate,
                'effective_tax_rate' => $effectiveTaxRate,
                'has_variants' => $hasVariants,
                'variants' => $variantsPayload,
                'matched_variant_id' => ($exactVariant && (int) $exactVariant->product_id === (int) $p->id) ? $exactVariant->id : null,
                'matched_variant_label' => ($exactVariant && (int) $exactVariant->product_id === (int) $p->id) ? $exactVariant->size_label : null,
                'matched_variant_sku' => ($exactVariant && (int) $exactVariant->product_id === (int) $p->id) ? $exactVariant->sku : null,
            ];
        })->values();

        return response()->json($payload)
            ->header('Cache-Control', 'private, max-age=5');
    }
}

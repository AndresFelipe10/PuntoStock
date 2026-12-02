<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Tenant\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductSearchController extends Controller
{
    /**
     * Search sellable products (standard & dish) by name, SKU or variant SKU for the active tenant.
     * Used by the POS sale, quotation and exchange forms for autocomplete & barcode scanning.
     * Strictly excludes raw materials (raw_material).
     */
    public function __invoke(Request $request): JsonResponse
    {
        $rawSearch = trim((string) $request->input('q', ''));

        $business = app(TenantManager::class)->get()
            ?? (session('current_business_id') ? Business::find(session('current_business_id')) : null);
        $businessId = $business?->id ?? (int) session('current_business_id');
        $isRetail = $business ? $business->isRetail() : true;

        // 1. Coincidencia exacta por SKU de talla/variante (escaneo directo o SKU compartido entre tallas)
        $exactVariants = collect();
        if ($isRetail && $rawSearch !== '' && $businessId > 0) {
            $exactVariants = ProductVariant::withoutGlobalScopes()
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
                ->get();
        }

        // Solo auto-selecciona variante si coincide exactamente 1 sola variante activa.
        // Si varias tallas comparten el mismo SKU (count > 1), se abre el selector en UI.
        $exactVariant = $exactVariants->count() === 1 ? $exactVariants->first() : null;
        $matchedProductIdByVariant = $exactVariants->isNotEmpty()
            ? (int) $exactVariants->first()->product_id
            : null;

        $query = Product::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('product_type')
                  ->orWhere('product_type', '!=', 'raw_material');
            });

        if ($rawSearch !== '') {
            $escaped = addcslashes($rawSearch, '%_\\');

            $query->where(function ($q) use ($escaped, $rawSearch, $isRetail) {
                // Si coincide exactamente con SKU, búsqueda directa indexada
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

        $products = $query->select(['id', 'business_id', 'name', 'sku', 'sale_price', 'wholesale_price', 'wholesale_min_qty', 'tax_rate', 'stock', 'product_type', 'has_variants'])
            ->with(['recipeItems.ingredient', 'activeVariants'])
            ->orderBy('name')
            ->limit(15)
            ->get();

        if ($rawSearch !== '') {
            $products = $products->sortByDesc(function ($p) use ($matchedProductIdByVariant, $rawSearch) {
                return ($matchedProductIdByVariant && (int) $p->id === $matchedProductIdByVariant)
                    || strcasecmp((string) $p->sku, $rawSearch) === 0;
            })->values();
        }

        Product::attachAvailableStock($products);

        $products->each(function ($p) use ($business, $isRetail, $exactVariant, $rawSearch) {
            $insufficient = $p->getInsufficientRecipeIngredients(1);
            $hasVariants = $isRetail && $p->isStandard() && (bool) $p->has_variants;
            $variantsPayload = $hasVariants
                ? $p->activeVariants->map(fn ($v) => [
                    'id' => $v->id,
                    'size_label' => $v->size_label,
                    'sku' => $v->sku,
                    'stock' => (float) $v->stock,
                    'min_stock' => (float) $v->min_stock,
                ])->values()->all()
                : [];

            $isSharedOrParentMatch = $hasVariants && (
                $exactVariant === null
                || ($rawSearch !== '' && strcasecmp((string) $p->sku, $rawSearch) === 0)
            );
            $resolvedMatchedVariant = (! $isSharedOrParentMatch && $exactVariant && (int) $exactVariant->product_id === (int) $p->id)
                ? $exactVariant
                : null;

            $p->append(['price', 'available_stock']);
            $p->setAttribute('price', (float) $p->sale_price);
            $p->setAttribute('wholesale_price', ($isRetail && $p->isStandard() && $p->hasWholesalePrice()) ? (float) $p->wholesale_price : null);
            $p->setAttribute('wholesale_min_qty', ($isRetail && $p->isStandard() && $p->hasWholesalePrice() && $p->wholesale_min_qty !== null) ? (float) $p->wholesale_min_qty : null);
            $p->setAttribute('tax_rate', $p->tax_rate !== null ? (float) $p->tax_rate : null);
            $p->setAttribute('effective_tax_rate', $p->effectiveTaxRate($business));
            $p->setAttribute('available_stock', (float) ($p->available_stock ?? $p->stock));
            $p->setAttribute('is_standard', $p->isStandard());
            $p->setAttribute('has_variants', $hasVariants);
            $p->setAttribute('variants', $variantsPayload);
            $p->setAttribute('matched_variant_id', $resolvedMatchedVariant?->id);
            $p->setAttribute('matched_variant_label', $resolvedMatchedVariant?->size_label);
            $p->setAttribute('matched_variant_sku', $resolvedMatchedVariant?->sku);
            $p->setAttribute('recipe_warning', !empty($insufficient));
            $p->setAttribute('insufficient_ingredients', $insufficient);
            if ($p->isStandard()) {
                $p->stock = $p->available_stock;
            }
            $p->makeHidden(['recipeItems', 'activeVariants']);
        });

        return response()->json($products)
            ->header('Cache-Control', 'private, max-age=5');
    }
}

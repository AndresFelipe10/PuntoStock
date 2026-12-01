<?php

namespace App\AI\Tools;

use App\AI\DTOs\AiQueryResult;
use App\Models\Business;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

class ProductAiTools
{
    /**
     * List products in catalog for specified tenant (read-only).
     */
    public function list(int $businessId, array $filters = []): AiQueryResult
    {
        $query = Product::where('business_id', $businessId)
            ->where('is_active', true)
            ->with(['category', 'activeVariants']);

        if (!empty($filters['search']) && is_string($filters['search'])) {
            $escaped = addcslashes(trim($filters['search']), '%_\\');
            $query->where(function ($q) use ($escaped) {
                $q->where('name', 'like', "%{$escaped}%")
                  ->orWhere('sku', 'like', "%{$escaped}%")
                  ->orWhereHas('activeVariants', function ($vq) use ($escaped) {
                      $vq->where('sku', 'like', "%{$escaped}%")
                         ->orWhere('size_label', 'like', "%{$escaped}%");
                  });
            });
        }

        $totalCount = $query->count();

        if ($totalCount === 0) {
            return new AiQueryResult(
                intent: 'list_products',
                summary: "No se encontraron productos activos con los criterios solicitados.",
                data: []
            );
        }

        $products = (clone $query)->orderBy('name')->limit(15)->get();
        $business = Business::find($businessId);
        $isRetail = $business ? $business->isRetail() : true;

        $data = $products->map(function ($p) use ($isRetail) {
            $row = [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'category' => $p->category ? $p->category->name : 'Sin categoría',
                'stock' => $p->stock,
                'sale_price' => '$' . number_format($p->sale_price, 0, ',', '.'),
            ];

            if ($isRetail && $p->isStandard() && $p->hasWholesalePrice()) {
                $row['wholesale_price'] = '$' . number_format((float) $p->wholesale_price, 0, ',', '.');
                if ($p->wholesale_min_qty !== null) {
                    $row['wholesale_min_qty'] = Product::formatQuantityValue($p->wholesale_min_qty);
                }
            }

            if ($isRetail && $p->isStandard() && $p->has_variants && $p->activeVariants->isNotEmpty()) {
                $row['sizes'] = $p->activeVariants
                    ->map(fn ($v) => "{$v->size_label} ({$v->sku}): " . Product::formatQuantityValue($v->stock))
                    ->implode(', ');
            }

            return $row;
        })->toArray();

        return new AiQueryResult(
            intent: 'list_products',
            summary: "Se encontraron {$totalCount} productos en el catálogo.",
            data: $data,
            meta: ['domain' => 'products', 'count' => $totalCount]
        );
    }

    /**
     * Profitability and unit/percentage margin analysis (read-only).
     */
    public function margins(int $businessId, array $filters = []): AiQueryResult
    {
        $query = Product::where('business_id', $businessId)
            ->where('is_active', true);

        if (!empty($filters['product_type']) && is_string($filters['product_type'])) {
            $query->where('product_type', $filters['product_type']);
        }

        $order = strtolower(trim((string) ($filters['order'] ?? 'asc')));
        $direction = ($order === 'desc') ? 'desc' : 'asc';
        $limit = isset($filters['limit']) ? min(20, max(1, (int) $filters['limit'])) : 5;

        $products = $query
            ->select('id', 'name', 'sku', 'product_type', 'cost_price', 'sale_price', 'wholesale_price', 'wholesale_min_qty')
            ->orderByRaw('(sale_price - cost_price) ' . $direction)
            ->limit($limit)
            ->get();

        if ($products->isEmpty()) {
            return new AiQueryResult(
                intent: 'product_margins',
                summary: "No se encontraron productos activos registrados para calcular márgenes de rentabilidad.",
                data: []
            );
        }

        $business = Business::find($businessId);
        $isRetail = $business ? $business->isRetail() : true;
        $zeroCostCount = $products->filter(fn($p) => (float) ($p->cost_price ?? 0) <= 0)->count();

        $data = $products->map(function ($p) use ($isRetail) {
            $cost = (float) ($p->cost_price ?? 0);
            $price = (float) ($p->sale_price ?? 0);
            $unitMargin = $price - $cost;
            $marginPct = $price > 0 ? round(($unitMargin / $price) * 100, 1) : 0.0;

            $row = [
                'name' => $p->name,
                'sku' => $p->sku,
                'cost' => '$' . number_format($cost, 0, ',', '.'),
                'sale_price' => '$' . number_format($price, 0, ',', '.'),
                'margin_amount' => '$' . number_format($unitMargin, 0, ',', '.'),
                'margin_percent' => number_format($marginPct, 1, ',', '.') . '%',
            ];

            if ($isRetail && $p->isStandard() && $p->hasWholesalePrice()) {
                $wholesale = (float) $p->wholesale_price;
                $wMargin = $wholesale - $cost;
                $wMarginPct = $wholesale > 0 ? round(($wMargin / $wholesale) * 100, 1) : 0.0;
                $row['wholesale_price'] = '$' . number_format($wholesale, 0, ',', '.');
                $row['wholesale_margin_amount'] = '$' . number_format($wMargin, 0, ',', '.');
                $row['wholesale_margin_percent'] = number_format($wMarginPct, 1, ',', '.') . '%';
            }

            return $row;
        })->toArray();

        $typeName = (!empty($filters['product_type']) && $filters['product_type'] === 'dish') ? 'platos' : 'productos';
        $qualifier = ($direction === 'asc') ? 'menor margen de ganancia' : 'mayor margen de ganancia';
        $summary = "Aquí tienes los {$products->count()} {$typeName} con {$qualifier}:";

        if ($zeroCostCount > 0) {
            $summary .= " (Nota: {$zeroCostCount} ítem(s) tienen costo en $0, por lo que su margen unitario equivale al 100% del precio de venta).";
        }

        return new AiQueryResult(
            intent: 'product_margins',
            summary: $summary,
            data: $data,
            meta: [
                'domain' => 'products',
                'count' => $products->count(),
                'direction' => $direction,
                'zero_cost_count' => $zeroCostCount,
            ]
        );
    }

    /**
     * Raw materials cost ranking and unit base cost breakdown (read-only).
     */
    public function rawMaterialCosts(int $businessId, array $filters = []): AiQueryResult
    {
        $order = strtolower(trim((string) ($filters['order'] ?? 'desc')));
        $direction = ($order === 'asc') ? 'asc' : 'desc';
        $limit = isset($filters['limit']) ? min(20, max(1, (int) $filters['limit'])) : 10;

        $rawMaterials = Product::where('business_id', $businessId)
            ->where('product_type', 'raw_material')
            ->where('is_active', true)
            ->get();

        if ($rawMaterials->isEmpty()) {
            return new AiQueryResult(
                intent: 'raw_material_costs',
                summary: "No se encontraron insumos o materias primas activos registrados en el catálogo.",
                data: []
            );
        }

        // Ordenar por costo unitario base (desacoplado del stock)
        $sorted = $direction === 'asc'
            ? $rawMaterials->sortBy(fn($p) => $p->getBaseUnitCost())
            : $rawMaterials->sortByDesc(fn($p) => $p->getBaseUnitCost());

        $limited = $sorted->take($limit);

        $data = $limited->map(function (Product $p) {
            $unitAbbr = $p->unitAbbreviation();
            $baseCost = $p->getBaseUnitCost();
            $purchaseCost = (float) ($p->cost_price ?? 0);

            $purchaseCostStr = '$' . number_format($purchaseCost, 0, ',', '.');
            if ($p->cost_reference_qty !== null && (float) $p->cost_reference_qty > 1) {
                $purchaseCostStr .= ' / ' . Product::formatQuantityValue($p->cost_reference_qty) . ' ' . $unitAbbr;
            } elseif ($p->cost_reference_qty !== null && (float) $p->cost_reference_qty == 1) {
                $purchaseCostStr .= ' / ' . $unitAbbr;
            }

            return [
                'name' => $p->name,
                'sku' => $p->sku,
                'purchase_cost' => $purchaseCostStr,
                'base_unit_cost' => '$' . number_format($baseCost, 2, ',', '.') . ' / ' . $unitAbbr,
                'current_stock' => Product::formatQuantityValue($p->stock) . ' ' . $unitAbbr,
            ];
        })->values()->toArray();

        $top = $limited->first();
        $topBaseCost = number_format($top->getBaseUnitCost(), 2, ',', '.');
        $qualifier = ($direction === 'asc') ? 'más económico' : 'más costoso';

        return new AiQueryResult(
            intent: 'raw_material_costs',
            summary: "El insumo {$qualifier} es '{$top->name}' con un costo unitario base de \${$topBaseCost} por {$top->unitAbbreviation()} (stock actual: " . Product::formatQuantityValue($top->stock) . " {$top->unitAbbreviation()}).",
            data: $data,
            meta: ['domain' => 'inventory', 'type' => 'raw_materials', 'count' => $rawMaterials->count()]
        );
    }

    /**
     * Dishes recipe production cost ranking (read-only).
     */
    public function recipeCosts(int $businessId, array $filters = []): AiQueryResult
    {
        $order = strtolower(trim((string) ($filters['order'] ?? 'desc')));
        $direction = ($order === 'asc') ? 'asc' : 'desc';
        $limit = isset($filters['limit']) ? min(20, max(1, (int) $filters['limit'])) : 10;

        $dishes = Product::where('business_id', $businessId)
            ->where('product_type', 'dish')
            ->where('is_active', true)
            ->with(['recipeItems.ingredient'])
            ->get();

        if ($dishes->isEmpty()) {
            return new AiQueryResult(
                intent: 'recipe_costs',
                summary: "No se encontraron platos activos registrados en el menú o carta.",
                data: []
            );
        }

        $dishesWithCost = $dishes->map(function (Product $p) {
            $recipeCost = $p->calculateRecipeCost();
            $salePrice = (float) ($p->sale_price ?? 0);
            $margin = $salePrice - $recipeCost;
            $marginPct = $salePrice > 0 ? round(($margin / $salePrice) * 100, 1) : 0.0;

            return [
                'product' => $p,
                'recipe_cost_val' => $recipeCost,
                'recipe_cost' => '$' . number_format($recipeCost, 0, ',', '.'),
                'sale_price' => '$' . number_format($salePrice, 0, ',', '.'),
                'margin' => '$' . number_format($margin, 0, ',', '.'),
                'margin_percent' => $marginPct . '%',
            ];
        });

        $sorted = $direction === 'asc'
            ? $dishesWithCost->sortBy('recipe_cost_val')
            : $dishesWithCost->sortByDesc('recipe_cost_val');

        $limited = $sorted->take($limit);

        $data = $limited->map(function ($item) {
            /** @var Product $p */
            $p = $item['product'];
            return [
                'name' => $p->name,
                'sku' => $p->sku,
                'recipe_cost' => $item['recipe_cost'],
                'sale_price' => $item['sale_price'],
                'margin' => $item['margin'],
                'margin_percent' => $item['margin_percent'],
            ];
        })->values()->toArray();

        $top = $limited->first();
        /** @var Product $topDish */
        $topDish = $top['product'];
        $qualifier = ($direction === 'asc') ? 'más económico de producir' : 'más costoso de producir';

        return new AiQueryResult(
            intent: 'recipe_costs',
            summary: "El plato {$qualifier} es '{$topDish->name}' con un costo de receta de {$top['recipe_cost']} (precio de venta: {$top['sale_price']}, margen: {$top['margin_percent']}).",
            data: $data,
            meta: ['domain' => 'recipes', 'count' => $dishes->count()]
        );
    }
}

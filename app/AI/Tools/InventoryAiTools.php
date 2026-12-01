<?php

namespace App\AI\Tools;

use App\AI\DTOs\AiQueryResult;
use App\Models\Product;
use App\Models\ProductVariant;

class InventoryAiTools
{
    /**
     * Get products with low stock (stock <= min_stock and stock > 0) (read-only).
     */
    public function lowStock(int $businessId): AiQueryResult
    {
        $simpleQuery = Product::where('business_id', $businessId)
            ->where('is_active', true)
            ->where('has_variants', false)
            ->whereColumn('stock', '<=', 'min_stock')
            ->where('stock', '>', 0);

        $variantQuery = ProductVariant::where('business_id', $businessId)
            ->where('is_active', true)
            ->whereHas('product', fn ($q) => $q->where('is_active', true)->where('has_variants', true))
            ->whereColumn('stock', '<=', 'min_stock')
            ->where('stock', '>', 0);

        $totalCount = $simpleQuery->count() + $variantQuery->count();

        if ($totalCount === 0) {
            return new AiQueryResult(
                intent: 'low_stock_products',
                summary: "¡Excelente noticia! No tienes productos con bajo stock en este momento.",
                data: []
            );
        }

        $simpleItems = (clone $simpleQuery)
            ->orderBy('stock', 'asc')
            ->limit(10)
            ->get()
            ->map(function ($p) {
                $deficit = round(max(0, (float) $p->min_stock - (float) $p->stock), 3);
                if (fmod($deficit, 1.0) === 0.0) {
                    $deficit = (int) $deficit;
                }

                $unit = $p->unitAbbreviation();
                return [
                    '_sort' => (float) $p->stock,
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'stock' => $p->isRawMaterial() ? Product::formatQuantityValue($p->stock) . ' ' . $unit : $p->stock,
                    'min_stock' => $p->isRawMaterial() ? Product::formatQuantityValue($p->min_stock) . ' ' . $unit : $p->min_stock,
                    'deficit' => $p->isRawMaterial() ? Product::formatQuantityValue($deficit) . ' ' . $unit : $deficit,
                    'unit' => $unit,
                ];
            });

        $variantItems = (clone $variantQuery)
            ->with('product')
            ->orderBy('stock', 'asc')
            ->limit(10)
            ->get()
            ->map(function ($v) {
                $prod = $v->product;
                $deficit = round(max(0, (float) $v->min_stock - (float) $v->stock), 3);
                if (fmod($deficit, 1.0) === 0.0) {
                    $deficit = (int) $deficit;
                }
                $unit = $prod ? $prod->unitAbbreviation() : 'und.';
                return [
                    '_sort' => (float) $v->stock,
                    'name' => ($prod?->name ?? 'Producto') . " (Talla: {$v->size_label})",
                    'size' => $v->size_label,
                    'sku' => $v->sku,
                    'stock' => $v->stock,
                    'min_stock' => $v->min_stock,
                    'deficit' => $deficit,
                    'unit' => $unit,
                ];
            });

        $data = $simpleItems->concat($variantItems)
            ->sortBy('_sort')
            ->take(10)
            ->map(function ($row) {
                unset($row['_sort']);
                return $row;
            })
            ->values()
            ->toArray();

        return new AiQueryResult(
            intent: 'low_stock_products',
            summary: "Tienes {$totalCount} productos con existencias iguales o inferiores a su stock mínimo de seguridad.",
            data: $data,
            meta: ['domain' => 'inventory', 'type' => 'low_stock', 'count' => $totalCount]
        );
    }

    /**
     * Get products that are completely out of stock (stock <= 0) (read-only).
     */
    public function outOfStock(int $businessId): AiQueryResult
    {
        $simpleQuery = Product::where('business_id', $businessId)
            ->where('is_active', true)
            ->where('has_variants', false)
            ->where('stock', '<=', 0);

        $variantQuery = ProductVariant::where('business_id', $businessId)
            ->where('is_active', true)
            ->whereHas('product', fn ($q) => $q->where('is_active', true)->where('has_variants', true))
            ->where('stock', '<=', 0);

        $totalCount = $simpleQuery->count() + $variantQuery->count();

        if ($totalCount === 0) {
            return new AiQueryResult(
                intent: 'out_of_stock_products',
                summary: "No tienes productos agotados actualmente. Todo tu catálogo cuenta con inventario disponible.",
                data: [],
                meta: ['domain' => 'inventory', 'type' => 'out_of_stock', 'count' => 0]
            );
        }

        $simpleItems = (clone $simpleQuery)
            ->orderBy('name', 'asc')
            ->limit(10)
            ->get()
            ->map(function ($p) {
                $unit = $p->unitAbbreviation();
                return [
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'stock' => $p->isRawMaterial() ? '0 ' . $unit : $p->stock,
                    'min_stock' => $p->isRawMaterial() ? Product::formatQuantityValue($p->min_stock) . ' ' . $unit : $p->min_stock,
                    'unit' => $unit,
                ];
            });

        $variantItems = (clone $variantQuery)
            ->with('product')
            ->limit(10)
            ->get()
            ->map(function ($v) {
                $prod = $v->product;
                $unit = $prod ? $prod->unitAbbreviation() : 'und.';
                return [
                    'name' => ($prod?->name ?? 'Producto') . " (Talla: {$v->size_label})",
                    'size' => $v->size_label,
                    'sku' => $v->sku,
                    'stock' => $v->stock,
                    'min_stock' => $v->min_stock,
                    'unit' => $unit,
                ];
            });

        $data = $simpleItems->concat($variantItems)
            ->sortBy('name')
            ->take(10)
            ->values()
            ->toArray();

        return new AiQueryResult(
            intent: 'out_of_stock_products',
            summary: "Atención: Tienes {$totalCount} productos completamente agotados (stock en cero).",
            data: $data,
            meta: ['domain' => 'inventory', 'type' => 'out_of_stock', 'count' => $totalCount]
        );
    }

    /**
     * Get inventory valuation and units summary (read-only).
     */
    public function summary(int $businessId): AiQueryResult
    {
        $products = Product::where('business_id', $businessId)
            ->where('is_active', true)
            ->get();

        $totalUnits = 0.0;
        $totalCost = 0.0;
        $totalRetail = 0.0;

        foreach ($products as $p) {
            $stock = max(0.0, (float) $p->stock);
            $totalUnits += $stock;
            $totalCost += ($stock * (float) $p->cost_price);
            $totalRetail += ($stock * (float) $p->sale_price);
        }

        if (fmod($totalUnits, 1.0) === 0.0) {
            $totalUnits = (int) $totalUnits;
        }

        $potentialProfit = $totalRetail - $totalCost;
        $marginPercent = $totalRetail > 0 ? round(($potentialProfit / $totalRetail) * 100, 1) : 0.0;

        return new AiQueryResult(
            intent: 'inventory_summary',
            summary: "Tu inventario cuenta con {$totalUnits} unidades en total. Está valorizado al costo en $" .
                number_format($totalCost, 0, ',', '.') . " y con un valor comercial proyectado de $" .
                number_format($totalRetail, 0, ',', '.') . " ({$marginPercent}% de margen potencial).",
            data: [
                'total_products' => $products->count(),
                'total_units' => $totalUnits,
                'total_cost_valuation' => '$' . number_format($totalCost, 0, ',', '.'),
                'total_retail_valuation' => '$' . number_format($totalRetail, 0, ',', '.'),
                'potential_profit' => '$' . number_format($potentialProfit, 0, ',', '.'),
                'potential_margin' => $marginPercent . '%',
            ],
            meta: ['domain' => 'inventory', 'type' => 'summary']
        );
    }
}

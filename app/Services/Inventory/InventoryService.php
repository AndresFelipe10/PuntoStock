<?php

namespace App\Services\Inventory;

use App\Exceptions\InsufficientStockException;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    /**
     * Register an inventory movement within a database transaction using pessimistic locking.
     * Enforces deterministic lock order: Product -> ProductVariant (when applicable) and atomic parent stock sync.
     *
     * @throws InsufficientStockException
     * @throws \InvalidArgumentException
     */
    public function registerMovement(
        int|Product $product,
        string $type,
        float|int $quantity,
        ?string $reason = null,
        ?int $userId = null,
        ?int $saleId = null,
        ?int $purchaseId = null,
        ?int $variantId = null
    ): InventoryMovement {
        return DB::transaction(function () use ($product, $type, $quantity, $reason, $userId, $saleId, $purchaseId, $variantId) {
            $productId = $product instanceof Product ? $product->id : $product;

            // Bloqueo pesimista determinista: primero Product, luego ProductVariant
            $lockedProduct = Product::lockForUpdate()->findOrFail($productId);

            if ($lockedProduct->has_variants) {
                if ($variantId === null) {
                    throw new \InvalidArgumentException(
                        "Debe especificar una talla/variante para mover el inventario de {$lockedProduct->name}."
                    );
                }

                $lockedVariant = ProductVariant::withoutGlobalScopes()
                    ->where('business_id', $lockedProduct->business_id)
                    ->where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->findOrFail($variantId);

                $previousStock = (float) $lockedVariant->stock;
                $movementQuantity = round((float) $quantity, 3);

                switch ($type) {
                    case InventoryMovement::TYPE_ENTRY:
                        $newStock = round($previousStock + (float) $quantity, 3);
                        break;

                    case InventoryMovement::TYPE_EXIT:
                        if ($previousStock < (float) $quantity) {
                            throw new InsufficientStockException(
                                availableStock: $previousStock,
                                requestedQuantity: (float) $quantity,
                                productName: "{$lockedProduct->name} (Talla {$lockedVariant->size_label})"
                            );
                        }
                        $newStock = round($previousStock - (float) $quantity, 3);
                        break;

                    case InventoryMovement::TYPE_ADJUSTMENT:
                        $newStock = round((float) $quantity, 3);
                        $movementQuantity = round(abs($newStock - $previousStock), 3);
                        break;

                    default:
                        throw new \InvalidArgumentException("Tipo de movimiento de inventario no válido: {$type}");
                }

                $lockedVariant->update([
                    'stock' => $newStock,
                ]);

                $parentTotal = round(
                    (float) ProductVariant::withoutGlobalScopes()
                        ->where('product_id', $lockedProduct->id)
                        ->sum('stock'),
                    3
                );
                $lockedProduct->update([
                    'stock' => $parentTotal,
                ]);

                return InventoryMovement::create([
                    'business_id' => $lockedProduct->business_id,
                    'product_id' => $lockedProduct->id,
                    'product_variant_id' => $lockedVariant->id,
                    'user_id' => $userId ?? auth()->id(),
                    'sale_id' => $saleId,
                    'purchase_id' => $purchaseId,
                    'type' => $type,
                    'quantity' => $movementQuantity,
                    'previous_stock' => $previousStock,
                    'new_stock' => $newStock,
                    'reason' => $reason,
                    'movement_date' => now(),
                ]);
            }

            if ($variantId !== null) {
                throw new \InvalidArgumentException(
                    "El producto '{$lockedProduct->name}' no maneja tallas/variantes."
                );
            }

            $previousStock = (float) $lockedProduct->stock;

            $movementQuantity = round((float) $quantity, 3);

            switch ($type) {
                case InventoryMovement::TYPE_ENTRY:
                    $newStock = round($previousStock + (float) $quantity, 3);
                    break;

                case InventoryMovement::TYPE_EXIT:
                    if ($previousStock < (float) $quantity) {
                        throw new InsufficientStockException(
                            availableStock: $previousStock,
                            requestedQuantity: (float) $quantity,
                            productName: $lockedProduct->name
                        );
                    }
                    $newStock = round($previousStock - (float) $quantity, 3);
                    break;

                case InventoryMovement::TYPE_ADJUSTMENT:
                    $newStock = round((float) $quantity, 3);
                    $movementQuantity = round(abs($newStock - $previousStock), 3);
                    break;

                default:
                    throw new \InvalidArgumentException("Tipo de movimiento de inventario no válido: {$type}");
            }

            // Actualizar stock del producto
            $lockedProduct->update([
                'stock' => $newStock,
            ]);

            // Registrar movimiento de trazabilidad
            return InventoryMovement::create([
                'business_id' => $lockedProduct->business_id,
                'product_id' => $lockedProduct->id,
                'product_variant_id' => null,
                'user_id' => $userId ?? auth()->id(),
                'sale_id' => $saleId,
                'purchase_id' => $purchaseId,
                'type' => $type,
                'quantity' => $movementQuantity,
                'previous_stock' => $previousStock,
                'new_stock' => $newStock,
                'reason' => $reason,
                'movement_date' => now(),
            ]);
        });
    }

    /**
     * Deduct stock for a product, variant, or its recipe ingredients (BOM / Escandallo).
     *
     * @return array<int, array{product_id: int, quantity: float, product_variant_id?: int|null}> Effectively deducted items and quantities.
     */
    public function deductProductOrRecipeStock(
        Product $product,
        float|int $quantitySold,
        string $reason,
        int $userId,
        ?int $saleId = null,
        ?int $variantId = null
    ): array {
        $quantity = (float) $quantitySold;
        if ($quantity <= 0) {
            return [];
        }

        // Si el producto tiene receta vinculada, se descuentan sus ingredientes
        if ($product->hasRecipe()) {
            $deductedItems = [];
            $recipeItems = $product->recipeItems()->with('ingredient')->get();
            foreach ($recipeItems as $recipeItem) {
                $ingredient = $recipeItem->ingredient;
                if (! $ingredient) {
                    continue;
                }

                $deductQty = round((float) $recipeItem->quantity * $quantity, 3);
                if ($deductQty <= 0) {
                    continue;
                }

                $availStock = (float) $ingredient->fresh()->stock;

                if ($availStock >= $deductQty) {
                    $itemReason = "Consumo por receta ({$product->name} x" . round($quantity, 3) . "): {$reason}";
                    $this->registerMovement(
                        $ingredient,
                        InventoryMovement::TYPE_EXIT,
                        $deductQty,
                        $itemReason,
                        $userId,
                        $saleId
                    );
                    $deductedItems[] = [
                        'product_id' => $ingredient->id,
                        'quantity' => $deductQty,
                    ];
                } else {
                    // Liquidación no bloqueante para insumos de cocina: no abortamos el cobro de la mesa
                    if ($availStock > 0) {
                        $itemReason = "Consumo por receta ({$product->name} x" . round($quantity, 3) . "): Ajustado a stock disponible (" . round($availStock, 3) . " de " . round($deductQty, 3) . " requeridos por falta de registro de compra) - {$reason}";
                        $this->registerMovement(
                            $ingredient,
                            InventoryMovement::TYPE_EXIT,
                            $availStock,
                            $itemReason,
                            $userId,
                            $saleId
                        );
                        $deductedItems[] = [
                            'product_id' => $ingredient->id,
                            'quantity' => $availStock,
                        ];
                    }
                    // Si el stock ya es <= 0, no se deduce físicamente para evitar stock negativo,
                    // permitiendo que la comanda se facture, la mesa se libere y el cliente pague.
                }
            }

            return $deductedItems;
        }

        // Si no tiene receta pero es producto estándar o materia prima, se descuenta directamente
        if ($product->isStandard() || $product->isRawMaterial()) {
            $this->registerMovement(
                $product,
                InventoryMovement::TYPE_EXIT,
                $quantity,
                $reason,
                $userId,
                $saleId,
                null,
                $variantId
            );

            $deductedEntry = [
                'product_id' => $product->id,
                'quantity' => $quantity,
            ];
            if ($variantId !== null) {
                $deductedEntry['product_variant_id'] = $variantId;
            }

            return [$deductedEntry];
        }

        // Si es un plato sin receta (dish), no tiene existencias físicas y se procesa limpiamente sin deducir
        return [];
    }

    /**
     * Restore stock for a product, variant, or its recipe ingredients upon cancellation or removal.
     */
    public function restoreProductOrRecipeStock(
        Product $product,
        float|int $quantityToRestore,
        string $reason,
        int $userId,
        ?int $saleId = null,
        ?int $variantId = null
    ): void {
        $quantity = (float) $quantityToRestore;
        if ($quantity <= 0) {
            return;
        }

        if ($product->hasRecipe()) {
            $recipeItems = $product->recipeItems()->with('ingredient')->get();
            foreach ($recipeItems as $recipeItem) {
                $ingredient = $recipeItem->ingredient;
                if (!$ingredient) {
                    continue;
                }

                $restoreQty = round((float) $recipeItem->quantity * $quantity, 3);
                if ($restoreQty > 0) {
                    $itemReason = "Reintegro por receta ({$product->name} x" . round($quantity, 3) . "): {$reason}";
                    $this->registerMovement(
                        $ingredient,
                        InventoryMovement::TYPE_ENTRY,
                        $restoreQty,
                        $itemReason,
                        $userId,
                        $saleId
                    );
                }
            }
            return;
        }

        // Si no tiene receta pero es producto estándar o materia prima
        if ($product->isStandard() || $product->isRawMaterial()) {
            $this->registerMovement(
                $product,
                InventoryMovement::TYPE_ENTRY,
                $quantity,
                $reason,
                $userId,
                $saleId,
                null,
                $variantId
            );
        }
    }
}

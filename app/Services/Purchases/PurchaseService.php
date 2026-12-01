<?php

namespace App\Services\Purchases;

use App\Exceptions\Purchases\InvalidPurchaseException;
use App\Models\Business;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\PurchasePaymentLine;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\InventoryService;
use App\Services\Tenant\TenantManager;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PurchaseService
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    /**
     * Genera el consecutivo secuencial de compra por negocio bajo bloqueo pesimista.
     * Formato: COM-YYYYMM-XXXX (ej. COM-202611-0001).
     */
    public function generatePurchaseNumber(int $businessId): string
    {
        $prefix = 'COM-' . now('America/Bogota')->format('Ym') . '-';

        $lastPurchase = Purchase::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('purchase_number', 'like', $prefix . '%')
            ->orderByRaw('LENGTH(purchase_number) DESC, purchase_number DESC')
            ->lockForUpdate()
            ->first();

        if ($lastPurchase && preg_match('/-(\d+)$/', $lastPurchase->purchase_number, $matches)) {
            $nextNumber = ((int) $matches[1]) + 1;
        } else {
            $nextNumber = 1;
        }

        return $prefix . str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Genera el consecutivo secuencial de comprobante de pago a proveedor por negocio.
     * Formato: PAG-YYYYMM-XXXX (ej. PAG-202611-0001).
     */
    public function generatePaymentReceiptNumber(int $businessId): string
    {
        $prefix = 'PAG-' . now('America/Bogota')->format('Ym') . '-';

        $lastPayment = PurchasePayment::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('receipt_number', 'like', $prefix . '%')
            ->orderByRaw('LENGTH(receipt_number) DESC, receipt_number DESC')
            ->lockForUpdate()
            ->first();

        if ($lastPayment && preg_match('/-(\d+)$/', $lastPayment->receipt_number, $matches)) {
            $nextNumber = ((int) $matches[1]) + 1;
        } else {
            $nextNumber = 1;
        }

        return $prefix . str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Registra una factura de compra a proveedor de forma atómica:
     * ingresa existencias al Kardex, actualiza costos/precios y genera el pago inicial si aplica.
     *
     * @throws InvalidPurchaseException
     */
    public function createPurchase(array $data, User $user, ?Business $business = null): Purchase
    {
        return DB::transaction(function () use ($data, $user, $business) {
            $tenantId = $business?->id ?? app(TenantManager::class)->id() ?? $user->business_id;
            $resolvedBusiness = $business ?? Business::withoutGlobalScopes()->find($tenantId);
            $isRestaurant = $resolvedBusiness?->isRestaurant() ?? false;

            $supplier = Supplier::withoutGlobalScopes()
                ->where('business_id', $tenantId)
                ->lockForUpdate()
                ->find($data['supplier_id'] ?? 0);

            if (! $supplier) {
                throw new InvalidPurchaseException('El proveedor seleccionado no pertenece a este negocio.');
            }

            $supplierInvoiceNumber = isset($data['supplier_invoice_number']) && trim((string) $data['supplier_invoice_number']) !== ''
                ? mb_substr(strip_tags(trim((string) $data['supplier_invoice_number'])), 0, 60)
                : null;

            if ($supplierInvoiceNumber !== null) {
                $duplicateExists = Purchase::withoutGlobalScopes()
                    ->where('business_id', $tenantId)
                    ->where('supplier_id', $supplier->id)
                    ->where('status', 'completed')
                    ->whereRaw('LOWER(TRIM(supplier_invoice_number)) = ?', [mb_strtolower($supplierInvoiceNumber)])
                    ->exists();

                if ($duplicateExists) {
                    throw new InvalidPurchaseException(
                        "Ya existe una compra activa registrada para este proveedor con la factura N° {$supplierInvoiceNumber}."
                    );
                }
            }

            $costUpdateMode = (string) ($data['cost_update_mode'] ?? 'weighted_average');
            if (! in_array($costUpdateMode, ['weighted_average', 'last_cost', 'keep_current'], true)) {
                throw new InvalidPurchaseException('La política de actualización de costos seleccionada no es válida.');
            }

            $isCredit = filter_var($data['is_credit'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $purchaseDate = ! empty($data['purchase_date'])
                ? Carbon::parse($data['purchase_date'], 'America/Bogota')
                : now('America/Bogota');
            $dueDate = ($isCredit && ! empty($data['due_date']))
                ? Carbon::parse($data['due_date'], 'America/Bogota')->toDateString()
                : null;

            $rawItems = $data['items'] ?? [];
            if (! is_array($rawItems) || count($rawItems) === 0) {
                throw new InvalidPurchaseException('La factura de compra debe contener al menos un producto o insumo.');
            }

            $preparedItems = [];
            $subtotal = 0.0;
            $taxIva = 0.0;
            $total = 0.0;

            [$lockedProducts, $lockedVariants] = ProductVariant::loadTransactionMaps(
                $rawItems,
                $tenantId,
                lockForUpdate: true
            );

            foreach ($rawItems as $rawItem) {
                $productId = (int) ($rawItem['product_id'] ?? 0);
                $lockedProduct = $lockedProducts->get($productId);

                if (! $lockedProduct) {
                    throw new InvalidPurchaseException('Uno de los productos seleccionados no existe en este negocio.');
                }

                if ($lockedProduct->isDish()) {
                    throw new InvalidPurchaseException(
                        "El producto '{$lockedProduct->name}' es un plato preparado; debes comprar sus insumos o mercancía directa."
                    );
                }

                try {
                    $variant = ProductVariant::resolveActiveForLineItem(
                        $lockedProduct,
                        $rawItem['product_variant_id'] ?? null,
                        $tenantId,
                        ! $isRestaurant,
                        $lockedVariants
                    );
                } catch (\InvalidArgumentException $e) {
                    throw new InvalidPurchaseException($e->getMessage(), previous: $e);
                }

                $quantity = round((float) ($rawItem['quantity'] ?? 0), 3);
                $unitCost = round((float) ($rawItem['unit_cost'] ?? 0), 6);
                $taxRate = (float) ($rawItem['tax_rate'] ?? 0);

                if ($quantity <= 0) {
                    throw new InvalidPurchaseException("La cantidad para '{$lockedProduct->name}' debe ser mayor a cero.");
                }
                if ($unitCost < 0) {
                    throw new InvalidPurchaseException("El costo unitario para '{$lockedProduct->name}' no puede ser negativo.");
                }
                if (! in_array((int) round($taxRate), [0, 5, 19], true)) {
                    throw new InvalidPurchaseException("La tarifa de IVA para '{$lockedProduct->name}' debe ser 0%, 5% o 19%.");
                }

                $baseAmount = round($quantity * $unitCost, 2);
                $taxAmount = round($baseAmount * ($taxRate / 100), 2);
                $totalAmount = round($baseAmount + $taxAmount, 2);

                $subtotal = round($subtotal + $baseAmount, 2);
                $taxIva = round($taxIva + $taxAmount, 2);
                $total = round($total + $totalAmount, 2);

                $newSalePrice = null;
                if ($lockedProduct->isStandard() && isset($rawItem['new_sale_price']) && $rawItem['new_sale_price'] !== null && $rawItem['new_sale_price'] !== '') {
                    $parsedSalePrice = round((float) $rawItem['new_sale_price'], 2);
                    if ($parsedSalePrice > 0) {
                        $newSalePrice = $parsedSalePrice;
                    }
                }

                $newWholesalePrice = null;
                if (! $isRestaurant && $lockedProduct->isStandard() && isset($rawItem['new_wholesale_price']) && $rawItem['new_wholesale_price'] !== null && $rawItem['new_wholesale_price'] !== '') {
                    $parsedWholesalePrice = round((float) $rawItem['new_wholesale_price'], 2);
                    if ($parsedWholesalePrice > 0) {
                        $effectiveSalePrice = $newSalePrice ?? round((float) $lockedProduct->sale_price, 2);
                        if ($parsedWholesalePrice > $effectiveSalePrice) {
                            throw new InvalidPurchaseException(
                                "El nuevo precio al por mayor para '{$lockedProduct->name}' no puede superar su precio al detal."
                            );
                        }
                        $newWholesalePrice = $parsedWholesalePrice;
                    }
                }

                $preparedItems[] = [
                    'product' => $lockedProduct,
                    'variant' => $variant,
                    'quantity' => $quantity,
                    'unit_cost' => $unitCost,
                    'tax_rate' => round($taxRate, 2),
                    'base_amount' => $baseAmount,
                    'tax_amount' => $taxAmount,
                    'total_amount' => $totalAmount,
                    'new_sale_price' => $newSalePrice,
                    'new_wholesale_price' => $newWholesalePrice,
                ];
            }

            if ($total <= 0) {
                throw new InvalidPurchaseException('El total de la factura de compra debe ser mayor a cero.');
            }

            $rawPayments = $data['payments'] ?? [];
            $normalizedLines = [];
            if (is_array($rawPayments) && count($rawPayments) > 0) {
                $normalizedLines = $this->normalizePaymentLines(['payments' => $rawPayments]);
            }

            $initialPaidAmount = round((float) collect($normalizedLines)->sum('amount'), 2);

            if (! $isCredit) {
                if (count($normalizedLines) === 0) {
                    throw new InvalidPurchaseException('Las compras de contado requieren al menos un medio de pago.');
                }
                if (abs($initialPaidAmount - $total) > 0.01) {
                    throw new InvalidPurchaseException(
                        'En compras de contado, la suma de los pagos ($' . number_format($initialPaidAmount, 0, ',', '.') .
                        ') debe coincidir exactamente con el total de la factura ($' . number_format($total, 0, ',', '.') . ').'
                    );
                }
                $initialPaidAmount = $total;
            } else {
                if ($initialPaidAmount > $total) {
                    if (($initialPaidAmount - $total) <= 0.01) {
                        $diff = round($initialPaidAmount - $total, 2);
                        $initialPaidAmount = $total;
                        $lastIdx = count($normalizedLines) - 1;
                        $normalizedLines[$lastIdx]['amount'] = max(0.01, round($normalizedLines[$lastIdx]['amount'] - $diff, 2));
                    } else {
                        throw new InvalidPurchaseException(
                            'El abono inicial ($' . number_format($initialPaidAmount, 0, ',', '.') .
                            ') no puede superar el total de la compra ($' . number_format($total, 0, ',', '.') . ').'
                        );
                    }
                }
            }

            $balance = max(0.00, round($total - $initialPaidAmount, 2));
            $paymentStatus = $balance <= 0.00 ? 'paid' : ($initialPaidAmount > 0 ? 'partial' : 'pending');

            $purchaseNumber = $this->generatePurchaseNumber($tenantId);
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? strip_tags(trim((string) $data['notes']))
                : null;

            $purchase = Purchase::create([
                'business_id' => $tenantId,
                'supplier_id' => $supplier->id,
                'user_id' => $user->id,
                'purchase_number' => $purchaseNumber,
                'supplier_invoice_number' => $supplierInvoiceNumber,
                'purchase_date' => $purchaseDate,
                'due_date' => $dueDate,
                'is_credit' => $isCredit,
                'cost_update_mode' => $costUpdateMode,
                'subtotal' => $subtotal,
                'tax_iva' => $taxIva,
                'total' => $total,
                'paid_amount' => $initialPaidAmount,
                'balance' => $balance,
                'payment_status' => $paymentStatus,
                'status' => 'completed',
                'notes' => $notes,
            ]);

            // Aplicar costos + Kardex por producto/variante
            foreach ($preparedItems as $itemData) {
                /** @var Product $product */
                $product = $itemData['product'];
                /** @var ?ProductVariant $variant */
                $variant = $itemData['variant'] ?? null;
                $product->refresh();
                $oldStock = max(0.0, (float) ($product->stock ?? 0));
                $oldUnitCost = max(0.0, $product->getBaseUnitCost());
                $previousCostPrice = $product->cost_price !== null
                    ? round((float) $product->cost_price, 2)
                    : ($product->isRawMaterial()
                        ? round($oldUnitCost * max(1.0, (float) ($product->cost_reference_qty ?? 1)), 2)
                        : round($oldUnitCost, 2));

                $quantity = $itemData['quantity'];
                $unitCost = $itemData['unit_cost'];

                $newUnitCost = match ($costUpdateMode) {
                    'weighted_average' => $oldStock <= 0
                        ? round($unitCost, 6)
                        : round((($oldStock * $oldUnitCost) + ($quantity * $unitCost)) / ($oldStock + $quantity), 6),
                    'last_cost' => round($unitCost, 6),
                    default => round($oldUnitCost, 6),
                };

                // 1. Entrada atómica al Kardex ligada a esta compra
                $this->inventoryService->registerMovement(
                    product: $product,
                    type: InventoryMovement::TYPE_ENTRY,
                    quantity: $quantity,
                    reason: "Compra a proveedor {$purchaseNumber}",
                    userId: $user->id,
                    saleId: null,
                    purchaseId: $purchase->id,
                    variantId: $variant?->id
                );

                // 2. Actualizar costos y precio de venta opcional tras mover stock
                $product->refresh();
                $dirtyCostOrPrice = false;

                if ($costUpdateMode !== 'keep_current') {
                    if ($product->isRawMaterial()) {
                        $refQty = (float) ($product->cost_reference_qty ?? 1);
                        if ($refQty <= 0) {
                            $refQty = 1.0;
                        }
                        $product->cost_per_unit = round($newUnitCost, 6);
                        $product->cost_price = round($newUnitCost * $refQty, 2);
                    } else {
                        $product->cost_price = round($newUnitCost, 2);
                        if ($product->cost_per_unit !== null) {
                            $product->cost_per_unit = round($newUnitCost, 6);
                        }
                    }
                    $dirtyCostOrPrice = true;
                }

                if ($itemData['new_sale_price'] !== null) {
                    $product->sale_price = $itemData['new_sale_price'];
                    $dirtyCostOrPrice = true;
                }

                if ($itemData['new_wholesale_price'] !== null) {
                    $product->wholesale_price = $itemData['new_wholesale_price'];
                    $dirtyCostOrPrice = true;
                }

                if ($dirtyCostOrPrice) {
                    $product->save();
                }

                $newCostPrice = $costUpdateMode === 'keep_current'
                    ? $previousCostPrice
                    : round((float) ($product->cost_price ?? $newUnitCost), 2);

                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'variant_label' => $variant?->size_label,
                    'product_name' => $product->name,
                    'product_sku' => $variant?->sku ?? $product->sku,
                    'base_unit' => $product->base_unit ?? 'unit',
                    'quantity' => $quantity,
                    'unit_cost' => $unitCost,
                    'tax_rate' => $itemData['tax_rate'],
                    'base_amount' => $itemData['base_amount'],
                    'tax_amount' => $itemData['tax_amount'],
                    'total_amount' => $itemData['total_amount'],
                    'previous_cost_price' => $previousCostPrice,
                    'new_cost_price' => $newCostPrice,
                    'updated_sale_price' => $itemData['new_sale_price'],
                    'updated_wholesale_price' => $itemData['new_wholesale_price'],
                ]);
            }

            // 3. Registrar pago inicial / contado (simple o mixto)
            if ($initialPaidAmount > 0 && count($normalizedLines) > 0) {
                $this->createPaymentRecord(
                    purchase: $purchase,
                    normalizedLines: $normalizedLines,
                    amount: $initialPaidAmount,
                    user: $user,
                    paymentDate: $purchaseDate,
                    isInitialPayment: true,
                    notes: $isCredit ? "Abono inicial compra {$purchaseNumber}" : "Pago de contado compra {$purchaseNumber}"
                );
            }

            return $purchase->load(['supplier', 'user', 'items.product', 'payments.lines', 'payments.user']);
        });
    }

    /**
     * Registra un abono posterior (o pago sobre saldo pendiente) bajo bloqueo pesimista.
     *
     * @throws InvalidPurchaseException
     */
    public function registerPayment(Purchase $purchase, array $data, User $user): PurchasePayment
    {
        return DB::transaction(function () use ($purchase, $data, $user) {
            $lockedPurchase = Purchase::withoutGlobalScopes()
                ->where('business_id', $purchase->business_id)
                ->lockForUpdate()
                ->findOrFail($purchase->id);

            if ($lockedPurchase->status !== 'completed') {
                throw new InvalidPurchaseException('No es posible registrar pagos sobre una compra anulada.');
            }

            $currentBalance = round((float) ($lockedPurchase->balance ?? 0), 2);
            if ($currentBalance <= 0) {
                throw new InvalidPurchaseException('Esta factura de compra ya se encuentra completamente pagada.');
            }

            $normalizedLines = $this->normalizePaymentLines($data);
            $amount = round((float) collect($normalizedLines)->sum('amount'), 2);

            if (isset($data['amount']) && $data['amount'] !== '' && $data['amount'] !== null && ! empty($data['payments'])) {
                $explicitAmount = round((float) $data['amount'], 2);
                if (abs($amount - $explicitAmount) > 0.01) {
                    throw new InvalidPurchaseException('La suma de los medios de pago no coincide con el valor total del abono.');
                }
            }

            if ($amount <= 0) {
                throw new InvalidPurchaseException('El monto del abono debe ser mayor a cero.');
            }

            if ($amount > $currentBalance) {
                if (($amount - $currentBalance) <= 0.01) {
                    $diff = round($amount - $currentBalance, 2);
                    $amount = $currentBalance;
                    $lastIdx = count($normalizedLines) - 1;
                    $normalizedLines[$lastIdx]['amount'] = max(0.01, round($normalizedLines[$lastIdx]['amount'] - $diff, 2));
                } else {
                    throw new InvalidPurchaseException(
                        'El monto del pago ($' . number_format($amount, 0, ',', '.') . ') supera el saldo pendiente de la factura ($' .
                        number_format($currentBalance, 0, ',', '.') . ').'
                    );
                }
            }

            $paymentDate = ! empty($data['payment_date'])
                ? Carbon::parse($data['payment_date'], 'America/Bogota')
                : now('America/Bogota');
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? strip_tags(trim((string) $data['notes']))
                : null;

            $payment = $this->createPaymentRecord(
                purchase: $lockedPurchase,
                normalizedLines: $normalizedLines,
                amount: $amount,
                user: $user,
                paymentDate: $paymentDate,
                isInitialPayment: false,
                notes: $notes
            );

            $newPaid = round((float) $lockedPurchase->paid_amount + $amount, 2);
            $newBalance = max(0.00, round((float) $lockedPurchase->total - $newPaid, 2));
            $newPaymentStatus = $newBalance <= 0.00 ? 'paid' : ($newPaid > 0 ? 'partial' : 'pending');

            $lockedPurchase->update([
                'paid_amount' => $newPaid,
                'balance' => $newBalance,
                'payment_status' => $newPaymentStatus,
            ]);

            return $payment->load(['purchase.supplier', 'purchase.business', 'supplier', 'user', 'lines']);
        });
    }

    /**
     * Anula de forma idempotente un pago individual al proveedor y recalcula el saldo de la compra.
     *
     * @throws InvalidPurchaseException
     */
    public function cancelPayment(PurchasePayment $payment, User $user): PurchasePayment
    {
        return DB::transaction(function () use ($payment) {
            $lockedPayment = PurchasePayment::withoutGlobalScopes()
                ->where('business_id', $payment->business_id)
                ->lockForUpdate()
                ->findOrFail($payment->id);

            $lockedPurchase = Purchase::withoutGlobalScopes()
                ->where('business_id', $lockedPayment->business_id)
                ->lockForUpdate()
                ->findOrFail($lockedPayment->purchase_id);

            if ($lockedPayment->status === 'cancelled') {
                return $lockedPayment->load(['purchase', 'supplier', 'user', 'lines']);
            }

            if ($lockedPurchase->status !== 'completed') {
                throw new InvalidPurchaseException('No se puede anular un pago perteneciente a una compra ya anulada.');
            }

            $lockedPayment->update(['status' => 'cancelled']);

            $newPaid = round((float) PurchasePayment::withoutGlobalScopes()
                ->where('purchase_id', $lockedPurchase->id)
                ->where('status', 'completed')
                ->sum('amount'), 2);

            $newBalance = max(0.00, round((float) $lockedPurchase->total - $newPaid, 2));
            $newPaymentStatus = $newBalance <= 0.00 ? 'paid' : ($newPaid > 0 ? 'partial' : 'pending');

            $lockedPurchase->update([
                'paid_amount' => $newPaid,
                'balance' => $newBalance,
                'payment_status' => $newPaymentStatus,
            ]);

            return $lockedPayment->load(['purchase', 'supplier', 'user', 'lines']);
        });
    }

    /**
     * Anula una factura de compra completa si no tiene pagos activos y si hay stock suficiente para revertir la entrada.
     *
     * @throws InvalidPurchaseException
     */
    public function cancelPurchase(Purchase $purchase, User $user): Purchase
    {
        return DB::transaction(function () use ($purchase, $user) {
            $lockedPurchase = Purchase::withoutGlobalScopes()
                ->where('business_id', $purchase->business_id)
                ->lockForUpdate()
                ->findOrFail($purchase->id);

            if ($lockedPurchase->status === 'cancelled') {
                throw new InvalidPurchaseException('Esta compra ya se encuentra anulada.');
            }

            $hasActivePayments = PurchasePayment::withoutGlobalScopes()
                ->where('purchase_id', $lockedPurchase->id)
                ->where('status', 'completed')
                ->exists();

            if ($hasActivePayments) {
                throw new InvalidPurchaseException(
                    'No puedes anular esta compra porque tiene pagos o abonos activos al proveedor. Anula primero los pagos registrados desde el historial.'
                );
            }

            $lockedPurchase->load('items');

            // Validar primero que todos los productos/variantes tengan stock disponible suficiente para reversar la entrada
            $purchaseItemRefs = $lockedPurchase->items->map(fn (PurchaseItem $it) => [
                'product_id' => $it->product_id,
                'product_variant_id' => $it->product_variant_id,
            ])->all();

            [$lockedProducts, $lockedVariants] = ProductVariant::loadTransactionMaps(
                $purchaseItemRefs,
                $lockedPurchase->business_id,
                lockForUpdate: true
            );

            $remainingVariantStock = [];
            $remainingProductStock = [];
            $stockBeforeByProduct = [];

            foreach ($lockedPurchase->items as $item) {
                $lockedProduct = $lockedProducts->get($item->product_id);
                if (! $lockedProduct) {
                    throw new InvalidPurchaseException("No se encontró el producto '{$item->product_name}' asociado a esta compra.");
                }

                $stockBeforeByProduct[$lockedProduct->id] ??= (float) ($lockedProduct->stock ?? 0);
                $needed = (float) $item->quantity;
                $unit = $lockedProduct->unitAbbreviation();

                if ($item->product_variant_id !== null) {
                    $lockedVariant = $lockedVariants->get($item->product_variant_id);
                    if (! $lockedVariant) {
                        throw new InvalidPurchaseException(
                            "No se puede anular la compra {$lockedPurchase->purchase_number}: la talla asociada a '{$lockedProduct->name}' ya no existe."
                        );
                    }

                    $currentVariantStock = $remainingVariantStock[$lockedVariant->id] ?? (float) $lockedVariant->stock;
                    if ($currentVariantStock < $needed) {
                        throw new InvalidPurchaseException(
                            "No se puede anular la compra {$lockedPurchase->purchase_number}: la talla {$lockedVariant->size_label} de '{$lockedProduct->name}' solo tiene {$currentVariantStock} {$unit} en stock actual y se requieren {$needed} {$unit} para reversar el ingreso."
                        );
                    }

                    $remainingVariantStock[$lockedVariant->id] = round($currentVariantStock - $needed, 3);
                } else {
                    $currentStock = $remainingProductStock[$lockedProduct->id] ?? (float) ($lockedProduct->stock ?? 0);
                    if ($currentStock < $needed) {
                        throw new InvalidPurchaseException(
                            "No se puede anular la compra {$lockedPurchase->purchase_number}: el producto '{$lockedProduct->name}' solo tiene {$currentStock} {$unit} en stock actual y se requieren {$needed} {$unit} para reversar el ingreso."
                        );
                    }

                    $remainingProductStock[$lockedProduct->id] = round($currentStock - $needed, 3);
                }
            }

            foreach ($lockedPurchase->items as $item) {
                $lockedProduct = $lockedProducts->get($item->product_id);

                $this->inventoryService->registerMovement(
                    product: $lockedProduct,
                    type: InventoryMovement::TYPE_EXIT,
                    quantity: (float) $item->quantity,
                    reason: "Anulación de compra {$lockedPurchase->purchase_number}",
                    userId: $user->id,
                    saleId: null,
                    purchaseId: $lockedPurchase->id,
                    variantId: $item->product_variant_id
                );
            }

            if ($lockedPurchase->cost_update_mode !== 'keep_current') {
                foreach ($lockedPurchase->items->groupBy('product_id') as $productId => $groupItems) {
                    $lockedProduct = $lockedProducts->get((int) $productId);
                    if (! $lockedProduct) {
                        continue;
                    }

                    $lockedProduct->refresh();
                    $stockBeforeReversal = $stockBeforeByProduct[$lockedProduct->id] ?? 0.0;
                    $totalReversedQty = (float) $groupItems->sum(fn ($it) => (float) $it->quantity);
                    $totalReversedValue = (float) $groupItems->sum(fn ($it) => (float) $it->quantity * (float) $it->unit_cost);
                    $stockAfterReversal = max(0.0, round($stockBeforeReversal - $totalReversedQty, 3));
                    $firstItem = $groupItems->sortBy('id')->first();

                    $hasNewerCostPurchase = Purchase::withoutGlobalScopes()
                        ->where('business_id', $lockedPurchase->business_id)
                        ->where('status', 'completed')
                        ->where('cost_update_mode', '!=', 'keep_current')
                        ->where('id', '!=', $lockedPurchase->id)
                        ->where(function ($q) use ($lockedPurchase) {
                            $q->where('purchase_date', '>', $lockedPurchase->purchase_date)
                                ->orWhere(function ($q2) use ($lockedPurchase) {
                                    $q2->where('purchase_date', '=', $lockedPurchase->purchase_date)
                                        ->where('id', '>', $lockedPurchase->id);
                                });
                        })
                        ->whereHas('items', function ($iq) use ($lockedProduct) {
                            $iq->where('product_id', $lockedProduct->id);
                        })
                        ->exists();

                    if (! $hasNewerCostPurchase) {
                        if ($firstItem && $firstItem->previous_cost_price !== null) {
                            $this->restoreProductCostPrice($lockedProduct, round((float) $firstItem->previous_cost_price, 2));
                        }
                    } elseif ($lockedPurchase->cost_update_mode === 'weighted_average') {
                        if ($stockAfterReversal > 0) {
                            if ($lockedProduct->isRawMaterial()) {
                                $currentCpu = (float) $lockedProduct->getBaseUnitCost();
                                $reversedCpu = max(0.0, round(
                                    (($stockBeforeReversal * $currentCpu) - $totalReversedValue) / $stockAfterReversal,
                                    6
                                ));
                                $refQty = max(1.0, (float) ($lockedProduct->cost_reference_qty ?? 1));
                                $lockedProduct->cost_per_unit = $reversedCpu;
                                $lockedProduct->cost_price = round($reversedCpu * $refQty, 2);
                            } else {
                                $currentCost = (float) ($lockedProduct->cost_price ?? 0);
                                $reversedCost = max(0.0, round(
                                    (($stockBeforeReversal * $currentCost) - $totalReversedValue) / $stockAfterReversal,
                                    2
                                ));
                                $lockedProduct->cost_price = $reversedCost;
                                if ($lockedProduct->cost_per_unit !== null) {
                                    $lockedProduct->cost_per_unit = $reversedCost;
                                }
                            }
                            $lockedProduct->save();
                        } elseif ($firstItem && $firstItem->previous_cost_price !== null) {
                            $this->restoreProductCostPrice($lockedProduct, round((float) $firstItem->previous_cost_price, 2));
                        }
                    }
                }
            }

            $lockedPurchase->update([
                'status' => 'cancelled',
                'paid_amount' => 0.00,
                'balance' => 0.00,
                'payment_status' => 'pending',
            ]);

            return $lockedPurchase->load(['supplier', 'user', 'items.product', 'items.variant', 'payments.lines']);
        });
    }

    /**
     * Restaura el costo anterior sobre el producto (retail o materia prima).
     */
    protected function restoreProductCostPrice(Product $product, float $restoredCostPrice): void
    {
        if ($product->isRawMaterial()) {
            $refQty = max(1.0, (float) ($product->cost_reference_qty ?? 1));
            $product->cost_price = $restoredCostPrice;
            $product->cost_per_unit = round($restoredCostPrice / $refQty, 6);
        } else {
            $product->cost_price = $restoredCostPrice;
            if ($product->cost_per_unit !== null) {
                $product->cost_per_unit = $restoredCostPrice;
            }
        }
        $product->save();
    }

    /**
     * Resumen consolidado de Cuentas por Pagar (CxP) del negocio.
     */
    public function getPayablesSummary(int $businessId, ?Carbon $referenceDate = null): array
    {
        $today = ($referenceDate ?? now('America/Bogota'))->copy()->startOfDay();
        $todayStr = $today->toDateString();
        $soonStr = $today->copy()->addDays(7)->toDateString();

        $aggregate = Purchase::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->where('balance', '>', 0)
            ->selectRaw("
                COALESCE(SUM(balance), 0) as total_balance,
                COUNT(*) as pending_invoices_count,
                COUNT(DISTINCT supplier_id) as suppliers_with_debt_count,
                COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN balance ELSE 0 END), 0) as overdue_balance,
                COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END), 0) as overdue_count,
                COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date >= ? AND due_date <= ? THEN balance ELSE 0 END), 0) as due_soon_balance,
                COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date >= ? AND due_date <= ? THEN 1 ELSE 0 END), 0) as due_soon_count
            ", [$todayStr, $todayStr, $todayStr, $soonStr, $todayStr, $soonStr])
            ->first();

        return [
            'total_balance' => round((float) ($aggregate->total_balance ?? 0), 2),
            'pending_invoices_count' => (int) ($aggregate->pending_invoices_count ?? 0),
            'suppliers_with_debt_count' => (int) ($aggregate->suppliers_with_debt_count ?? 0),
            'overdue_balance' => round((float) ($aggregate->overdue_balance ?? 0), 2),
            'overdue_count' => (int) ($aggregate->overdue_count ?? 0),
            'due_soon_balance' => round((float) ($aggregate->due_soon_balance ?? 0), 2),
            'due_soon_count' => (int) ($aggregate->due_soon_count ?? 0),
        ];
    }

    /**
     * Crea el encabezado `purchase_payments` y sus líneas `purchase_payment_lines`.
     */
    protected function createPaymentRecord(
        Purchase $purchase,
        array $normalizedLines,
        float $amount,
        User $user,
        Carbon $paymentDate,
        bool $isInitialPayment,
        ?string $notes
    ): PurchasePayment {
        $headerMethod = count($normalizedLines) === 1 ? $normalizedLines[0]['method'] : 'mixed';
        $headerReference = count($normalizedLines) === 1 ? ($normalizedLines[0]['reference'] ?? null) : null;
        $receiptNumber = $this->generatePaymentReceiptNumber($purchase->business_id);

        $payment = PurchasePayment::create([
            'business_id' => $purchase->business_id,
            'purchase_id' => $purchase->id,
            'supplier_id' => $purchase->supplier_id,
            'user_id' => $user->id,
            'receipt_number' => $receiptNumber,
            'is_initial_payment' => $isInitialPayment,
            'method' => $headerMethod,
            'amount' => $amount,
            'reference' => $headerReference,
            'payment_date' => $paymentDate,
            'status' => 'completed',
            'notes' => $notes,
        ]);

        foreach ($normalizedLines as $line) {
            PurchasePaymentLine::create([
                'business_id' => $purchase->business_id,
                'purchase_payment_id' => $payment->id,
                'method' => $line['method'],
                'amount' => $line['amount'],
                'reference' => $line['reference'],
            ]);
        }

        return $payment;
    }

    /**
     * Normaliza y valida líneas de pago (multi-línea o método simple).
     *
     * @return array<int, array{method: string, amount: float, reference: ?string}>
     *
     * @throws InvalidPurchaseException
     */
    protected function normalizePaymentLines(array $data): array
    {
        $rawLines = (! empty($data['payments']) && is_array($data['payments']))
            ? $data['payments']
            : [[
                'method' => $data['method'] ?? 'cash',
                'amount' => $data['amount'] ?? 0,
                'reference' => $data['reference'] ?? null,
            ]];

        if (count($rawLines) < 1 || count($rawLines) > 5) {
            throw new InvalidPurchaseException('El comprobante de pago debe tener entre 1 y 5 líneas de pago.');
        }

        $normalized = [];
        $cashCount = 0;

        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                throw new InvalidPurchaseException('Formato inválido en una de las líneas de pago.');
            }

            $rawMethod = strtolower(trim((string) ($line['method'] ?? 'cash')));
            $reference = ! empty($line['reference']) ? strip_tags(trim((string) $line['reference'])) : null;

            if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                if (empty($reference)) {
                    $reference = ucfirst($rawMethod);
                }
                $rawMethod = 'transfer';
            }

            if (! in_array($rawMethod, ['cash', 'card', 'transfer', 'other'], true)) {
                throw new InvalidPurchaseException("El método de pago '{$rawMethod}' no es válido para pagos a proveedor.");
            }

            if ($reference !== null && mb_strlen($reference) > 60) {
                $reference = mb_substr($reference, 0, 60);
            }
            if ($rawMethod === 'cash') {
                $cashCount++;
                $reference = null;
            }

            $lineAmount = round((float) ($line['amount'] ?? 0), 2);
            if ($lineAmount <= 0) {
                throw new InvalidPurchaseException('Cada línea de pago debe tener un valor mayor a cero.');
            }

            $normalized[] = [
                'method' => $rawMethod,
                'amount' => $lineAmount,
                'reference' => $reference,
            ];
        }

        if ($cashCount > 1) {
            throw new InvalidPurchaseException('Solo se permite una línea en efectivo por comprobante de pago.');
        }

        return $normalized;
    }
}

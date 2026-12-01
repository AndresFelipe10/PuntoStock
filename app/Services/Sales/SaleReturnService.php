<?php

namespace App\Services\Sales;

use App\Exceptions\Sales\InvalidSaleItemException;
use App\Exceptions\Sales\InvalidSalePaymentException;
use App\Models\Business;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\SaleReturnExchangeItem;
use App\Models\SaleReturnItem;
use App\Models\SaleReturnPayment;
use App\Services\Inventory\InventoryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SaleReturnService
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    /**
     * Genera un consecutivo único secuencial de Nota Crédito / Devolución por negocio.
     * Formato: DEV-YYYYMM-XXXX (ej. DEV-202611-0001).
     */
    public function generateReturnNumber(int $businessId): string
    {
        $prefix = 'DEV-' . now('America/Bogota')->format('Ym') . '-';

        $lastReturn = SaleReturn::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('return_number', 'like', $prefix . '%')
            ->orderByRaw('LENGTH(return_number) DESC, return_number DESC')
            ->lockForUpdate()
            ->first();

        if ($lastReturn && preg_match('/-(\d+)$/', $lastReturn->return_number, $matches)) {
            $nextNumber = ((int) $matches[1]) + 1;
        } else {
            $nextNumber = 1;
        }

        return $prefix . str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Retorna para cada línea de la factura las cantidades originales, ya devueltas y disponibles.
     *
     * @return array<int, array{detail: SaleDetail, original_qty: float, returned_qty: float, remaining_qty: float, prev_base: float, prev_tax: float, prev_total: float}>
     */
    public function getReturnableQuantities(Sale $sale): array
    {
        $details = $sale->relationLoaded('details') ? $sale->details : $sale->details()->with('product')->get();

        $priorByDetail = SaleReturnItem::query()
            ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
            ->where('sale_returns.sale_id', $sale->id)
            ->where('sale_returns.status', 'completed')
            ->selectRaw('sale_return_items.sale_detail_id, COALESCE(SUM(sale_return_items.quantity), 0) as qty_sum, COALESCE(SUM(sale_return_items.base_amount), 0) as base_sum, COALESCE(SUM(sale_return_items.tax_amount), 0) as tax_sum, COALESCE(SUM(sale_return_items.total_amount), 0) as total_sum')
            ->groupBy('sale_return_items.sale_detail_id')
            ->get()
            ->keyBy('sale_detail_id');

        $result = [];
        foreach ($details as $detail) {
            $prior = $priorByDetail->get($detail->id);
            $orig = round((float) $detail->quantity, 3);
            $returned = round((float) ($prior->qty_sum ?? 0), 3);
            $remaining = max(0.0, round($orig - $returned, 3));

            $result[$detail->id] = [
                'detail' => $detail,
                'original_qty' => $orig,
                'returned_qty' => $returned,
                'remaining_qty' => $remaining,
                'prev_base' => round((float) ($prior->base_sum ?? 0), 2),
                'prev_tax' => round((float) ($prior->tax_sum ?? 0), 2),
                'prev_total' => round((float) ($prior->total_sum ?? 0), 2),
            ];
        }

        return $result;
    }

    /**
     * Procesa atómicamente una devolución parcial/total o cambio de mercancía,
     * prorrateando descuentos e IVA históricos, reintegrando stock al Kardex,
     * cruzando saldo pendiente de Cartera antes de reembolsar en caja.
     *
     * @throws InvalidSaleItemException
     * @throws InvalidSalePaymentException
     */
    public function processReturnOrExchange(Sale $sale, array $data, int $userId): SaleReturn
    {
        return DB::transaction(function () use ($sale, $data, $userId) {
            $lockedSale = Sale::withoutGlobalScopes()
                ->where('business_id', $sale->business_id)
                ->lockForUpdate()
                ->with(['details.product', 'business'])
                ->findOrFail($sale->id);

            if ($lockedSale->status !== 'completed') {
                throw new InvalidSaleItemException('No es posible registrar devoluciones sobre una factura anulada.');
            }

            $business = $lockedSale->business ?? Business::withoutGlobalScopes()->findOrFail($lockedSale->business_id);
            if ($business->isRestaurant()) {
                throw new InvalidSaleItemException('Las devoluciones y notas crédito están disponibles únicamente para comercios Retail.');
            }

            $type = ($data['type'] ?? 'return') === 'exchange' ? 'exchange' : 'return';
            $returnableMap = $this->getReturnableQuantities($lockedSale);

            $rawItems = $data['items'] ?? [];
            $resolvedReturnItems = [];
            $returnedBase = 0.00;
            $returnedTaxIva = 0.00;
            $returnedTotal = 0.00;
            $seenDetailIds = [];

            foreach ($rawItems as $itemInput) {
                $detailId = (int) ($itemInput['sale_detail_id'] ?? 0);
                $qty = round((float) ($itemInput['quantity'] ?? 0), 3);
                if ($detailId <= 0 || $qty <= 0) {
                    continue;
                }

                if (in_array($detailId, $seenDetailIds, true)) {
                    throw new InvalidSaleItemException('No se puede repetir la misma línea de factura en la devolución.');
                }
                $seenDetailIds[] = $detailId;

                if (! isset($returnableMap[$detailId])) {
                    throw new InvalidSaleItemException('Una de las líneas seleccionadas no pertenece a esta factura.');
                }

                $entry = $returnableMap[$detailId];
                /** @var SaleDetail $detail */
                $detail = $entry['detail'];
                $remainingQty = $entry['remaining_qty'];

                if ($qty > $remainingQty + 0.001) {
                    $prodName = $detail->product?->name ?? 'Producto';
                    throw new InvalidSaleItemException(
                        "La cantidad a devolver de '{$prodName}' ({$qty}) supera la cantidad disponible ({$remainingQty})."
                    );
                }

                $origQty = (float) $entry['original_qty'];

                // Determinar totales netos reales históricos de la línea (con descuento e IVA prorrateado)
                if ((float) ($detail->base_amount ?? 0) > 0 || (float) ($detail->tax_amount ?? 0) > 0) {
                    $detailBase = (float) $detail->base_amount;
                    $detailTax = (float) $detail->tax_amount;
                    $detailTotal = round($detailBase + $detailTax, 2);
                } else {
                    $discountPct = (float) ($lockedSale->discount_percentage ?? 0);
                    if ($discountPct <= 0 && (float) $lockedSale->discount > 0 && (float) $lockedSale->subtotal > 0) {
                        $discountPct = ((float) $lockedSale->discount / (float) $lockedSale->subtotal) * 100;
                    }
                    $lineDiscount = round((float) $detail->subtotal * ($discountPct / 100), 2);
                    $detailTotal = max(0.00, round((float) $detail->subtotal - $lineDiscount, 2));
                    $detailBase = $detailTotal;
                    $detailTax = 0.00;
                }

                $remainingAfter = round($remainingQty - $qty, 3);
                if ($remainingAfter <= 0.001) {
                    $lineBase = max(0.00, round($detailBase - $entry['prev_base'], 2));
                    $lineTax = max(0.00, round($detailTax - $entry['prev_tax'], 2));
                    $lineTotal = max(0.00, round($detailTotal - $entry['prev_total'], 2));
                } else {
                    $ratio = $origQty > 0 ? ($qty / $origQty) : 0;
                    $lineBase = round($detailBase * $ratio, 2);
                    $lineTax = round($detailTax * $ratio, 2);
                    $lineTotal = round($lineBase + $lineTax, 2);
                }

                $restock = array_key_exists('restock_inventory', $itemInput)
                    ? filter_var($itemInput['restock_inventory'], FILTER_VALIDATE_BOOLEAN)
                    : true;

                $resolvedReturnItems[] = [
                    'detail' => $detail,
                    'product' => $detail->product ?? Product::withoutGlobalScopes()->findOrFail($detail->product_id),
                    'quantity' => $qty,
                    'unit_price' => (float) $detail->unit_price,
                    'price_type' => $detail->price_type ?? 'retail',
                    'tax_rate' => (float) ($detail->tax_rate ?? 0),
                    'base_amount' => $lineBase,
                    'tax_amount' => $lineTax,
                    'total_amount' => $lineTotal,
                    'restock_inventory' => $restock,
                ];

                $returnedBase = round($returnedBase + $lineBase, 2);
                $returnedTaxIva = round($returnedTaxIva + $lineTax, 2);
                $returnedTotal = round($returnedTotal + $lineTotal, 2);
            }

            if (empty($resolvedReturnItems) || $returnedTotal <= 0) {
                throw new InvalidSaleItemException('Debes indicar al menos un producto y cantidad válida para devolver.');
            }

            // Procesar productos nuevos entregados en cambio (si type = 'exchange')
            $resolvedExchangeItems = [];
            $exchangeBase = 0.00;
            $exchangeTaxIva = 0.00;
            $exchangeTotal = 0.00;

            if ($type === 'exchange') {
                $rawExchange = $data['exchange_items'] ?? [];
                $isVatResponsible = $business->isVatResponsible();
                $taxIncluded = $isVatResponsible ? (bool) ($business->tax_included ?? true) : true;
                $allowVariants = $business->isRetail();

                [$exProductsMap, $exVariantsMap] = ProductVariant::loadTransactionMaps(
                    $rawExchange,
                    $lockedSale->business_id,
                    lockForUpdate: true
                );

                foreach ($rawExchange as $exInput) {
                    $prodId = (int) ($exInput['product_id'] ?? 0);
                    $qty = round((float) ($exInput['quantity'] ?? 0), 3);
                    if ($prodId <= 0 || $qty <= 0) {
                        continue;
                    }

                    $newProd = $exProductsMap->get($prodId);

                    if (! $newProd || $newProd->isRawMaterial()) {
                        throw new InvalidSaleItemException('Uno de los productos seleccionados para el cambio no existe o no es vendible.');
                    }

                    try {
                        $exVariant = ProductVariant::resolveActiveForLineItem(
                            $newProd,
                            $exInput['product_variant_id'] ?? null,
                            $lockedSale->business_id,
                            $allowVariants,
                            $exVariantsMap
                        );
                    } catch (\InvalidArgumentException $e) {
                        throw new InvalidSaleItemException($e->getMessage(), previous: $e);
                    }

                    $priceType = strtolower(trim((string) ($exInput['price_type'] ?? 'retail'))) ?: 'retail';
                    if (! in_array($priceType, ['retail', 'wholesale'], true)) {
                        throw new InvalidSaleItemException("La tarifa '{$priceType}' no es válida.");
                    }

                    if ($priceType === 'wholesale' && (! $newProd->isStandard() || ! $newProd->hasWholesalePrice())) {
                        throw new InvalidSaleItemException("El producto {$newProd->name} no tiene configurado un precio al por mayor.");
                    }

                    $unitPrice = $newProd->resolveUnitPrice($priceType);
                    $lineNet = round($qty * $unitPrice, 2);

                    if ($isVatResponsible) {
                        $rate = $newProd->effectiveTaxRate($business);
                        if ($taxIncluded) {
                            $lineBase = $rate > 0 ? round($lineNet / (1 + ($rate / 100)), 2) : $lineNet;
                            $lineTax = round($lineNet - $lineBase, 2);
                        } else {
                            $lineBase = $lineNet;
                            $lineTax = $rate > 0 ? round($lineBase * ($rate / 100), 2) : 0.00;
                        }
                    } else {
                        $rate = 0.00;
                        $lineBase = $lineNet;
                        $lineTax = 0.00;
                    }

                    $lineTotal = round($lineBase + $lineTax, 2);

                    $resolvedExchangeItems[] = [
                        'product' => $newProd,
                        'variant' => $exVariant,
                        'quantity' => $qty,
                        'unit_price' => $unitPrice,
                        'price_type' => $priceType,
                        'subtotal' => $lineNet,
                        'tax_rate' => $rate,
                        'base_amount' => $lineBase,
                        'tax_amount' => $lineTax,
                        'total_amount' => $lineTotal,
                    ];

                    $exchangeBase = round($exchangeBase + $lineBase, 2);
                    $exchangeTaxIva = round($exchangeTaxIva + $lineTax, 2);
                    $exchangeTotal = round($exchangeTotal + $lineTotal, 2);
                }

                if (empty($resolvedExchangeItems)) {
                    throw new InvalidSaleItemException('Para un cambio de mercancía debes agregar al menos un producto nuevo de reemplazo.');
                }
            }

            // Liquidación financiera exacta (Cartera vs Caja vs Excedente con pago simple o mixto)
            $netDifference = round($exchangeTotal - $returnedTotal, 2);
            $creditOffsetAmount = 0.00;
            $refundAmount = 0.00;
            $refundMethod = null;
            $additionalPaymentAmount = 0.00;
            $additionalPaymentMethod = null;
            $additionalCashReceived = null;
            $additionalChangeGiven = null;
            $resolvedAdditionalPayments = [];

            if ($netDifference < 0) {
                // Saldo a favor del cliente
                $creditToApply = round(abs($netDifference), 2);

                if ($lockedSale->is_credit && (float) ($lockedSale->balance ?? 0) > 0) {
                    $creditOffsetAmount = min((float) $lockedSale->balance, $creditToApply);
                    $newBalance = max(0.00, round((float) $lockedSale->balance - $creditOffsetAmount, 2));
                    $newPaymentStatus = $newBalance <= 0.00
                        ? 'paid'
                        : ((float) $lockedSale->paid_amount > 0 ? 'partial' : 'pending');

                    $lockedSale->update([
                        'balance' => $newBalance,
                        'payment_status' => $newPaymentStatus,
                    ]);

                    $refundAmount = round($creditToApply - $creditOffsetAmount, 2);
                } else {
                    $refundAmount = $creditToApply;
                }

                if ($refundAmount > 0) {
                    $refundMethod = $this->normalizeMethod((string) ($data['refund_method'] ?? ''));
                    if (! in_array($refundMethod, ['cash', 'transfer', 'card', 'other'], true)) {
                        throw new InvalidSalePaymentException('Debe seleccionar un método de reembolso válido para devolver el saldo al cliente.');
                    }
                }
            } elseif ($netDifference > 0) {
                // Cliente paga excedente por producto de mayor valor
                $additionalPaymentAmount = $netDifference;
                $rawAdditionalPayments = ! empty($data['additional_payments']) && is_array($data['additional_payments'])
                    ? array_values($data['additional_payments'])
                    : [];

                if (! empty($rawAdditionalPayments)) {
                    if (count($rawAdditionalPayments) > 5) {
                        throw new InvalidSalePaymentException('Se permiten máximo 5 líneas de pago para el excedente.');
                    }

                    $cashLinesCount = 0;
                    $sumPaid = 0.00;

                    foreach ($rawAdditionalPayments as $line) {
                        $rawLineMethod = strtolower(trim((string) ($line['method'] ?? '')));
                        $lineRef = ! empty($line['reference']) ? mb_substr(strip_tags(trim((string) $line['reference'])), 0, 60) : null;
                        if (in_array($rawLineMethod, ['nequi', 'daviplata'], true)) {
                            if ($lineRef === null) {
                                $lineRef = ucfirst($rawLineMethod);
                            }
                            $rawLineMethod = 'transfer';
                        }

                        if (! in_array($rawLineMethod, ['cash', 'transfer', 'card', 'other'], true)) {
                            throw new InvalidSalePaymentException("El método de pago '{$rawLineMethod}' es inválido.");
                        }

                        $amt = round((float) ($line['amount'] ?? 0), 2);
                        if ($amt <= 0) {
                            throw new InvalidSalePaymentException('Cada línea de pago del excedente debe tener un monto mayor a cero.');
                        }

                        $sumPaid = round($sumPaid + $amt, 2);

                        if ($rawLineMethod === 'cash') {
                            $cashLinesCount++;
                            if ($cashLinesCount > 1) {
                                throw new InvalidSalePaymentException('Solo se permite una línea de pago con método Efectivo.');
                            }

                            if (isset($line['cash_received']) && $line['cash_received'] !== '' && $line['cash_received'] !== null) {
                                $cashRec = round((float) $line['cash_received'], 2);
                                if (($amt - $cashRec) > 0.01) {
                                    throw new InvalidSalePaymentException('El efectivo recibido no puede ser menor al monto asignado en efectivo.');
                                }
                            } else {
                                $cashRec = $amt;
                            }
                            $chgGiven = round(max(0.00, $cashRec - $amt), 2);
                            $additionalCashReceived = $cashRec;
                            $additionalChangeGiven = $chgGiven;
                        } else {
                            // Saneamiento estricto: efectivo recibido nunca aplica en medios digitales/tarjeta
                            $cashRec = null;
                            $chgGiven = null;
                        }

                        $resolvedAdditionalPayments[] = [
                            'method' => $rawLineMethod,
                            'amount' => $amt,
                            'reference' => $lineRef,
                            'cash_received' => $cashRec,
                            'change_given' => $chgGiven,
                        ];
                    }

                    if (abs($sumPaid - $additionalPaymentAmount) > 0.01) {
                        throw new InvalidSalePaymentException('La suma de los medios de pago no coincide con el excedente a cobrar ($' . number_format($additionalPaymentAmount, 0, ',', '.') . ').');
                    }

                    $additionalPaymentMethod = count($resolvedAdditionalPayments) === 1
                        ? $resolvedAdditionalPayments[0]['method']
                        : 'mixed';
                } else {
                    // Compatibilidad retroactiva con payload legado de 1 método
                    $rawLegacyMethod = strtolower(trim((string) ($data['additional_payment_method'] ?? '')));
                    $legacyRef = null;
                    if (in_array($rawLegacyMethod, ['nequi', 'daviplata'], true)) {
                        $legacyRef = ucfirst($rawLegacyMethod);
                        $rawLegacyMethod = 'transfer';
                    }

                    $additionalPaymentMethod = $rawLegacyMethod;
                    if (! in_array($additionalPaymentMethod, ['cash', 'transfer', 'card', 'other'], true)) {
                        throw new InvalidSalePaymentException('Debe seleccionar el método de pago para cobrar el excedente del cambio.');
                    }

                    if ($additionalPaymentMethod === 'cash') {
                        if (isset($data['additional_cash_received']) && $data['additional_cash_received'] !== '' && $data['additional_cash_received'] !== null) {
                            $cashRec = round((float) $data['additional_cash_received'], 2);
                            if (($additionalPaymentAmount - $cashRec) > 0.01) {
                                throw new InvalidSalePaymentException('El efectivo recibido no puede ser menor al excedente a cobrar.');
                            }
                            $additionalCashReceived = $cashRec;
                            $additionalChangeGiven = round(max(0.00, $cashRec - $additionalPaymentAmount), 2);
                        } else {
                            $additionalCashReceived = $additionalPaymentAmount;
                            $additionalChangeGiven = 0.00;
                        }
                    } else {
                        $additionalCashReceived = null;
                        $additionalChangeGiven = null;
                    }

                    $resolvedAdditionalPayments[] = [
                        'method' => $additionalPaymentMethod,
                        'amount' => $additionalPaymentAmount,
                        'reference' => $legacyRef,
                        'cash_received' => $additionalCashReceived,
                        'change_given' => $additionalChangeGiven,
                    ];
                }
            }

            $returnNumber = $this->generateReturnNumber($lockedSale->business_id);
            $returnDate = ! empty($data['return_date'])
                ? Carbon::parse($data['return_date'], 'America/Bogota')
                : now('America/Bogota');

            $notes = ! empty($data['notes']) ? strip_tags(trim((string) $data['notes'])) : null;
            if ($refundAmount > 0 && ! empty($data['refund_reference'])) {
                $refStr = 'Ref. reembolso: ' . strip_tags(trim((string) $data['refund_reference']));
                $notes = $notes ? "{$notes} | {$refStr}" : $refStr;
            }

            $saleReturn = SaleReturn::create([
                'business_id' => $lockedSale->business_id,
                'sale_id' => $lockedSale->id,
                'customer_id' => $lockedSale->customer_id,
                'user_id' => $userId,
                'return_number' => $returnNumber,
                'type' => $type,
                'return_date' => $returnDate,
                'reason' => strip_tags(trim((string) $data['reason'])),
                'notes' => $notes,
                'returned_base' => $returnedBase,
                'returned_tax_iva' => $returnedTaxIva,
                'returned_total' => $returnedTotal,
                'exchange_base' => $exchangeBase,
                'exchange_tax_iva' => $exchangeTaxIva,
                'exchange_total' => $exchangeTotal,
                'credit_offset_amount' => $creditOffsetAmount,
                'refund_amount' => $refundAmount,
                'refund_method' => $refundMethod,
                'additional_payment_amount' => $additionalPaymentAmount,
                'additional_payment_method' => $additionalPaymentMethod,
                'additional_cash_received' => $additionalCashReceived,
                'additional_change_given' => $additionalChangeGiven,
                'status' => 'completed',
            ]);

            foreach ($resolvedAdditionalPayments as $payLine) {
                SaleReturnPayment::create([
                    'business_id' => $lockedSale->business_id,
                    'sale_return_id' => $saleReturn->id,
                    'method' => $payLine['method'],
                    'amount' => $payLine['amount'],
                    'reference' => $payLine['reference'],
                    'cash_received' => $payLine['cash_received'],
                    'change_given' => $payLine['change_given'],
                ]);
            }

            foreach ($resolvedReturnItems as $rItem) {
                SaleReturnItem::create([
                    'sale_return_id' => $saleReturn->id,
                    'sale_detail_id' => $rItem['detail']->id,
                    'product_id' => $rItem['product']->id,
                    'product_variant_id' => $rItem['detail']->product_variant_id,
                    'variant_label' => $rItem['detail']->display_variant_label,
                    'quantity' => $rItem['quantity'],
                    'unit_price' => $rItem['unit_price'],
                    'price_type' => $rItem['price_type'],
                    'tax_rate' => $rItem['tax_rate'],
                    'base_amount' => $rItem['base_amount'],
                    'tax_amount' => $rItem['tax_amount'],
                    'total_amount' => $rItem['total_amount'],
                    'restock_inventory' => $rItem['restock_inventory'],
                ]);

                if ($rItem['restock_inventory']) {
                    $this->inventoryService->restoreProductOrRecipeStock(
                        product: $rItem['product'],
                        quantityToRestore: $rItem['quantity'],
                        reason: "Devolución {$returnNumber} (Factura {$lockedSale->invoice_number})",
                        userId: $userId,
                        saleId: $lockedSale->id,
                        variantId: $rItem['detail']->product_variant_id
                    );
                }
            }

            foreach ($resolvedExchangeItems as $exItem) {
                SaleReturnExchangeItem::create([
                    'sale_return_id' => $saleReturn->id,
                    'product_id' => $exItem['product']->id,
                    'product_variant_id' => $exItem['variant']?->id,
                    'variant_label' => $exItem['variant']?->size_label,
                    'quantity' => $exItem['quantity'],
                    'unit_price' => $exItem['unit_price'],
                    'price_type' => $exItem['price_type'],
                    'subtotal' => $exItem['subtotal'],
                    'tax_rate' => $exItem['tax_rate'],
                    'base_amount' => $exItem['base_amount'],
                    'tax_amount' => $exItem['tax_amount'],
                    'total_amount' => $exItem['total_amount'],
                ]);

                $this->inventoryService->deductProductOrRecipeStock(
                    product: $exItem['product'],
                    quantitySold: $exItem['quantity'],
                    reason: "Cambio {$returnNumber} (Factura {$lockedSale->invoice_number})",
                    userId: $userId,
                    saleId: $lockedSale->id,
                    variantId: $exItem['variant']?->id
                );
            }

            return $saleReturn->load(['sale', 'customer', 'user', 'items.product', 'items.variant', 'exchangeItems.product', 'exchangeItems.variant', 'payments']);
        });
    }

    protected function normalizeMethod(string $method): string
    {
        $raw = strtolower(trim($method));
        if (in_array($raw, ['nequi', 'daviplata'], true)) {
            return 'transfer';
        }

        return $raw;
    }
}

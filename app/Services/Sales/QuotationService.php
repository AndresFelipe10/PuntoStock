<?php

namespace App\Services\Sales;

use App\Exceptions\Sales\InvalidSaleItemException;
use App\Exceptions\Sales\InvalidSalePaymentException;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class QuotationService
{
    public function __construct(
        protected SaleService $saleService
    ) {}

    /**
     * Genera un consecutivo único secuencial para cotizaciones por negocio.
     * Formato: COT-YYYYMM-XXXX (ej. COT-202611-0001).
     */
    public function generateQuotationNumber(int $businessId): string
    {
        $prefix = 'COT-' . now('America/Bogota')->format('Ym') . '-';

        $lastQuotation = Quotation::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('quotation_number', 'like', $prefix . '%')
            ->orderByRaw('LENGTH(quotation_number) DESC, quotation_number DESC')
            ->lockForUpdate()
            ->first();

        if ($lastQuotation && preg_match('/-(\d+)$/', $lastQuotation->quotation_number, $matches)) {
            $nextNumber = ((int) $matches[1]) + 1;
        } else {
            $nextNumber = 1;
        }

        return $prefix . str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Crea una nueva cotización/proforma sin afectar inventario ni contabilidad.
     *
     * @throws InvalidSaleItemException
     */
    public function createQuotation(array $data, int $businessId, int $userId): Quotation
    {
        return DB::transaction(function () use ($data, $businessId, $userId) {
            $business = Business::withoutGlobalScopes()->findOrFail($businessId);
            $allowVariants = $business->isRetail();
            $subtotal = 0.00;
            $resolvedItems = [];

            [$productsMap, $variantsMap] = ProductVariant::loadTransactionMaps(
                $data['items'],
                $businessId,
                lockForUpdate: false
            );

            foreach ($data['items'] as $item) {
                $product = $productsMap->get((int) ($item['product_id'] ?? 0));

                if (! $product || ! $product->is_active || $product->isRawMaterial()) {
                    throw new InvalidSaleItemException('Uno de los productos seleccionados no está disponible para cotización.');
                }

                try {
                    $variant = ProductVariant::resolveActiveForLineItem(
                        $product,
                        $item['product_variant_id'] ?? null,
                        $businessId,
                        $allowVariants,
                        $variantsMap
                    );
                } catch (\InvalidArgumentException $e) {
                    throw new InvalidSaleItemException($e->getMessage(), previous: $e);
                }

                $priceType = strtolower(trim((string) ($item['price_type'] ?? 'retail'))) ?: 'retail';
                if (! in_array($priceType, ['retail', 'wholesale'], true)) {
                    throw new InvalidSaleItemException("La tarifa '{$priceType}' no es válida.");
                }

                if ($priceType === 'wholesale') {
                    if ($business->isRestaurant()) {
                        throw new InvalidSaleItemException('La tarifa al por mayor aplica únicamente para comercios Retail.');
                    }
                    if (! $product->isStandard() || ! $product->hasWholesalePrice()) {
                        throw new InvalidSaleItemException("El producto {$product->name} no tiene configurado un precio al por mayor.");
                    }
                }

                $unitPrice = $product->resolveUnitPrice($priceType);
                $quantity = round((float) $item['quantity'], 3);
                $lineSubtotal = round($quantity * $unitPrice, 2);
                $subtotal = round($subtotal + $lineSubtotal, 2);

                $resolvedItems[] = [
                    'product' => $product,
                    'variant' => $variant,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'price_type' => $priceType,
                    'subtotal' => $lineSubtotal,
                ];
            }

            $discountPercentage = round((float) ($data['discount_percentage'] ?? 0), 2);
            $discount = round($subtotal * ($discountPercentage / 100), 2);

            $isVatResponsible = $business->isVatResponsible();
            $taxIncluded = $isVatResponsible ? (bool) ($business->tax_included ?? true) : true;
            $taxBase = 0.00;
            $taxIva = 0.00;
            $itemCount = count($resolvedItems);
            $runningLineDiscount = 0.00;

            foreach ($resolvedItems as $idx => &$resolved) {
                $lineGross = $resolved['subtotal'];
                if ($discount > 0 && $subtotal > 0) {
                    if ($idx === $itemCount - 1) {
                        $lineDiscount = round(max(0, $discount - $runningLineDiscount), 2);
                    } else {
                        $lineDiscount = round($lineGross * ($discountPercentage / 100), 2);
                        $runningLineDiscount = round($runningLineDiscount + $lineDiscount, 2);
                    }
                } else {
                    $lineDiscount = 0.00;
                }

                $lineNet = max(0, round($lineGross - $lineDiscount, 2));

                if ($isVatResponsible) {
                    $rate = $resolved['product']->effectiveTaxRate($business);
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

                $resolved['tax_rate'] = $rate;
                $resolved['base_amount'] = $lineBase;
                $resolved['tax_amount'] = $lineTax;

                $taxBase = round($taxBase + $lineBase, 2);
                $taxIva = round($taxIva + $lineTax, 2);
            }
            unset($resolved);

            $total = round($taxBase + $taxIva, 2);

            // Snapshot de cliente (preserva clientes nominales sin documento)
            $defaultName = config('sales.default_customer_name', 'CONSUMIDOR FINAL');
            $defaultDoc = config('sales.default_customer_document', '222222222222');

            $customerId = $data['customer_id'] ?? null;
            $customerName = null;
            $customerDocument = null;
            $customerPhone = ! empty($data['customer_phone']) ? trim((string) $data['customer_phone']) : null;

            if ($customerId !== null) {
                $customer = Customer::withoutGlobalScopes()
                    ->where('business_id', $businessId)
                    ->find($customerId);

                if ($customer) {
                    $rawDoc = $customer->document ?? $customer->identification_number;
                    $normName = strtoupper(trim((string) $customer->name));
                    if ($rawDoc === '222222222222' && ($normName === '' || $normName === 'CONSUMIDOR FINAL')) {
                        $customerId = null;
                        $customerName = $defaultName;
                        $customerDocument = $defaultDoc;
                    } else {
                        $customerId = $customer->id;
                        $customerName = $customer->name;
                        $customerDocument = filled($rawDoc) ? trim((string) $rawDoc) : null;
                        $customerPhone = $customerPhone ?: ($customer->phone ?: null);
                    }
                } else {
                    $customerId = null;
                }
            }

            if (! $customerName) {
                $candidate = ! empty($data['customer_name']) ? strip_tags(trim((string) $data['customer_name'])) : null;
                if ($candidate && mb_strtolower($candidate) !== 'consumidor final') {
                    $customerName = $candidate;
                    $customerDocument = ! empty($data['customer_document']) ? trim((string) $data['customer_document']) : null;
                } else {
                    $customerName = $defaultName;
                    $customerDocument = $defaultDoc;
                    $customerId = null;
                }
            }

            $quotationNumber = $this->generateQuotationNumber($businessId);
            $quotationDate = ! empty($data['quotation_date'])
                ? Carbon::parse($data['quotation_date'], 'America/Bogota')
                : now('America/Bogota');
            $validUntil = ! empty($data['valid_until'])
                ? Carbon::parse($data['valid_until'], 'America/Bogota')->toDateString()
                : $quotationDate->copy()->addDays(15)->toDateString();

            $quotation = Quotation::create([
                'business_id' => $businessId,
                'user_id' => $userId,
                'customer_id' => $customerId,
                'customer_name' => $customerName,
                'customer_document' => $customerDocument,
                'customer_phone' => $customerPhone,
                'quotation_number' => $quotationNumber,
                'quotation_date' => $quotationDate,
                'valid_until' => $validUntil,
                'status' => 'pending',
                'subtotal' => $subtotal,
                'discount' => $discount,
                'discount_percentage' => $discountPercentage,
                'tax_base' => $taxBase,
                'tax_iva' => $taxIva,
                'tax_included' => $taxIncluded,
                'total' => $total,
                'notes' => ! empty($data['notes']) ? strip_tags(trim((string) $data['notes'])) : null,
            ]);

            foreach ($resolvedItems as $resolved) {
                QuotationItem::create([
                    'quotation_id' => $quotation->id,
                    'product_id' => $resolved['product']->id,
                    'product_variant_id' => $resolved['variant']?->id,
                    'variant_label' => $resolved['variant']?->size_label,
                    'product_name' => $resolved['product']->name,
                    'product_sku' => $resolved['variant']?->sku ?? $resolved['product']->sku,
                    'quantity' => $resolved['quantity'],
                    'unit_price' => $resolved['unit_price'],
                    'price_type' => $resolved['price_type'],
                    'subtotal' => $resolved['subtotal'],
                    'tax_rate' => $resolved['tax_rate'],
                    'base_amount' => $resolved['base_amount'],
                    'tax_amount' => $resolved['tax_amount'],
                ]);
            }

            return $quotation->load(['items.product', 'items.variant', 'customer', 'user']);
        });
    }

    /**
     * Anula una cotización pendiente.
     *
     * @throws InvalidSaleItemException
     */
    public function cancelQuotation(Quotation $quotation): Quotation
    {
        return DB::transaction(function () use ($quotation) {
            $locked = Quotation::withoutGlobalScopes()
                ->where('business_id', $quotation->business_id)
                ->lockForUpdate()
                ->findOrFail($quotation->id);

            if ($locked->status === 'converted') {
                throw new InvalidSaleItemException('No es posible anular una cotización que ya fue convertida en venta.');
            }

            if ($locked->status === 'cancelled') {
                return $locked;
            }

            $locked->update(['status' => 'cancelled']);

            return $locked->fresh(['items.product', 'customer', 'user']);
        });
    }

    /**
     * Convierte atómicamente una cotización pendiente en una venta formal (contado o crédito).
     */
    public function convertToSale(Quotation $quotation, array $conversionData, int $userId): Sale
    {
        return DB::transaction(function () use ($quotation, $conversionData, $userId) {
            $locked = Quotation::withoutGlobalScopes()
                ->where('business_id', $quotation->business_id)
                ->lockForUpdate()
                ->with('items')
                ->findOrFail($quotation->id);

            if ($locked->status === 'converted') {
                throw new InvalidSaleItemException('Esta cotización ya fue convertida a venta anteriormente.');
            }

            if ($locked->status === 'cancelled') {
                throw new InvalidSaleItemException('No es posible convertir una cotización anulada.');
            }

            if ($locked->items->isEmpty()) {
                throw new InvalidSaleItemException('La cotización no contiene productos válidos.');
            }

            $customerId = array_key_exists('customer_id', $conversionData) && $conversionData['customer_id'] !== null
                ? $conversionData['customer_id']
                : $locked->customer_id;

            $isCredit = ! empty($conversionData['is_credit']);
            $quotationTotal = round((float) $locked->total, 2);
            $normalizedPayments = $this->normalizeConversionPayments($conversionData, $quotationTotal, $isCredit);

            $derivedPaymentMethod = $isCredit
                ? 'credit'
                : (count($normalizedPayments) > 1
                    ? 'mixed'
                    : ($normalizedPayments[0]['method'] ?? 'cash'));

            $saleData = [
                'sale_date' => $conversionData['sale_date'] ?? now('America/Bogota')->format('Y-m-d H:i:s'),
                'customer_id' => $customerId,
                'customer_name' => $customerId ? null : $locked->customer_name,
                'customer_document' => $customerId ? null : $locked->customer_document,
                'discount_percentage' => (float) ($locked->discount_percentage ?? 0),
                'is_credit' => $isCredit,
                'due_date' => $conversionData['due_date'] ?? null,
                'payment_method' => $derivedPaymentMethod,
                'payments' => $normalizedPayments,
                'notes' => ! empty($conversionData['notes'])
                    ? $conversionData['notes']
                    : "Convertida desde cotización {$locked->quotation_number}" . ($locked->notes ? " — {$locked->notes}" : ''),
                'items' => $locked->items->map(fn (QuotationItem $it) => [
                    'product_id' => $it->product_id,
                    'product_variant_id' => $it->product_variant_id,
                    'quantity' => $it->quantity,
                    'price_type' => $it->price_type ?? 'retail',
                ])->all(),
            ];

            $sale = $this->saleService->processSale(
                data: $saleData,
                businessId: $locked->business_id,
                userId: $userId
            );

            $locked->update([
                'status' => 'converted',
                'converted_sale_id' => $sale->id,
            ]);

            return $sale;
        });
    }

    /**
     * Normaliza y valida líneas de pago (multi-línea o formato legado) en la conversión COT → VTA.
     *
     * @return array<int, array{method: string, amount: float, reference: ?string, cash_received: ?float}>
     *
     * @throws InvalidSalePaymentException
     */
    protected function normalizeConversionPayments(array $conversionData, float $quotationTotal, bool $isCredit): array
    {
        $rawPayments = (! empty($conversionData['payments']) && is_array($conversionData['payments']))
            ? array_values($conversionData['payments'])
            : [];

        $normalized = [];

        if (! empty($rawPayments)) {
            $cashCount = 0;

            foreach ($rawPayments as $p) {
                if (! is_array($p)) {
                    throw new InvalidSalePaymentException('Formato inválido en las líneas de pago.');
                }

                $rawMethod = strtolower(trim((string) ($p['method'] ?? 'cash')));
                $reference = ! empty($p['reference']) ? strip_tags(trim((string) $p['reference'])) : null;

                if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                    if (empty($reference)) {
                        $reference = ucfirst($rawMethod);
                    }
                    $rawMethod = 'transfer';
                }

                if (! in_array($rawMethod, ['cash', 'card', 'transfer', 'other'], true)) {
                    throw new InvalidSalePaymentException("El método de pago '{$rawMethod}' no es válido.");
                }

                if ($reference !== null && mb_strlen($reference) > 60) {
                    $reference = mb_substr($reference, 0, 60);
                }

                $amt = round((float) ($p['amount'] ?? 0), 2);
                if ($amt <= 0) {
                    throw new InvalidSalePaymentException('Cada línea de pago debe tener un valor mayor a cero.');
                }

                $cashReceived = null;
                if ($rawMethod === 'cash') {
                    $cashCount++;
                    if ($cashCount > 1) {
                        throw new InvalidSalePaymentException('Solo se permite una línea de pago en efectivo.');
                    }

                    if (isset($p['cash_received']) && $p['cash_received'] !== '' && $p['cash_received'] !== null) {
                        $cashReceived = round((float) $p['cash_received'], 2);
                        if (($amt - $cashReceived) > 0.01) {
                            throw new InvalidSalePaymentException('El efectivo recibido no puede ser menor al monto asignado en efectivo.');
                        }
                    } else {
                        $cashReceived = $amt;
                    }
                }

                $normalized[] = [
                    'method' => $rawMethod,
                    'amount' => $amt,
                    'reference' => $reference,
                    'cash_received' => $cashReceived,
                ];
            }
        } else {
            // Fallback legado de 1 solo método
            $legacyMethod = strtolower(trim((string) ($conversionData['payment_method'] ?? 'cash')));
            $legacyRef = ! empty($conversionData['reference']) ? strip_tags(trim((string) $conversionData['reference'])) : null;

            if (in_array($legacyMethod, ['nequi', 'daviplata'], true)) {
                if (empty($legacyRef)) {
                    $legacyRef = ucfirst($legacyMethod);
                }
                $legacyMethod = 'transfer';
            }

            if ($isCredit) {
                $initialPaid = round((float) ($conversionData['initial_payment'] ?? 0), 2);
                if ($initialPaid > 0) {
                    if (! in_array($legacyMethod, ['cash', 'card', 'transfer', 'other'], true)) {
                        $legacyMethod = 'cash';
                    }

                    $cashReceived = null;
                    if ($legacyMethod === 'cash') {
                        $cashReceived = isset($conversionData['cash_received']) && $conversionData['cash_received'] !== '' && $conversionData['cash_received'] !== null
                            ? round((float) $conversionData['cash_received'], 2)
                            : $initialPaid;
                        if (($initialPaid - $cashReceived) > 0.01) {
                            throw new InvalidSalePaymentException('El efectivo recibido no puede ser menor al abono inicial.');
                        }
                    }

                    $normalized[] = [
                        'method' => $legacyMethod,
                        'amount' => $initialPaid,
                        'reference' => $legacyRef,
                        'cash_received' => $cashReceived,
                    ];
                }
            } else {
                if (! in_array($legacyMethod, ['cash', 'card', 'transfer', 'other'], true)) {
                    $legacyMethod = 'cash';
                }

                $cashReceived = null;
                if ($legacyMethod === 'cash') {
                    $cashReceived = isset($conversionData['cash_received']) && $conversionData['cash_received'] !== '' && $conversionData['cash_received'] !== null
                        ? round((float) $conversionData['cash_received'], 2)
                        : $quotationTotal;
                    if (($quotationTotal - $cashReceived) > 0.01) {
                        throw new InvalidSalePaymentException('El efectivo recibido no puede ser menor al total de la cotización.');
                    }
                }

                $normalized[] = [
                    'method' => $legacyMethod,
                    'amount' => $quotationTotal,
                    'reference' => $legacyRef,
                    'cash_received' => $cashReceived,
                ];
            }
        }

        $sum = round((float) collect($normalized)->sum('amount'), 2);

        if ($isCredit) {
            if ($sum > 0 && $sum >= ($quotationTotal - 0.01)) {
                throw new InvalidSalePaymentException('El abono inicial debe ser menor al total; para pago completo use modalidad Contado.');
            }
        } else {
            if (empty($normalized) || abs($sum - $quotationTotal) > 0.01) {
                throw new InvalidSalePaymentException('La suma de los medios de pago no coincide con el total de la cotización.');
            }
        }

        return $normalized;
    }

    /**
     * Construye mensaje corporativo de cotización para envío por WhatsApp.
     */
    public function buildWhatsAppMessage(Quotation $quotation, ?Business $business = null): string
    {
        $businessName = $business?->name ?? $quotation->business?->name ?? config('app.name', 'PuntoStock');
        $customerName = $quotation->display_customer_name;
        $totalFmt = number_format((float) $quotation->total, 0, ',', '.');
        $validFmt = $quotation->valid_until ? $quotation->valid_until->format('d/m/Y') : 'Por definir';

        $items = $quotation->relationLoaded('items') ? $quotation->items : $quotation->items()->get();
        $lines = $items->take(6)->map(function (QuotationItem $it) {
            $qty = fmod((float) $it->quantity, 1.0) == 0.0 ? (int) $it->quantity : $it->quantity;
            $sub = number_format((float) $it->subtotal, 0, ',', '.');

            return "• {$it->product_name} x{$qty}: \${$sub}";
        })->implode("\n");

        if ($items->count() > 6) {
            $extra = $items->count() - 6;
            $lines .= "\n• Y {$extra} artículo(s) adicional(es).";
        }

        return "Hola {$customerName}, te saludamos de {$businessName}. Te enviamos tu cotización {$quotation->quotation_number} por un valor total de \${$totalFmt} (vigente hasta el {$validFmt}):\n{$lines}\nQuedamos atentos para confirmar tu pedido.";
    }
}

<?php

namespace App\Http\Requests\Purchase;

use App\Enums\PaymentMethod;
use App\Http\Requests\Concerns\NormalizesCopMonetaryFields;
use App\Http\Requests\Concerns\ValidatesProductVariants;
use App\Models\Product;
use App\Models\Purchase;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePurchaseRequest extends FormRequest
{
    use NormalizesCopMonetaryFields;
    use ValidatesProductVariants;

    protected bool $usesPaymentsArray = false;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $business = app(TenantManager::class)->get();

        return $this->user() !== null
            && $business !== null
            && $this->user()->isCurrentAdmin();
    }

    /**
     * Normaliza montos COP, cantidades, líneas de pago y campos opcionales antes de validar.
     */
    protected function prepareForValidation(): void
    {
        $isCredit = filter_var($this->input('is_credit', false), FILTER_VALIDATE_BOOLEAN);

        $supplierInvoiceNumber = $this->input('supplier_invoice_number');
        $cleanInvoiceNumber = ($supplierInvoiceNumber !== null && trim((string) $supplierInvoiceNumber) !== '')
            ? mb_substr(strip_tags(trim((string) $supplierInvoiceNumber)), 0, 60)
            : null;

        $notes = $this->input('notes');
        $cleanNotes = ($notes !== null && trim((string) $notes) !== '')
            ? mb_substr(strip_tags(trim((string) $notes)), 0, 1000)
            : null;

        $dueDate = $this->input('due_date');
        $cleanDueDate = ($isCredit && $dueDate !== null && trim((string) $dueDate) !== '')
            ? trim((string) $dueDate)
            : null;

        $purchaseDate = $this->input('purchase_date');
        $cleanPurchaseDate = ($purchaseDate !== null && trim((string) $purchaseDate) !== '')
            ? trim((string) $purchaseDate)
            : null;

        $rawItems = $this->input('items', []);
        $normalizedItems = [];
        if (is_array($rawItems)) {
            foreach ($rawItems as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $unitCost = $this->normalizePurchaseUnitCost($item['unit_cost'] ?? null);

                $rawNewSalePrice = $item['new_sale_price'] ?? null;
                $newSalePrice = null;
                if ($rawNewSalePrice !== null && trim((string) $rawNewSalePrice) !== '') {
                    $normSalePrice = $this->normalizeCopMoney($rawNewSalePrice);
                    $newSalePrice = is_numeric($normSalePrice) ? (float) $normSalePrice : $rawNewSalePrice;
                }

                $rawNewWholesalePrice = $item['new_wholesale_price'] ?? null;
                $newWholesalePrice = null;
                if ($rawNewWholesalePrice !== null && trim((string) $rawNewWholesalePrice) !== '') {
                    $normWholesalePrice = $this->normalizeCopMoney($rawNewWholesalePrice);
                    $newWholesalePrice = is_numeric($normWholesalePrice) ? (float) $normWholesalePrice : $rawNewWholesalePrice;
                }

                $rawTaxRate = $item['tax_rate'] ?? 0;
                $normTaxRate = is_numeric($rawTaxRate)
                    ? (int) round((float) $rawTaxRate)
                    : $rawTaxRate;

                $rawQty = $item['quantity'] ?? null;
                $qty = is_string($rawQty) ? str_replace(',', '.', trim($rawQty)) : $rawQty;

                $normalizedItems[] = [
                    'product_id' => $item['product_id'] ?? null,
                    'product_variant_id' => $this->normalizeLineItemVariantId($item['product_variant_id'] ?? null),
                    'quantity' => is_numeric($qty) ? (float) $qty : $rawQty,
                    'unit_cost' => $unitCost,
                    'tax_rate' => $normTaxRate,
                    'new_sale_price' => $newSalePrice,
                    'new_wholesale_price' => $newWholesalePrice,
                ];
            }
        }

        // Normalización de pagos
        $rawPayments = $this->input('payments');
        $initialMode = $this->input('initial_payment_mode');
        $normalizedPayments = [];

        if (! ($isCredit && $initialMode === 'none')) {
            if (is_array($rawPayments) && count($rawPayments) > 0) {
                foreach ($rawPayments as $line) {
                    if (! is_array($line)) {
                        continue;
                    }

                    $rawAmt = $line['amount'] ?? null;
                    $lineAmount = null;
                    if ($rawAmt !== null && trim((string) $rawAmt) !== '') {
                        $normAmt = $this->normalizeCopMoney($rawAmt);
                        $lineAmount = is_numeric($normAmt) ? (float) $normAmt : $rawAmt;
                    }

                    // Si en crédito envían una línea vacía en $0, omitirla
                    if ($isCredit && ($lineAmount === null || (is_numeric($lineAmount) && (float) $lineAmount <= 0))) {
                        continue;
                    }

                    $rawMethod = strtolower(trim((string) ($line['method'] ?? 'cash')));
                    $ref = $line['reference'] ?? null;
                    if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                        if (empty($ref)) {
                            $ref = ucfirst($rawMethod);
                        }
                        $rawMethod = 'transfer';
                    }

                    $cleanRef = ($ref !== null && trim((string) $ref) !== '' && $rawMethod !== 'cash')
                        ? mb_substr(strip_tags(trim((string) $ref)), 0, 60)
                        : null;

                    $normalizedPayments[] = [
                        'method' => $rawMethod,
                        'amount' => $lineAmount,
                        'reference' => $cleanRef,
                    ];
                }
            } elseif ($this->filled('method')) {
                $rawMethod = strtolower(trim((string) $this->input('method', 'cash')));
                $ref = $this->input('reference');
                if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                    if (empty($ref)) {
                        $ref = ucfirst($rawMethod);
                    }
                    $rawMethod = 'transfer';
                }

                $rawAmt = $this->input('paid_amount');
                $lineAmount = null;
                if ($rawAmt !== null && trim((string) $rawAmt) !== '') {
                    $normAmt = $this->normalizeCopMoney($rawAmt);
                    $lineAmount = is_numeric($normAmt) ? (float) $normAmt : $rawAmt;
                }

                if (! $isCredit || (is_numeric($lineAmount) && (float) $lineAmount > 0)) {
                    $cleanRef = ($ref !== null && trim((string) $ref) !== '' && $rawMethod !== 'cash')
                        ? mb_substr(strip_tags(trim((string) $ref)), 0, 60)
                        : null;

                    $normalizedPayments[] = [
                        'method' => $rawMethod,
                        'amount' => $lineAmount,
                        'reference' => $cleanRef,
                    ];
                }
            }
        }

        $this->usesPaymentsArray = count($normalizedPayments) > 0;

        $this->merge([
            'is_credit' => $isCredit,
            'cost_update_mode' => $this->input('cost_update_mode', 'weighted_average'),
            'supplier_invoice_number' => $cleanInvoiceNumber,
            'purchase_date' => $cleanPurchaseDate,
            'due_date' => $cleanDueDate,
            'notes' => $cleanNotes,
            'items' => $normalizedItems,
            'payments' => $normalizedPayments,
        ]);
    }

    /**
     * Normaliza costos unitarios aceptando hasta 6 decimales reales para insumos (g/ml)
     * o separadores de miles COP (ej. "12.500", "1.250.000").
     */
    protected function normalizePurchaseUnitCost(mixed $value): mixed
    {
        if ($value === null || $value === '' || is_int($value) || is_float($value)) {
            return $value;
        }

        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);
        // Decimales explícitos de 4 a 6 dígitos con punto (p. ej. costo/gramo "12.5000")
        if (preg_match('/^\d+\.\d{4,6}$/', $trimmed)) {
            return (float) $trimmed;
        }

        $normalized = $this->normalizeCopMoney($trimmed);

        return is_numeric($normalized) ? (float) $normalized : $value;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        $businessId = app(TenantManager::class)->id();

        $paymentRules = $this->boolean('is_credit')
            ? ['nullable', 'array', 'max:5']
            : ['required', 'array', 'min:1', 'max:5'];

        return [
            'supplier_id' => [
                'required',
                'integer',
                Rule::exists('suppliers', 'id')->where('business_id', $businessId),
            ],
            'supplier_invoice_number' => ['nullable', 'string', 'max:60'],
            'purchase_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'is_credit' => ['required', 'boolean'],
            'cost_update_mode' => ['required', Rule::in(['weighted_average', 'last_cost', 'keep_current'])],
            'notes' => ['nullable', 'string', 'max:1000'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')->where(function ($query) use ($businessId) {
                    $query->where('business_id', $businessId)
                        ->where(function ($q) {
                            $q->whereNull('product_type')
                                ->orWhereIn('product_type', ['standard', 'raw_material']);
                        });
                }),
            ],
            'items.*.product_variant_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['required', 'integer', Rule::in([0, 5, 19])],
            'items.*.new_sale_price' => ['nullable', 'numeric', 'gt:0'],
            'items.*.new_wholesale_price' => ['nullable', 'numeric', 'gt:0', 'max:999999999.99'],

            'payments' => $paymentRules,
            'payments.*.method' => ['required_with:payments', Rule::in(PaymentMethod::values())],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'gt:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:60'],
        ];
    }

    /**
     * Validaciones cruzadas de factura duplicada, líneas de efectivo y cuadre financiero.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $businessId = app(TenantManager::class)->id();
            $supplierId = (int) $this->input('supplier_id', 0);
            $invoiceNumber = $this->input('supplier_invoice_number');

            if ($businessId && $supplierId > 0 && filled($invoiceNumber)) {
                $duplicateExists = Purchase::withoutGlobalScopes()
                    ->where('business_id', $businessId)
                    ->where('supplier_id', $supplierId)
                    ->where('status', 'completed')
                    ->whereRaw('LOWER(TRIM(supplier_invoice_number)) = ?', [mb_strtolower(trim((string) $invoiceNumber))])
                    ->exists();

                if ($duplicateExists) {
                    $validator->errors()->add(
                        'supplier_invoice_number',
                        "Ya existe una compra activa registrada para este proveedor con la factura N° {$invoiceNumber}."
                    );
                }
            }

            // Calcular total esperado y validar consistencia de precios opcionales
            $items = $this->input('items', []);
            $business = app(TenantManager::class)->get();
            $isRestaurant = $business?->isRestaurant() ?? false;
            $prodIds = is_array($items) ? collect($items)->pluck('product_id')->filter()->unique() : collect();
            $resolvedBusinessId = (int) ($businessId ?? $business?->id ?? session('current_business_id'));
            $productsMap = $prodIds->isNotEmpty()
                ? Product::withoutGlobalScopes()->where('business_id', $resolvedBusinessId)->whereIn('id', $prodIds)->get()->keyBy('id')
                : collect();
            $variantsMap = is_array($items)
                ? $this->loadLineItemVariantsMap($items, $resolvedBusinessId)
                : collect();

            $expectedTotal = 0.0;
            if (is_array($items)) {
                foreach ($items as $idx => $item) {
                    $qty = is_numeric($item['quantity'] ?? null) ? (float) $item['quantity'] : 0.0;
                    $cost = is_numeric($item['unit_cost'] ?? null) ? (float) $item['unit_cost'] : 0.0;
                    $rate = is_numeric($item['tax_rate'] ?? null) ? (float) $item['tax_rate'] : 0.0;
                    $base = round($qty * $cost, 2);
                    $tax = round($base * ($rate / 100), 2);
                    $expectedTotal += round($base + $tax, 2);

                    $prod = $productsMap->get($item['product_id'] ?? 0);
                    $this->validateLineItemVariant(
                        $validator,
                        "items.{$idx}.product_variant_id",
                        $prod,
                        $item['product_variant_id'] ?? null,
                        $variantsMap,
                        $resolvedBusinessId,
                        $isRestaurant
                    );

                    if (isset($item['new_wholesale_price']) && is_numeric($item['new_wholesale_price']) && (float) $item['new_wholesale_price'] > 0) {
                        if (! $isRestaurant && $prod && $prod->isStandard()) {
                            $effectiveSale = (isset($item['new_sale_price']) && is_numeric($item['new_sale_price']) && (float) $item['new_sale_price'] > 0)
                                ? (float) $item['new_sale_price']
                                : (float) $prod->sale_price;
                            if ((float) $item['new_wholesale_price'] > $effectiveSale) {
                                $validator->errors()->add(
                                    "items.{$idx}.new_wholesale_price",
                                    "El nuevo precio al por mayor de '{$prod->name}' no puede superar su precio al detal."
                                );
                            }
                        }
                    }
                }
            }
            $expectedTotal = round($expectedTotal, 2);

            if ($expectedTotal <= 0 && ! $validator->errors()->has('items')) {
                $validator->errors()->add('items', 'El total de la compra debe ser mayor a cero.');
            }

            $payments = $this->input('payments', []);
            if (! is_array($payments)) {
                return;
            }

            $cashLinesCount = 0;
            $paymentsSum = 0.0;

            foreach ($payments as $line) {
                $method = $line['method'] ?? '';
                if ($method === 'cash') {
                    $cashLinesCount++;
                }
                if (is_numeric($line['amount'] ?? null)) {
                    $paymentsSum += (float) $line['amount'];
                }
            }

            $paymentsSum = round($paymentsSum, 2);

            if ($cashLinesCount > 1) {
                $validator->errors()->add('payments', 'Solo se permite una línea en efectivo por comprobante de pago.');
            }

            $isCredit = $this->boolean('is_credit');

            if (! $isCredit && $expectedTotal > 0 && abs($paymentsSum - $expectedTotal) > 0.01) {
                $validator->errors()->add(
                    'payments',
                    'En compras de contado, la suma de los pagos debe coincidir exactamente con el total de la factura.'
                );
            }

            if ($isCredit && ($paymentsSum - $expectedTotal) > 0.01) {
                $validator->errors()->add(
                    'payments',
                    'El abono inicial no puede superar el total de la factura de compra.'
                );
            }
        });
    }

    public function messages(): array
    {
        return [
            'supplier_id.required' => 'Debes seleccionar un proveedor.',
            'supplier_id.exists' => 'El proveedor seleccionado no pertenece a este negocio.',
            'cost_update_mode.required' => 'Debes elegir una política de actualización de costos.',
            'cost_update_mode.in' => 'La política de actualización de costos seleccionada no es válida.',
            'items.required' => 'Debes agregar al menos un producto o insumo a la compra.',
            'items.min' => 'Debes agregar al menos un producto o insumo a la compra.',
            'items.*.product_id.exists' => 'Uno de los ítems seleccionados no existe, pertenece a otro negocio o es un plato preparado.',
            'items.*.quantity.gt' => 'La cantidad comprada debe ser mayor a cero.',
            'items.*.unit_cost.min' => 'El costo unitario no puede ser negativo.',
            'items.*.tax_rate.in' => 'La tarifa de IVA debe ser 0%, 5% o 19%.',
            'items.*.new_sale_price.gt' => 'El nuevo precio de venta debe ser mayor a cero.',
            'items.*.new_wholesale_price.gt' => 'El nuevo precio al por mayor debe ser mayor a cero.',
            'payments.required' => 'Debes ingresar al menos un medio de pago para compras de contado.',
            'payments.min' => 'Debes ingresar al menos un medio de pago.',
            'payments.max' => 'Se permiten máximo 5 líneas de pago por comprobante.',
            'payments.*.method.in' => 'Uno de los métodos de pago seleccionados no es válido.',
            'payments.*.amount.gt' => 'Cada línea de pago debe tener un valor mayor a cero.',
        ];
    }
}

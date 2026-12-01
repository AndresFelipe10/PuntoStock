<?php

namespace App\Http\Requests\Sale;

use App\Enums\PaymentMethod;
use App\Http\Requests\Concerns\NormalizesCopMonetaryFields;
use App\Http\Requests\Concerns\ValidatesProductVariants;
use App\Models\Product;
use App\Models\SaleReturn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreSaleReturnRequest extends FormRequest
{
    use NormalizesCopMonetaryFields;
    use ValidatesProductVariants;

    public function authorize(): bool
    {
        return Gate::allows('create', SaleReturn::class);
    }

    public function rules(): array
    {
        $businessId = session('current_business_id');

        return [
            'type' => ['required', Rule::in(['return', 'exchange'])],
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'return_date' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_detail_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0', 'max:99999'],
            'items.*.restock_inventory' => ['nullable', 'boolean'],
            'exchange_items' => ['nullable', 'array'],
            'exchange_items.*.product_id' => [
                'required_with:exchange_items.*',
                Rule::exists('products', 'id')->where('business_id', $businessId),
            ],
            'exchange_items.*.product_variant_id' => ['nullable', 'integer'],
            'exchange_items.*.quantity' => ['required_with:exchange_items.*', 'numeric', 'min:0.001', 'max:99999'],
            'exchange_items.*.price_type' => ['nullable', Rule::in(['retail', 'wholesale'])],
            'refund_method' => ['nullable', Rule::in(['cash', 'transfer', 'card', 'other'])],
            'refund_reference' => ['nullable', 'string', 'max:60'],
            'additional_payment_method' => ['nullable', Rule::in(['cash', 'transfer', 'card', 'other', 'mixed'])],
            'additional_cash_received' => ['nullable', 'numeric', 'min:0'],
            'additional_payments' => ['nullable', 'array', 'min:1', 'max:5'],
            'additional_payments.*.method' => ['required_with:additional_payments.*', Rule::in(PaymentMethod::values())],
            'additional_payments.*.amount' => ['required_with:additional_payments.*', 'numeric', 'gt:0'],
            'additional_payments.*.reference' => ['nullable', 'string', 'max:60'],
            'additional_payments.*.cash_received' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    protected function sanitizeCurrency(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = $this->normalizeCopMoney($value);

        return is_numeric($normalized) ? (float) $normalized : null;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('items') && is_array($this->input('items'))) {
            $filtered = [];
            foreach ($this->input('items') as $item) {
                $qty = (float) ($item['quantity'] ?? 0);
                if ($qty > 0) {
                    $item['restock_inventory'] = isset($item['restock_inventory'])
                        ? filter_var($item['restock_inventory'], FILTER_VALIDATE_BOOLEAN)
                        : false;
                    $filtered[] = $item;
                }
            }
            $this->merge(['items' => $filtered]);
        }

        if ($this->has('exchange_items') && is_array($this->input('exchange_items'))) {
            $filteredEx = [];
            foreach ($this->input('exchange_items') as $ex) {
                if ((float) ($ex['quantity'] ?? 0) > 0 && ! empty($ex['product_id'])) {
                    $pt = isset($ex['price_type']) && trim((string) $ex['price_type']) !== ''
                        ? strtolower(trim((string) $ex['price_type']))
                        : 'retail';
                    $ex['price_type'] = $pt;
                    $ex['product_variant_id'] = $this->normalizeLineItemVariantId($ex['product_variant_id'] ?? null);
                    $filteredEx[] = $ex;
                }
            }
            $this->merge(['exchange_items' => $filteredEx]);
        }

        if ($this->filled('refund_method')) {
            $rawRefMethod = strtolower(trim((string) $this->input('refund_method')));
            if (in_array($rawRefMethod, ['nequi', 'daviplata'], true)) {
                $this->merge(['refund_method' => 'transfer']);
                if (! $this->filled('refund_reference')) {
                    $this->merge(['refund_reference' => ucfirst($rawRefMethod)]);
                }
            } else {
                $this->merge(['refund_method' => $rawRefMethod]);
            }
        }

        if ($this->filled('refund_reference')) {
            $refClean = mb_substr(strip_tags(trim((string) $this->input('refund_reference'))), 0, 60);
            $this->merge(['refund_reference' => $refClean !== '' ? $refClean : null]);
        }

        if ($this->filled('additional_payment_method')) {
            $rawAddMethod = strtolower(trim((string) $this->input('additional_payment_method')));
            if (in_array($rawAddMethod, ['nequi', 'daviplata'], true)) {
                $this->merge([
                    'additional_payment_method' => 'transfer',
                    'additional_cash_received' => null,
                ]);
            } elseif ($rawAddMethod !== 'cash') {
                $this->merge([
                    'additional_payment_method' => $rawAddMethod,
                    'additional_cash_received' => null,
                ]);
            } else {
                $this->merge([
                    'additional_payment_method' => 'cash',
                    'additional_cash_received' => $this->filled('additional_cash_received')
                        ? $this->sanitizeCurrency($this->input('additional_cash_received'))
                        : null,
                ]);
            }
        } elseif ($this->has('additional_cash_received')) {
            $this->merge([
                'additional_cash_received' => $this->filled('additional_cash_received')
                    ? $this->sanitizeCurrency($this->input('additional_cash_received'))
                    : null,
            ]);
        }

        if ($this->has('additional_payments') && is_array($this->input('additional_payments'))) {
            $cleanedPayments = [];
            foreach ($this->input('additional_payments') as $p) {
                if (! is_array($p)) {
                    continue;
                }

                $rawMethod = strtolower(trim((string) ($p['method'] ?? 'cash')));
                $cleanRef = isset($p['reference']) ? mb_substr(strip_tags(trim((string) $p['reference'])), 0, 60) : '';
                if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                    $p['method'] = 'transfer';
                    if ($cleanRef === '') {
                        $cleanRef = ucfirst($rawMethod);
                    }
                } else {
                    $p['method'] = $rawMethod;
                }
                $p['reference'] = $cleanRef !== '' ? $cleanRef : null;

                if (isset($p['amount'])) {
                    $p['amount'] = $this->sanitizeCurrency($p['amount']) ?? 0;
                }

                // Saneamiento estricto: efectivo recibido aplica únicamente a líneas de Efectivo
                if ($p['method'] !== 'cash') {
                    $p['cash_received'] = null;
                } else {
                    $p['cash_received'] = (isset($p['cash_received']) && $p['cash_received'] !== '' && $p['cash_received'] !== null)
                        ? $this->sanitizeCurrency($p['cash_received'])
                        : null;
                }

                $cleanedPayments[] = $p;
            }
            $this->merge(['additional_payments' => $cleanedPayments]);
        }
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->input('type') === 'exchange') {
                $exItems = $this->input('exchange_items', []);
                if (! is_array($exItems) || count($exItems) === 0) {
                    $validator->errors()->add('exchange_items', 'Para un cambio de mercancía debes agregar al menos un producto nuevo.');
                } else {
                    $business = app(\App\Services\Tenant\TenantManager::class)->get()
                        ?? \App\Models\Business::find(session('current_business_id'));
                    $isRestaurant = $business?->isRestaurant() ?? false;

                    $resolvedBusinessId = (int) ($business?->id ?? session('current_business_id'));
                    $prodIds = collect($exItems)->pluck('product_id')->unique();
                    $productsMap = Product::whereIn('id', $prodIds)->get()->keyBy('id');
                    $variantsMap = $this->loadLineItemVariantsMap($exItems, $resolvedBusinessId);
                    foreach ($exItems as $i => $ex) {
                        $pid = $ex['product_id'] ?? null;
                        $prod = $pid ? $productsMap->get($pid) : null;
                        if ($prod && $prod->product_type === 'raw_material') {
                            $validator->errors()->add("exchange_items.{$i}.product_id", 'Un insumo no puede entregarse como cambio comercial.');
                            continue;
                        }
                        $this->validateLineItemVariant(
                            $validator,
                            "exchange_items.{$i}.product_variant_id",
                            $prod,
                            $ex['product_variant_id'] ?? null,
                            $variantsMap,
                            $resolvedBusinessId,
                            $isRestaurant
                        );
                        if (($ex['price_type'] ?? 'retail') === 'wholesale') {
                            if ($isRestaurant) {
                                $validator->errors()->add("exchange_items.{$i}.price_type", 'La tarifa al por mayor aplica únicamente para comercios Retail.');
                            } elseif ($prod && (! $prod->isStandard() || ! $prod->hasWholesalePrice())) {
                                $validator->errors()->add("exchange_items.{$i}.price_type", "El producto '{$prod->name}' no tiene configurado un precio al por mayor.");
                            }
                        }
                    }
                }
            }

            $additionalPayments = $this->input('additional_payments');
            if (is_array($additionalPayments) && count($additionalPayments) > 0) {
                $cashCount = 0;
                foreach ($additionalPayments as $index => $payment) {
                    $method = $payment['method'] ?? '';
                    $amount = (float) ($payment['amount'] ?? 0);

                    if ($method === 'cash') {
                        $cashCount++;
                        if (isset($payment['cash_received']) && $payment['cash_received'] !== '' && $payment['cash_received'] !== null) {
                            $cashReceived = (float) $payment['cash_received'];
                            if (($amount - $cashReceived) > 0.01) {
                                $validator->errors()->add(
                                    "additional_payments.{$index}.cash_received",
                                    'El efectivo recibido debe ser mayor o igual al monto asignado en efectivo.'
                                );
                            }
                        }
                    }
                }

                if ($cashCount > 1) {
                    $validator->errors()->add('additional_payments', 'Solo se permite una línea de pago con método Efectivo.');
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Debes indicar el motivo de la devolución o cambio.',
            'items.required' => 'Debes seleccionar al menos un producto y cantidad a devolver.',
            'items.min' => 'Debes seleccionar al menos un producto y cantidad a devolver.',
            'additional_payments.max' => 'Se permiten máximo 5 líneas de pago para cubrir el excedente.',
        ];
    }
}

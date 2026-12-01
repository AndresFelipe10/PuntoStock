<?php

namespace App\Http\Requests\Sale;

use App\Http\Requests\Concerns\NormalizesCopMonetaryFields;
use App\Http\Requests\Concerns\ValidatesProductVariants;
use App\Models\Product;
use App\Models\Quotation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreQuotationRequest extends FormRequest
{
    use NormalizesCopMonetaryFields;
    use ValidatesProductVariants;

    public function authorize(): bool
    {
        return Gate::allows('create', Quotation::class);
    }

    public function rules(): array
    {
        $businessId = session('current_business_id');

        return [
            'quotation_date' => ['nullable', 'date'],
            'valid_until' => ['required', 'date', 'after_or_equal:today'],
            'customer_id' => [
                'nullable',
                Rule::exists('customers', 'id')->where('business_id', $businessId),
            ],
            'customer_name' => ['nullable', 'string', 'max:150'],
            'customer_document' => ['nullable', 'string', 'max:30'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'discount_percentage' => ['required', 'numeric', 'between:0,100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [
                'required',
                Rule::exists('products', 'id')->where('business_id', $businessId),
            ],
            'items.*.product_variant_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:99999'],
            'items.*.price_type' => ['nullable', Rule::in(['retail', 'wholesale'])],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('customer_id') && ($this->input('customer_id') === '' || $this->input('customer_id') === 'null')) {
            $this->merge(['customer_id' => null]);
        }

        if (! $this->filled('discount_percentage')) {
            $this->merge(['discount_percentage' => 0]);
        }

        if ($this->has('items') && is_array($this->input('items'))) {
            $normalizedItems = [];
            foreach ($this->input('items') as $it) {
                if (is_array($it)) {
                    $pt = isset($it['price_type']) && trim((string) $it['price_type']) !== ''
                        ? strtolower(trim((string) $it['price_type']))
                        : 'retail';
                    $it['price_type'] = $pt;
                    $it['product_variant_id'] = $this->normalizeLineItemVariantId($it['product_variant_id'] ?? null);
                }
                $normalizedItems[] = $it;
            }
            $this->merge(['items' => $normalizedItems]);
        }
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $items = $this->input('items', []);
            if (is_array($items) && count($items) > 0) {
                $business = app(\App\Services\Tenant\TenantManager::class)->get()
                    ?? \App\Models\Business::find(session('current_business_id'));
                $isRestaurant = $business?->isRestaurant() ?? false;

                $productIds = collect($items)->pluck('product_id')->filter()->unique();
                if ($productIds->isNotEmpty()) {
                    $resolvedBusinessId = (int) ($business?->id ?? session('current_business_id'));
                    $productsMap = Product::whereIn('id', $productIds)->get()->keyBy('id');
                    $variantsMap = $this->loadLineItemVariantsMap($items, $resolvedBusinessId);

                    foreach ($items as $index => $item) {
                        $pid = $item['product_id'] ?? null;
                        $prod = $pid ? $productsMap->get($pid) : null;
                        if ($prod && $prod->product_type === 'raw_material') {
                            $validator->errors()->add(
                                "items.{$index}.product_id",
                                "El producto '{$prod->name}' es un insumo y no puede cotizarse."
                            );
                            continue;
                        }
                        $this->validateLineItemVariant(
                            $validator,
                            "items.{$index}.product_variant_id",
                            $prod,
                            $item['product_variant_id'] ?? null,
                            $variantsMap,
                            $resolvedBusinessId,
                            $isRestaurant
                        );
                        if (($item['price_type'] ?? 'retail') === 'wholesale') {
                            if ($isRestaurant) {
                                $validator->errors()->add("items.{$index}.price_type", 'La tarifa al por mayor aplica únicamente para comercios Retail.');
                            } elseif ($prod && (! $prod->isStandard() || ! $prod->hasWholesalePrice())) {
                                $validator->errors()->add("items.{$index}.price_type", "El producto '{$prod->name}' no tiene configurado un precio al por mayor.");
                            }
                        }
                    }
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Debe agregar al menos un producto a la cotización.',
            'items.min' => 'Debe agregar al menos un producto a la cotización.',
            'valid_until.required' => 'La fecha de vigencia es obligatoria.',
            'valid_until.after_or_equal' => 'La fecha de vigencia debe ser hoy o posterior.',
        ];
    }
}

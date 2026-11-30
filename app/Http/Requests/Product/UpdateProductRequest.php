<?php

namespace App\Http\Requests\Product;

use App\Http\Requests\Concerns\NormalizesCopMonetaryFields;
use App\Models\Product;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    use NormalizesCopMonetaryFields;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $product = $this->route('product');

        return $this->user()->can('update', $product);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $tenant = app(TenantManager::class)->get();
        $tenantId = $tenant?->id ?? app(TenantManager::class)->id();
        $isRestaurant = $tenant?->isRestaurant();
        $product = $this->route('product');

        return [
            'name' => ['required', 'string', 'max:255'],
            'product_type' => ['nullable', 'string', Rule::in(['standard', 'raw_material', 'dish'])],
            'base_unit' => ['nullable', 'string', Rule::in(['unit', 'gram', 'milliliter'])],
            'sku' => [
                $isRestaurant ? 'nullable' : 'required',
                'string',
                'max:50',
                Rule::unique('products', 'sku')
                    ->where('business_id', $tenantId)
                    ->ignore($product->id),
            ],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where('business_id', $tenantId),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'cost_price' => [($isRestaurant && $this->input('product_type', $product?->product_type ?? 'dish') === 'dish') ? 'nullable' : 'required_without:purchase_price', 'numeric', 'min:0'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'sale_price' => [$this->input('product_type', $product?->product_type) === 'raw_material' ? 'nullable' : 'required', 'numeric', 'min:0'],
            'wholesale_price' => ['nullable', 'numeric', 'gt:0', 'lte:sale_price', 'max:999999999.99'],
            'wholesale_min_qty' => ['nullable', 'numeric', 'min:2', 'max:999999'],
            'tax_rate' => ['nullable', 'numeric', Rule::in([0, 5, 19])],
            'stock' => [($isRestaurant && $this->input('product_type', $product?->product_type ?? 'dish') === 'dish') ? 'nullable' : 'required', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,3})?$/'],
            'initial_stock' => ['nullable', 'numeric', 'min:0'],
            'cost_per_unit' => ['nullable', 'numeric', 'min:0'],
            'cost_reference_qty' => ['nullable', 'numeric', 'min:0.001'],
            'cost_reference_label' => ['nullable', 'string', 'max:50'],
            'cost_reference_preset' => ['nullable', 'string', 'max:50'],
            'min_stock' => [($isRestaurant && $this->input('product_type', $product?->product_type ?? 'dish') === 'dish') ? 'nullable' : 'required', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,3})?$/'],
            'is_active' => ['nullable', 'boolean'],
            'recipe_items' => ['nullable', 'array'],
            'recipe_items.*.ingredient_id' => ['required_with:recipe_items', 'integer'],
            'recipe_items.*.quantity' => ['required_with:recipe_items', 'numeric', 'min:0.001'],
            'recipe_items.*.unit' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $recipeItems = $this->input('recipe_items');
            if (!is_array($recipeItems)) {
                return;
            }

            $tenant = app(TenantManager::class)->get();
            $tenantId = $tenant?->id ?? app(TenantManager::class)->id();
            $currentProduct = $this->route('product');

            foreach ($recipeItems as $index => $item) {
                if (empty($item['ingredient_id'])) {
                    continue;
                }

                $ingredientId = (int) $item['ingredient_id'];

                if ($currentProduct && $ingredientId === (int) $currentProduct->id) {
                    $validator->errors()->add("recipe_items.{$index}.ingredient_id", "Un producto no puede ser insumo de su propia receta.");
                    continue;
                }

                $ingredient = Product::where('id', $ingredientId)
                    ->where('business_id', $tenantId)
                    ->first();

                if (!$ingredient) {
                    $validator->errors()->add("recipe_items.{$index}.ingredient_id", "El insumo seleccionado no existe o no pertenece a su negocio.");
                    continue;
                }

                if ($ingredient->isDish()) {
                    $validator->errors()->add("recipe_items.{$index}.ingredient_id", "Un plato de carta no puede ser insumo de otra receta.");
                }
            }
        });
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $tenant = app(TenantManager::class)->get();
        $isRestaurant = $tenant?->isRestaurant();
        $product = $this->route('product');

        $sku = $this->input('sku');
        if (is_string($sku)) {
            $sku = trim($sku);
        }
        if (empty($sku)) {
            $sku = $product?->sku;
        }

        $productType = $this->input('product_type') ?: ($product?->product_type ?? 'standard');

        $rawCost = $this->input('cost_price') 
            ?? ($productType === 'raw_material' ? $this->input('cost_price_raw') : $this->input('cost_price_standard'))
            ?? $this->input('purchase_price');
        $normalizedCost = $this->normalizeCopMoney($rawCost);
        $normalizedSale = $this->normalizeCopMoney($this->input('sale_price'));

        $finalCost = $normalizedCost !== null && $normalizedCost !== ''
            ? $normalizedCost
            : ($isRestaurant ? ($product?->cost_price ?? '0.00') : $product?->cost_price);

        if ($productType === 'raw_material' && ($normalizedSale === null || $normalizedSale === '')) {
            $normalizedSale = 0.00;
        }

        $inputStock = $this->input('stock') 
            ?? ($productType === 'raw_material' ? $this->input('stock_raw') : $this->input('stock_standard'));
        $stock = $isRestaurant && ($inputStock === null || $inputStock === '') ? ($product?->stock ?? '0') : $inputStock;
        $initialStock = $product?->initial_stock
            ?? ($this->input('initial_stock') !== null && $this->input('initial_stock') !== '' ? (float) $this->input('initial_stock') : (float) $stock);

        // Determinación de unidad base y referencia de costo
        $baseUnit = $this->input('base_unit') 
            ?? ($productType === 'raw_material' ? $this->input('raw_base_unit') : null)
            ?: ($product?->base_unit ?? 'unit');
        $costRefPreset = $this->input('cost_reference_preset') ?? $this->input('raw_cost_preset');
        $costRefQty = (float) ($product?->cost_reference_qty ?? 1.0);
        $costRefLabel = $product?->cost_reference_label;
        $costPerUnit = (float) ($product?->cost_per_unit ?? $finalCost);

        if ($productType === 'standard') {
            $baseUnit = 'unit';
            $costRefQty = 1.0;
            $costRefLabel = '1 und';
            $costPerUnit = (float) $finalCost;
        } elseif ($productType === 'raw_material') {
            $baseUnit = in_array($baseUnit, ['gram', 'milliliter', 'unit']) ? $baseUnit : ($product?->base_unit ?? 'gram');
            if ($baseUnit === 'unit') {
                $costRefQty = 1.0;
                $costRefLabel = 'Por Unidad (1 und)';
            } elseif ($baseUnit === 'gram') {
                if ($costRefPreset === '500') {
                    $costRefQty = 500.0;
                    $costRefLabel = 'Por Libra (500 g)';
                } elseif ($costRefPreset === '1000') {
                    $costRefQty = 1000.0;
                    $costRefLabel = 'Por Kilo (1.000 g)';
                } elseif ($costRefPreset === '1') {
                    $costRefQty = 1.0;
                    $costRefLabel = 'Por Gramo (1 g)';
                } elseif ($costRefPreset === 'initial') {
                    $refInput = (float) $this->input('cost_reference_qty');
                    $costRefQty = $refInput > 0 ? $refInput : ($initialStock > 0 ? $initialStock : 1000.0);
                    $costRefLabel = "Por Stock Inicial (" . number_format($costRefQty, 0, ',', '.') . " g)";
                } elseif ($this->has('cost_reference_qty')) {
                    $refInput = (float) $this->input('cost_reference_qty');
                    if ($refInput > 0) {
                        $costRefQty = $refInput;
                        $costRefLabel = $this->input('cost_reference_label') ?: "Presentación (" . number_format($costRefQty, 0, ',', '.') . " g)";
                    }
                }
            } elseif ($baseUnit === 'milliliter') {
                if ($costRefPreset === '1000') {
                    $costRefQty = 1000.0;
                    $costRefLabel = 'Por Litro (1.000 ml)';
                } elseif ($costRefPreset === '500') {
                    $costRefQty = 500.0;
                    $costRefLabel = 'Por Medio Litro (500 ml)';
                } elseif ($costRefPreset === '1') {
                    $costRefQty = 1.0;
                    $costRefLabel = 'Por Mililitro (1 ml)';
                } elseif ($costRefPreset === 'initial') {
                    $refInput = (float) $this->input('cost_reference_qty');
                    $costRefQty = $refInput > 0 ? $refInput : ($initialStock > 0 ? $initialStock : 1000.0);
                    $costRefLabel = "Por Stock Inicial (" . number_format($costRefQty, 0, ',', '.') . " ml)";
                } elseif ($this->has('cost_reference_qty')) {
                    $refInput = (float) $this->input('cost_reference_qty');
                    if ($refInput > 0) {
                        $costRefQty = $refInput;
                        $costRefLabel = $this->input('cost_reference_label') ?: "Presentación (" . number_format($costRefQty, 0, ',', '.') . " ml)";
                    }
                }
            }
            $costPerUnit = $costRefQty > 0 ? round((float) $finalCost / $costRefQty, 6) : (float) $finalCost;
        } else {
            // dish
            $baseUnit = 'unit';
            $costRefQty = 1.0;
            $costRefLabel = null;
            $costPerUnit = 0.0;
        }

        $mergeData = [
            'sku' => $sku,
            'is_active' => $this->boolean('is_active', true),
            'cost_price' => $finalCost,
            'purchase_price' => $finalCost,
            'sale_price' => $normalizedSale !== null ? $normalizedSale : $product?->sale_price,
            'stock' => $stock,
            'initial_stock' => $initialStock,
            'cost_per_unit' => $costPerUnit,
            'cost_reference_qty' => $costRefQty,
            'cost_reference_label' => $costRefLabel,
            'min_stock' => $isRestaurant && ($this->input('min_stock') === null || $this->input('min_stock') === '') ? ($product?->min_stock ?? '0') : $this->input('min_stock'),
            'product_type' => $productType,
            'base_unit' => $baseUnit,
        ];

        if ($this->has('tax_rate')) {
            $rawTaxRate = $this->input('tax_rate');
            $mergeData['tax_rate'] = ($rawTaxRate === '' || $rawTaxRate === null) ? null : $rawTaxRate;
        }

        $isRetailStandard = ! $isRestaurant && $productType === 'standard';
        if (! $isRetailStandard) {
            $mergeData['wholesale_price'] = null;
            $mergeData['wholesale_min_qty'] = null;
        } else {
            if ($this->has('wholesale_price')) {
                $rawWholesale = $this->input('wholesale_price');
                if ($rawWholesale !== null && trim((string) $rawWholesale) !== '') {
                    $normWholesale = $this->normalizeCopMoney($rawWholesale);
                    $mergeData['wholesale_price'] = ($normWholesale !== null && $normWholesale !== '') ? $normWholesale : null;
                } else {
                    $mergeData['wholesale_price'] = null;
                }
            } else {
                $mergeData['wholesale_price'] = $product?->wholesale_price;
            }

            if ($mergeData['wholesale_price'] === null || $mergeData['wholesale_price'] === '') {
                $mergeData['wholesale_min_qty'] = null;
            } elseif ($this->has('wholesale_min_qty')) {
                $rawMinQty = $this->input('wholesale_min_qty');
                if ($rawMinQty !== null && trim((string) $rawMinQty) !== '') {
                    $mergeData['wholesale_min_qty'] = is_string($rawMinQty) ? str_replace(',', '.', trim($rawMinQty)) : $rawMinQty;
                } else {
                    $mergeData['wholesale_min_qty'] = null;
                }
            } else {
                $mergeData['wholesale_min_qty'] = $product?->wholesale_min_qty;
            }
        }

        $this->merge($mergeData);
    }

    /**
     * Custom messages for validation errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sku.unique' => 'El código SKU ya está en uso por otro producto de este emprendimiento.',
            'category_id.exists' => 'La categoría seleccionada no es válida.',
            'wholesale_price.gt' => 'El precio al por mayor debe ser mayor a cero.',
            'wholesale_price.lte' => 'El precio al por mayor no puede ser superior al precio al detal.',
            'wholesale_min_qty.min' => 'La cantidad mínima mayorista debe ser de al menos 2 unidades.',
        ];
    }
}

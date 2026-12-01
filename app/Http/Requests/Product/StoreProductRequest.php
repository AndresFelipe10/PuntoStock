<?php

namespace App\Http\Requests\Product;

use App\Http\Requests\Concerns\NormalizesCopMonetaryFields;
use App\Http\Requests\Concerns\ValidatesProductVariants;
use App\Models\Product;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    use NormalizesCopMonetaryFields, ValidatesProductVariants;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', Product::class);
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

        return [
            'name' => ['required', 'string', 'max:255'],
            'product_type' => ['nullable', 'string', Rule::in(['standard', 'raw_material', 'dish'])],
            'base_unit' => ['nullable', 'string', Rule::in(['unit', 'gram', 'milliliter'])],
            'sku' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('products', 'sku')->where('business_id', $tenantId),
            ],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where('business_id', $tenantId),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'cost_price' => [($isRestaurant && $this->input('product_type', 'dish') === 'dish') ? 'nullable' : 'required_without:purchase_price', 'numeric', 'min:0'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'sale_price' => [$this->input('product_type') === 'raw_material' ? 'nullable' : 'required', 'numeric', 'min:0'],
            'wholesale_price' => ['nullable', 'numeric', 'gt:0', 'lte:sale_price', 'max:999999999.99'],
            'wholesale_min_qty' => ['nullable', 'numeric', 'min:2', 'max:999999'],
            'tax_rate' => ['nullable', 'numeric', Rule::in([0, 5, 19])],
            'stock' => [($this->boolean('has_variants') || ($isRestaurant && $this->input('product_type', 'dish') === 'dish')) ? 'nullable' : 'required', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,3})?$/'],
            'initial_stock' => ['nullable', 'numeric', 'min:0'],
            'cost_per_unit' => ['nullable', 'numeric', 'min:0'],
            'cost_reference_qty' => ['nullable', 'numeric', 'min:0.001'],
            'cost_reference_label' => ['nullable', 'string', 'max:50'],
            'cost_reference_preset' => ['nullable', 'string', 'max:50'],
            'min_stock' => [($this->boolean('has_variants') || ($isRestaurant && $this->input('product_type', 'dish') === 'dish')) ? 'nullable' : 'required', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,3})?$/'],
            'is_active' => ['nullable', 'boolean'],
            'has_variants' => ['nullable', 'boolean'],
            'variants' => [$this->boolean('has_variants') ? 'required' : 'nullable', 'array', $this->boolean('has_variants') ? 'min:1' : 'min:0', 'max:60'],
            'variants.*.size_label' => ['required_with:variants.*', 'string', 'max:30'],
            'variants.*.sku' => ['nullable', 'string', 'max:60'],
            'variants.*.stock' => ['required_with:variants.*', 'numeric', 'min:0', 'max:999999', 'regex:/^\d+(\.\d{1,3})?$/'],
            'variants.*.min_stock' => ['nullable', 'numeric', 'min:0', 'max:999999', 'regex:/^\d+(\.\d{1,3})?$/'],
            'variants.*.is_active' => ['nullable', 'boolean'],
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
            $tenant = app(TenantManager::class)->get();
            $tenantId = $tenant?->id ?? app(TenantManager::class)->id();

            $this->validateProductVariantsAndCrossSkus(
                $validator,
                (int) $tenantId,
                $this->boolean('has_variants')
            );

            $recipeItems = $this->input('recipe_items');
            if (!is_array($recipeItems)) {
                return;
            }

            foreach ($recipeItems as $index => $item) {
                if (empty($item['ingredient_id'])) {
                    continue;
                }

                $ingredient = Product::where('id', $item['ingredient_id'])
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

        $sku = $this->input('sku');
        if (is_string($sku)) {
            $sku = trim($sku);
            if ($sku === '') {
                $sku = null;
            }
        }

        $productType = $this->input('product_type');
        if (empty($productType)) {
            $productType = $isRestaurant ? 'dish' : 'standard';
        }

        $rawCost = $this->input('cost_price') 
            ?? ($productType === 'raw_material' ? $this->input('cost_price_raw') : $this->input('cost_price_standard'))
            ?? $this->input('purchase_price');
        $normalizedCost = $this->normalizeCopMoney($rawCost);
        $normalizedSale = $this->normalizeCopMoney($this->input('sale_price'));

        $finalCost = ($isRestaurant && $productType === 'dish' && ($normalizedCost === null || $normalizedCost === ''))
            ? 0.00
            : ($normalizedCost !== null && $normalizedCost !== '' ? $normalizedCost : 0.00);

        if ($productType === 'raw_material' && ($normalizedSale === null || $normalizedSale === '')) {
            $normalizedSale = 0.00;
        }

        $inputStock = $this->input('stock') 
            ?? ($productType === 'raw_material' ? $this->input('stock_raw') : $this->input('stock_standard'));
        $stock = ($isRestaurant && $productType === 'dish' && ($inputStock === null || $inputStock === '')) ? '0' : ($inputStock ?? '0');
        $initialStock = $this->input('initial_stock') !== null && $this->input('initial_stock') !== ''
            ? (float) $this->input('initial_stock')
            : (float) $stock;

        // Determinación de unidad base y referencia de costo
        $baseUnit = $this->input('base_unit') ?? ($productType === 'raw_material' ? $this->input('raw_base_unit') : 'unit');
        $costRefPreset = $this->input('cost_reference_preset') ?? $this->input('raw_cost_preset');
        $costRefQty = 1.0;
        $costRefLabel = null;

        if ($productType === 'standard') {
            $baseUnit = 'unit';
            $costRefQty = 1.0;
            $costRefLabel = '1 und';
            $costPerUnit = (float) $finalCost;
        } elseif ($productType === 'raw_material') {
            $baseUnit = in_array($baseUnit, ['gram', 'milliliter', 'unit']) ? $baseUnit : 'gram';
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
                } elseif ($costRefPreset === 'initial' || empty($costRefPreset)) {
                    $refInput = (float) $this->input('cost_reference_qty');
                    $costRefQty = $refInput > 0 ? $refInput : ($initialStock > 0 ? $initialStock : 1000.0);
                    $costRefLabel = "Por Stock Inicial (" . number_format($costRefQty, 0, ',', '.') . " g)";
                } else {
                    $costRefQty = (float) $costRefPreset > 0 ? (float) $costRefPreset : 1000.0;
                    $costRefLabel = "Presentación (" . number_format($costRefQty, 0, ',', '.') . " g)";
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
                } elseif ($costRefPreset === 'initial' || empty($costRefPreset)) {
                    $refInput = (float) $this->input('cost_reference_qty');
                    $costRefQty = $refInput > 0 ? $refInput : ($initialStock > 0 ? $initialStock : 1000.0);
                    $costRefLabel = "Por Stock Inicial (" . number_format($costRefQty, 0, ',', '.') . " ml)";
                } else {
                    $costRefQty = (float) $costRefPreset > 0 ? (float) $costRefPreset : 1000.0;
                    $costRefLabel = "Presentación (" . number_format($costRefQty, 0, ',', '.') . " ml)";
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

        $rawTaxRate = $this->input('tax_rate');
        $taxRate = ($rawTaxRate === '' || $rawTaxRate === null) ? null : $rawTaxRate;

        $isRetailStandard = ! $isRestaurant && $productType === 'standard';
        $hasVariants = $isRetailStandard && filter_var($this->input('has_variants', false), FILTER_VALIDATE_BOOLEAN);
        $normalizedVariants = $hasVariants && is_array($this->input('variants'))
            ? $this->normalizeVariantsInput($this->input('variants'))
            : [];

        if ($hasVariants) {
            $stock = '0';
            $initialStock = 0.0;
        }

        $wholesalePrice = null;
        $wholesaleMinQty = null;

        if ($isRetailStandard) {
            $rawWholesale = $this->input('wholesale_price');
            if ($rawWholesale !== null && trim((string) $rawWholesale) !== '') {
                $normWholesale = $this->normalizeCopMoney($rawWholesale);
                $wholesalePrice = ($normWholesale !== null && $normWholesale !== '') ? $normWholesale : null;
            }

            if ($wholesalePrice !== null) {
                $rawMinQty = $this->input('wholesale_min_qty');
                if ($rawMinQty !== null && trim((string) $rawMinQty) !== '') {
                    $wholesaleMinQty = is_string($rawMinQty) ? str_replace(',', '.', trim($rawMinQty)) : $rawMinQty;
                }
            }
        }

        $this->merge([
            'sku' => $sku,
            'is_active' => $this->boolean('is_active', true),
            'cost_price' => $finalCost,
            'purchase_price' => $finalCost,
            'sale_price' => $normalizedSale,
            'wholesale_price' => $wholesalePrice,
            'wholesale_min_qty' => $wholesaleMinQty,
            'tax_rate' => $taxRate,
            'stock' => $stock,
            'initial_stock' => $initialStock,
            'cost_per_unit' => $costPerUnit,
            'cost_reference_qty' => $costRefQty,
            'cost_reference_label' => $costRefLabel,
            'min_stock' => $hasVariants ? '0' : (($isRestaurant && $productType === 'dish' && ($this->input('min_stock') === null || $this->input('min_stock') === '')) ? '0' : ($this->input('min_stock') ?? '0')),
            'product_type' => $productType,
            'base_unit' => $baseUnit,
            'has_variants' => $hasVariants,
            'variants' => $normalizedVariants,
        ]);
    }

    /**
     * Custom messages for validation errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sku.unique' => 'El código SKU ya está registrado en este emprendimiento.',
            'category_id.exists' => 'La categoría seleccionada no es válida.',
            'wholesale_price.gt' => 'El precio al por mayor debe ser mayor a cero.',
            'wholesale_price.lte' => 'El precio al por mayor no puede ser superior al precio al detal.',
            'wholesale_min_qty.min' => 'La cantidad mínima mayorista debe ser de al menos 2 unidades.',
        ];
    }
}

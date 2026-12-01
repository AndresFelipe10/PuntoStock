<?php

namespace App\Http\Requests\Inventory;

use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInventoryMovementRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', InventoryMovement::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('product_variant_id') && ($this->input('product_variant_id') === '' || $this->input('product_variant_id') === 'null')) {
            $this->merge(['product_variant_id' => null]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $tenantId = app(TenantManager::class)->id();
        $isAdjustment = $this->input('type') === InventoryMovement::TYPE_ADJUSTMENT;

        return [
            'product_id' => [
                'required',
                Rule::exists('products', 'id')
                    ->where('business_id', $tenantId)
                    ->where(fn ($query) => $query->whereIn('product_type', ['standard', 'raw_material'])->orWhereNull('product_type')),
            ],
            'product_variant_id' => ['nullable', 'integer'],
            'type' => [
                'required',
                Rule::in([
                    InventoryMovement::TYPE_ENTRY,
                    InventoryMovement::TYPE_EXIT,
                    InventoryMovement::TYPE_ADJUSTMENT,
                ]),
            ],
            'quantity' => [
                'required',
                'numeric',
                $isAdjustment ? 'min:0' : 'gt:0',
                'regex:/^\d+(\.\d{1,3})?$/',
            ],
            'reason' => [
                'required',
                'string',
                'max:255',
            ],
            'new_cost_price' => [
                'nullable',
                'string',
                'max:50',
            ],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $tenantId = app(TenantManager::class)->id();
            $productId = (int) $this->input('product_id', 0);
            if ($productId <= 0) {
                return;
            }

            $product = Product::withoutGlobalScopes()
                ->where('business_id', $tenantId)
                ->find($productId);

            if (! $product) {
                return;
            }

            $variantId = $this->input('product_variant_id');

            if ($product->has_variants) {
                if (empty($variantId)) {
                    $validator->errors()->add('product_variant_id', "El producto '{$product->name}' maneja tallas; debes seleccionar una talla/variante.");
                    return;
                }

                $variant = ProductVariant::withoutGlobalScopes()
                    ->where('business_id', $tenantId)
                    ->where('product_id', $product->id)
                    ->where('is_active', true)
                    ->find((int) $variantId);

                if (! $variant) {
                    $validator->errors()->add('product_variant_id', 'La talla/variante seleccionada no existe, está inactiva o no pertenece a este producto.');
                }
            } elseif (! empty($variantId)) {
                $validator->errors()->add('product_variant_id', "El producto '{$product->name}' no maneja tallas/variantes.");
            }
        });
    }

    /**
     * Custom messages for validation errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'product_id.exists' => 'El producto seleccionado no pertenece a este emprendimiento o es un plato de cocina (los platos no manejan inventario directo).',
            'type.in' => 'El tipo de movimiento debe ser entrada, salida o ajuste.',
            'quantity.min' => 'La cantidad no puede ser negativa.',
            'quantity.gt' => 'La cantidad debe ser mayor a cero para entradas y salidas.',
            'reason.required' => 'Debes indicar el motivo o justificación del movimiento.',
        ];
    }
}

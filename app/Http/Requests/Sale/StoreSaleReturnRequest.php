<?php

namespace App\Http\Requests\Sale;

use App\Http\Requests\Concerns\NormalizesCopMonetaryFields;
use App\Models\Product;
use App\Models\SaleReturn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreSaleReturnRequest extends FormRequest
{
    use NormalizesCopMonetaryFields;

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
            'exchange_items.*.quantity' => ['required_with:exchange_items.*', 'numeric', 'min:0.001', 'max:99999'],
            'refund_method' => ['nullable', Rule::in(['cash', 'transfer', 'card', 'other', 'nequi', 'daviplata'])],
            'additional_payment_method' => ['nullable', Rule::in(['cash', 'transfer', 'card', 'other', 'nequi', 'daviplata'])],
            'additional_cash_received' => ['nullable', 'numeric', 'min:0'],
        ];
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
                    $filteredEx[] = $ex;
                }
            }
            $this->merge(['exchange_items' => $filteredEx]);
        }

        if ($this->filled('additional_cash_received')) {
            $norm = $this->normalizeCopMoney($this->input('additional_cash_received'));
            $this->merge(['additional_cash_received' => is_numeric($norm) ? (float) $norm : null]);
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
                    $prodIds = collect($exItems)->pluck('product_id')->unique();
                    $raw = Product::whereIn('id', $prodIds)->where('product_type', 'raw_material')->pluck('name', 'id');
                    foreach ($exItems as $i => $ex) {
                        if (isset($ex['product_id']) && $raw->has($ex['product_id'])) {
                            $validator->errors()->add("exchange_items.{$i}.product_id", 'Un insumo no puede entregarse como cambio comercial.');
                        }
                    }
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
        ];
    }
}

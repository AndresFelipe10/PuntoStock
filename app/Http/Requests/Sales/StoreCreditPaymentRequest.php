<?php

namespace App\Http\Requests\Sales;

use App\Enums\PaymentMethod;
use App\Http\Requests\Concerns\NormalizesCopMonetaryFields;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCreditPaymentRequest extends FormRequest
{
    use NormalizesCopMonetaryFields;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $business = app(TenantManager::class)->get();

        return $this->user() !== null && $business !== null && ! $business->isRestaurant();
    }

    /**
     * Prepare data for validation.
     */
    protected function prepareForValidation(): void
    {
        $rawMethod = strtolower(trim((string) $this->input('method', 'cash')));
        $reference = $this->input('reference');

        if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
            if (empty($reference)) {
                $reference = ucfirst($rawMethod);
            }
            $rawMethod = 'transfer';
        }

        $amount = $this->input('amount');
        if ($amount !== null && $amount !== '') {
            $normAmt = $this->normalizeCopMoney($amount);
            $amount = is_numeric($normAmt) ? (float) $normAmt : $amount;
        }

        $cashReceived = $this->input('cash_received');
        if ($cashReceived !== null && trim((string) $cashReceived) !== '') {
            $normCash = $this->normalizeCopMoney($cashReceived);
            $cashReceived = is_numeric($normCash) ? (float) $normCash : $cashReceived;
        } else {
            $cashReceived = null;
        }

        $this->merge([
            'method' => $rawMethod,
            'amount' => $amount,
            'cash_received' => $cashReceived,
            'reference' => $reference !== null ? mb_substr(strip_tags(trim((string) $reference)), 0, 60) : null,
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(PaymentMethod::values())],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            'reference' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Custom validation checks.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->input('method') === 'cash' && $this->filled('cash_received')) {
                $amount = (float) $this->input('amount', 0);
                $cashReceived = (float) $this->input('cash_received', 0);
                if (($amount - $cashReceived) > 0.01) {
                    $validator->errors()->add('cash_received', 'El efectivo recibido debe ser mayor o igual al monto del abono.');
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'El valor del abono es obligatorio.',
            'amount.gt' => 'El valor del abono debe ser mayor a cero.',
            'method.required' => 'Debes seleccionar un método de pago.',
            'method.in' => 'El método de pago seleccionado no es válido.',
        ];
    }
}

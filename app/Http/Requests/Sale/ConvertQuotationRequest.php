<?php

namespace App\Http\Requests\Sale;

use App\Enums\PaymentMethod;
use App\Http\Requests\Concerns\NormalizesCopMonetaryFields;
use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ConvertQuotationRequest extends FormRequest
{
    use NormalizesCopMonetaryFields;

    public function authorize(): bool
    {
        $quotation = $this->route('quotation');

        return $quotation && Gate::allows('convert', $quotation);
    }

    public function rules(): array
    {
        $businessId = session('current_business_id');

        return [
            'sale_date' => ['nullable', 'date'],
            'customer_id' => [
                'nullable',
                Rule::exists('customers', 'id')->where('business_id', $businessId),
            ],
            'is_credit' => ['nullable', 'boolean'],
            'due_date' => ['nullable', 'date', 'after_or_equal:today'],
            'payment_method' => ['nullable', Rule::in(['cash', 'transfer', 'card', 'other', 'mixed', 'credit'])],
            'notes' => ['nullable', 'string', 'max:1000'],
            'payments' => ['nullable', 'array', 'max:5'],
            'payments.*.method' => ['required_with:payments.*', Rule::in(PaymentMethod::values())],
            'payments.*.amount' => ['required_with:payments.*', 'numeric', 'gt:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:60'],
            'payments.*.cash_received' => ['nullable', 'numeric', 'min:0'],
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
        if ($this->has('customer_id') && ($this->input('customer_id') === '' || $this->input('customer_id') === 'null')) {
            $this->merge(['customer_id' => null]);
        }

        $isCredit = filter_var($this->input('is_credit'), FILTER_VALIDATE_BOOLEAN);

        if ($this->has('payment_method')) {
            $rawMethod = strtolower(trim((string) $this->input('payment_method')));
            if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                $this->merge(['payment_method' => 'transfer']);
            }
        }

        if ($this->has('payments') && is_array($this->input('payments'))) {
            $cleanedPayments = [];
            foreach ($this->input('payments') as $p) {
                if (isset($p['method'])) {
                    $rawMethod = strtolower(trim((string) $p['method']));
                    if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                        $p['method'] = 'transfer';
                        if (empty($p['reference'])) {
                            $p['reference'] = ucfirst($rawMethod);
                        }
                    }
                }
                if (isset($p['amount'])) {
                    $p['amount'] = $this->sanitizeCurrency($p['amount']);
                }
                if (isset($p['cash_received']) && $p['cash_received'] !== '' && $p['cash_received'] !== null) {
                    $p['cash_received'] = $this->sanitizeCurrency($p['cash_received']);
                }
                if (isset($p['reference'])) {
                    $p['reference'] = mb_substr(strip_tags(trim((string) $p['reference'])), 0, 60);
                }
                if ($isCredit && (($p['amount'] ?? 0) <= 0)) {
                    continue;
                }
                $cleanedPayments[] = $p;
            }
            $this->merge(['payments' => $cleanedPayments]);
        }
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $quotation = $this->route('quotation');
            $isCredit = $this->boolean('is_credit');
            $businessId = session('current_business_id');

            if ($isCredit) {
                $customerId = $this->input('customer_id') ?? $quotation?->customer_id;
                if (empty($customerId)) {
                    $validator->errors()->add('customer_id', 'Las ventas a crédito requieren seleccionar un cliente registrado.');
                } else {
                    $cust = Customer::withoutGlobalScopes()
                        ->where('business_id', $businessId)
                        ->find($customerId);
                    $doc = $cust?->document ?? $cust?->identification_number;
                    if (! $cust || ! $cust->is_active || $doc === '222222222222') {
                        $validator->errors()->add('customer_id', 'Debe seleccionar un cliente activo real (no Consumidor Final) para crédito.');
                    }
                }

                if (! $this->filled('due_date')) {
                    $validator->errors()->add('due_date', 'La fecha de vencimiento es obligatoria para ventas a crédito.');
                }
            }
        });
    }
}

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
            'initial_payment' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', Rule::in(['cash', 'transfer', 'card', 'other', 'mixed', 'credit'])],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            'reference' => ['nullable', 'string', 'max:60'],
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
        if ($value === null || trim((string) $value) === '') {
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

        $initialPayment = $this->has('initial_payment')
            ? ($this->sanitizeCurrency($this->input('initial_payment')) ?? 0.0)
            : null;

        $paymentMethod = $this->input('payment_method');
        $topReference = $this->input('reference');
        if ($this->has('payment_method') && $paymentMethod !== null) {
            $rawMethod = strtolower(trim((string) $paymentMethod));
            if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                if (empty($topReference)) {
                    $topReference = ucfirst($rawMethod);
                }
                $rawMethod = 'transfer';
            }
            $paymentMethod = $rawMethod;
        }

        $topCashReceived = null;
        if (($paymentMethod ?? 'cash') === 'cash' && $this->filled('cash_received')) {
            $topCashReceived = $this->sanitizeCurrency($this->input('cash_received'));
        }

        $mergePayload = [
            'is_credit' => $isCredit,
            'payment_method' => $paymentMethod,
            'cash_received' => $topCashReceived,
            'reference' => $topReference !== null && trim((string) $topReference) !== ''
                ? mb_substr(strip_tags(trim((string) $topReference)), 0, 60)
                : null,
        ];

        if ($initialPayment !== null) {
            $mergePayload['initial_payment'] = $initialPayment;
        }

        if ($this->has('payments') && is_array($this->input('payments'))) {
            $cleanedPayments = [];
            foreach ($this->input('payments') as $p) {
                if (! is_array($p)) {
                    continue;
                }

                $rawMethod = strtolower(trim((string) ($p['method'] ?? 'cash')));
                $ref = $p['reference'] ?? null;
                if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                    if (empty($ref)) {
                        $ref = ucfirst($rawMethod);
                    }
                    $rawMethod = 'transfer';
                }

                $amt = array_key_exists('amount', $p) ? $this->sanitizeCurrency($p['amount']) : null;

                // Saneamiento estricto: fuera de efectivo, cash_received se fuerza a null
                $cashRec = null;
                if ($rawMethod === 'cash' && isset($p['cash_received']) && trim((string) $p['cash_received']) !== '') {
                    $cashRec = $this->sanitizeCurrency($p['cash_received']);
                }

                $cleanRef = $ref !== null && trim((string) $ref) !== ''
                    ? mb_substr(strip_tags(trim((string) $ref)), 0, 60)
                    : null;

                if ($isCredit && ($initialPayment === null || $initialPayment <= 0) && ($amt === null || $amt <= 0)) {
                    continue;
                }

                $cleanedPayments[] = [
                    'method' => $rawMethod,
                    'amount' => $amt,
                    'reference' => $cleanRef,
                    'cash_received' => $cashRec,
                ];
            }
            $mergePayload['payments'] = $cleanedPayments;
        }

        $this->merge($mergePayload);
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $quotation = $this->route('quotation');
            $isCredit = $this->boolean('is_credit');
            $businessId = session('current_business_id');
            $payments = is_array($this->input('payments')) ? $this->input('payments') : [];

            $cashCount = 0;
            $paymentsSum = 0.0;

            foreach ($payments as $idx => $p) {
                $method = $p['method'] ?? '';
                $amt = is_numeric($p['amount'] ?? null) ? (float) $p['amount'] : 0.0;
                $paymentsSum += $amt;

                if ($method === 'cash') {
                    $cashCount++;
                    if (isset($p['cash_received']) && $p['cash_received'] !== null && $p['cash_received'] !== '') {
                        $cashRec = (float) $p['cash_received'];
                        if (($amt - $cashRec) > 0.01) {
                            $validator->errors()->add(
                                "payments.{$idx}.cash_received",
                                'El efectivo recibido debe ser mayor o igual al monto asignado.'
                            );
                        }
                    }
                }
            }

            if ($cashCount > 1) {
                $validator->errors()->add('payments', 'Solo se permite una línea de pago en efectivo.');
            }

            $quotationTotal = $quotation ? round((float) $quotation->total, 2) : null;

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

                $initialPayment = $this->filled('initial_payment')
                    ? round((float) $this->input('initial_payment'), 2)
                    : round($paymentsSum, 2);

                if ($quotationTotal !== null && $initialPayment > 0 && $initialPayment >= ($quotationTotal - 0.01)) {
                    $validator->errors()->add(
                        'initial_payment',
                        'El abono inicial debe ser menor al total; para pago completo selecciona modalidad Contado.'
                    );
                }

                if ($initialPayment > 0 && count($payments) > 0 && abs(round($paymentsSum, 2) - $initialPayment) > 0.01) {
                    $validator->errors()->add(
                        'payments',
                        'La suma de los medios de pago no coincide con el abono inicial ingresado.'
                    );
                }

                if ($initialPayment > 0 && count($payments) === 0 && ! $this->filled('payment_method')) {
                    $validator->errors()->add(
                        'payments',
                        'Debes seleccionar al menos un medio de pago para el abono inicial.'
                    );
                }
            } else {
                if (count($payments) === 0 && ! $this->filled('payment_method')) {
                    $validator->errors()->add(
                        'payments',
                        'Debes especificar al menos un medio de pago para la venta de contado.'
                    );
                }

                if (count($payments) > 0 && $quotationTotal !== null && abs(round($paymentsSum, 2) - $quotationTotal) > 0.01) {
                    $validator->errors()->add(
                        'payments',
                        'La suma de los medios de pago no coincide con el total de la cotización.'
                    );
                }
            }
        });
    }
}

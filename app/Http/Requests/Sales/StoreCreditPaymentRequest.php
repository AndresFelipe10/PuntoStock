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

    protected bool $usesPaymentsArray = false;

    protected bool $explicitAmountProvided = false;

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
        $rawPayments = $this->input('payments');
        $this->usesPaymentsArray = $this->has('payments') && is_array($rawPayments);

        $rawAmount = $this->input('amount');
        $this->explicitAmountProvided = $rawAmount !== null && trim((string) $rawAmount) !== '';

        $amount = $rawAmount;
        if ($this->explicitAmountProvided) {
            $normAmt = $this->normalizeCopMoney($rawAmount);
            $amount = is_numeric($normAmt) ? (float) $normAmt : $rawAmount;
        } else {
            $amount = null;
        }

        if ($this->usesPaymentsArray) {
            $normalizedLines = [];
            $derivedSum = 0.0;

            foreach ($rawPayments as $line) {
                if (! is_array($line)) {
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

                $lineAmount = $line['amount'] ?? null;
                if ($lineAmount !== null && trim((string) $lineAmount) !== '') {
                    $normLineAmt = $this->normalizeCopMoney($lineAmount);
                    $lineAmount = is_numeric($normLineAmt) ? (float) $normLineAmt : $lineAmount;
                }
                if (is_numeric($lineAmount)) {
                    $derivedSum += (float) $lineAmount;
                }

                // Regla estricta: fuera de efectivo, cash_received se limpia explícitamente a null
                $lineCashReceived = null;
                if ($rawMethod === 'cash') {
                    $rawCash = $line['cash_received'] ?? null;
                    if ($rawCash !== null && trim((string) $rawCash) !== '') {
                        $normCash = $this->normalizeCopMoney($rawCash);
                        $lineCashReceived = is_numeric($normCash) ? (float) $normCash : $rawCash;
                    }
                }

                $cleanRef = $ref !== null && trim((string) $ref) !== ''
                    ? mb_substr(strip_tags(trim((string) $ref)), 0, 60)
                    : null;

                $normalizedLines[] = [
                    'method' => $rawMethod,
                    'amount' => $lineAmount,
                    'reference' => $cleanRef,
                    'cash_received' => $lineCashReceived,
                ];
            }

            if (! $this->explicitAmountProvided && count($normalizedLines) > 0) {
                $amount = round($derivedSum, 2);
            }

            $this->merge([
                'amount' => $amount,
                'payments' => $normalizedLines,
                'method' => count($normalizedLines) === 1 ? $normalizedLines[0]['method'] : 'mixed',
                'cash_received' => null,
                'reference' => null,
            ]);

            return;
        }

        // Formato legado de 1 solo método
        $rawMethod = strtolower(trim((string) $this->input('method', 'cash')));
        $reference = $this->input('reference');

        if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
            if (empty($reference)) {
                $reference = ucfirst($rawMethod);
            }
            $rawMethod = 'transfer';
        }

        $cashReceived = null;
        if ($rawMethod === 'cash') {
            $rawCash = $this->input('cash_received');
            if ($rawCash !== null && trim((string) $rawCash) !== '') {
                $normCash = $this->normalizeCopMoney($rawCash);
                $cashReceived = is_numeric($normCash) ? (float) $normCash : $rawCash;
            }
        }

        $cleanRef = $reference !== null && trim((string) $reference) !== ''
            ? mb_substr(strip_tags(trim((string) $reference)), 0, 60)
            : null;

        $this->merge([
            'method' => $rawMethod,
            'amount' => $amount,
            'cash_received' => $cashReceived,
            'reference' => $cleanRef,
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        if ($this->usesPaymentsArray) {
            return [
                'amount' => ['nullable', 'numeric', 'gt:0'],
                'payments' => ['required', 'array', 'min:1', 'max:5'],
                'payments.*.method' => ['required', Rule::in(PaymentMethod::values())],
                'payments.*.amount' => ['required', 'numeric', 'gt:0'],
                'payments.*.reference' => ['nullable', 'string', 'max:60'],
                'payments.*.cash_received' => ['nullable', 'numeric', 'min:0'],
                'notes' => ['nullable', 'string', 'max:500'],
            ];
        }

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
            if ($this->usesPaymentsArray) {
                $lines = $this->input('payments', []);
                if (! is_array($lines) || count($lines) === 0) {
                    return;
                }

                $cashLinesCount = 0;
                $linesSum = 0.0;

                foreach ($lines as $idx => $line) {
                    $lineMethod = $line['method'] ?? '';
                    $lineAmt = is_numeric($line['amount'] ?? null) ? (float) $line['amount'] : 0.0;
                    $linesSum += $lineAmt;

                    if ($lineMethod === 'cash') {
                        $cashLinesCount++;
                        if (isset($line['cash_received']) && $line['cash_received'] !== null && $line['cash_received'] !== '') {
                            $lineCash = (float) $line['cash_received'];
                            if (($lineAmt - $lineCash) > 0.01) {
                                $validator->errors()->add(
                                    "payments.{$idx}.cash_received",
                                    'El efectivo recibido debe ser mayor o igual al monto asignado.'
                                );
                            }
                        }
                    }
                }

                if ($cashLinesCount > 1) {
                    $validator->errors()->add('payments', 'Solo se permite una línea en efectivo por abono.');
                }

                if ($this->explicitAmountProvided && is_numeric($this->input('amount'))) {
                    $globalAmount = (float) $this->input('amount');
                    if (abs(round($linesSum, 2) - round($globalAmount, 2)) > 0.01) {
                        $validator->errors()->add(
                            'payments',
                            'La suma de los medios de pago no coincide con el valor total del abono.'
                        );
                    }
                }

                return;
            }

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
            'payments.required' => 'Debes ingresar al menos un medio de pago para el abono.',
            'payments.min' => 'Debes ingresar al menos un medio de pago para el abono.',
            'payments.max' => 'Se permiten máximo 5 medios de pago por abono.',
            'payments.*.method.in' => 'Uno de los métodos de pago seleccionados no es válido.',
            'payments.*.amount.gt' => 'Cada línea de pago debe tener un valor mayor a cero.',
        ];
    }
}

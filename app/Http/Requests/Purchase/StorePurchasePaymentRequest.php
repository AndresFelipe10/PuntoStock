<?php

namespace App\Http\Requests\Purchase;

use App\Enums\PaymentMethod;
use App\Http\Requests\Concerns\NormalizesCopMonetaryFields;
use App\Services\Tenant\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePurchasePaymentRequest extends FormRequest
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

        return $this->user() !== null
            && $business !== null
            && $this->user()->isCurrentAdmin();
    }

    /**
     * Normaliza montos COP y líneas de pago (multi-línea o método único).
     */
    protected function prepareForValidation(): void
    {
        $rawPayments = $this->input('payments');
        $this->usesPaymentsArray = $this->has('payments') && is_array($rawPayments);

        $rawAmount = $this->input('amount');
        $this->explicitAmountProvided = $rawAmount !== null && trim((string) $rawAmount) !== '';

        $amount = null;
        if ($this->explicitAmountProvided) {
            $normAmt = $this->normalizeCopMoney($rawAmount);
            $amount = is_numeric($normAmt) ? (float) $normAmt : $rawAmount;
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

                $cleanRef = ($ref !== null && trim((string) $ref) !== '' && $rawMethod !== 'cash')
                    ? mb_substr(strip_tags(trim((string) $ref)), 0, 60)
                    : null;

                $normalizedLines[] = [
                    'method' => $rawMethod,
                    'amount' => $lineAmount,
                    'reference' => $cleanRef,
                ];
            }

            if (! $this->explicitAmountProvided && count($normalizedLines) > 0) {
                $amount = round($derivedSum, 2);
            }

            $this->merge([
                'amount' => $amount,
                'payments' => $normalizedLines,
                'method' => count($normalizedLines) === 1 ? $normalizedLines[0]['method'] : 'mixed',
                'reference' => null,
            ]);

            return;
        }

        // Formato simple de 1 método
        $rawMethod = strtolower(trim((string) $this->input('method', 'cash')));
        $reference = $this->input('reference');

        if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
            if (empty($reference)) {
                $reference = ucfirst($rawMethod);
            }
            $rawMethod = 'transfer';
        }

        $cleanRef = ($reference !== null && trim((string) $reference) !== '' && $rawMethod !== 'cash')
            ? mb_substr(strip_tags(trim((string) $reference)), 0, 60)
            : null;

        $this->merge([
            'method' => $rawMethod,
            'amount' => $amount,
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
                'payment_date' => ['nullable', 'date'],
                'notes' => ['nullable', 'string', 'max:500'],
            ];
        }

        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(PaymentMethod::values())],
            'reference' => ['nullable', 'string', 'max:60'],
            'payment_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Validaciones cruzadas de efectivo único y cuadre contra el monto total del abono.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if (! $this->usesPaymentsArray) {
                return;
            }

            $lines = $this->input('payments', []);
            if (! is_array($lines) || count($lines) === 0) {
                return;
            }

            $cashLinesCount = 0;
            $linesSum = 0.0;

            foreach ($lines as $line) {
                if (($line['method'] ?? '') === 'cash') {
                    $cashLinesCount++;
                }
                if (is_numeric($line['amount'] ?? null)) {
                    $linesSum += (float) $line['amount'];
                }
            }

            if ($cashLinesCount > 1) {
                $validator->errors()->add('payments', 'Solo se permite una línea en efectivo por abono al proveedor.');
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
        });
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'El valor del abono al proveedor es obligatorio.',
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

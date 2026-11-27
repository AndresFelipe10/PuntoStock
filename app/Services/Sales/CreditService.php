<?php

namespace App\Services\Sales;

use App\Exceptions\Sales\InvalidSalePaymentException;
use App\Models\Business;
use App\Models\CreditPayment;
use App\Models\CreditPaymentLine;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CreditService
{
    /**
     * Genera un consecutivo único secuencial de recibo de abono por negocio.
     * Formato: ABN-YYYYMM-XXXX (ej. ABN-202611-0001).
     */
    public function generateReceiptNumber(int $businessId): string
    {
        $prefix = 'ABN-' . now('America/Bogota')->format('Ym') . '-';

        $lastPayment = CreditPayment::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('receipt_number', 'like', $prefix . '%')
            ->orderByRaw('LENGTH(receipt_number) DESC, receipt_number DESC')
            ->lockForUpdate()
            ->first();

        if ($lastPayment && preg_match('/-(\d+)$/', $lastPayment->receipt_number, $matches)) {
            $nextNumber = ((int) $matches[1]) + 1;
        } else {
            $nextNumber = 1;
        }

        return $prefix . str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Registra un abono sobre una factura a crédito bajo bloqueo pesimista.
     *
     * @throws InvalidSalePaymentException
     */
    public function registerPayment(Sale $sale, array $data, User $user): CreditPayment
    {
        return DB::transaction(function () use ($sale, $data, $user) {
            $lockedSale = Sale::withoutGlobalScopes()
                ->where('business_id', $sale->business_id)
                ->lockForUpdate()
                ->findOrFail($sale->id);

            if ($lockedSale->status !== 'completed') {
                throw new InvalidSalePaymentException('No es posible registrar abonos sobre una factura anulada.');
            }

            if (! $lockedSale->is_credit) {
                throw new InvalidSalePaymentException('Esta factura no corresponde a una venta a crédito.');
            }

            $currentBalance = round((float) ($lockedSale->balance ?? 0), 2);
            if ($currentBalance <= 0) {
                throw new InvalidSalePaymentException('Esta factura a crédito ya se encuentra completamente saldada.');
            }

            $normalizedLines = $this->normalizePaymentLines($data);
            $amount = round((float) collect($normalizedLines)->sum('amount'), 2);

            if (isset($data['amount']) && $data['amount'] !== '' && $data['amount'] !== null && ! empty($data['payments'])) {
                $explicitAmount = round($this->parseAmount($data['amount']), 2);
                if (abs($amount - $explicitAmount) > 0.01) {
                    throw new InvalidSalePaymentException('La suma de los medios de pago no coincide con el valor total del abono.');
                }
            }

            if ($amount <= 0) {
                throw new InvalidSalePaymentException('El monto del abono debe ser mayor a cero.');
            }

            if ($amount > $currentBalance) {
                if (($amount - $currentBalance) <= 0.01) {
                    $diff = round($amount - $currentBalance, 2);
                    $amount = $currentBalance;
                    $lastIdx = count($normalizedLines) - 1;
                    $normalizedLines[$lastIdx]['amount'] = max(0.01, round($normalizedLines[$lastIdx]['amount'] - $diff, 2));
                    if ($normalizedLines[$lastIdx]['method'] === 'cash' && $normalizedLines[$lastIdx]['cash_received'] !== null) {
                        $normalizedLines[$lastIdx]['change_given'] = round(
                            max(0.00, $normalizedLines[$lastIdx]['cash_received'] - $normalizedLines[$lastIdx]['amount']),
                            2
                        );
                    }
                } else {
                    throw new InvalidSalePaymentException(
                        'El monto del abono ($' . number_format($amount, 0, ',', '.') . ') supera el saldo pendiente de la factura ($' .
                        number_format($currentBalance, 0, ',', '.') . ').'
                    );
                }
            }

            $cashLine = collect($normalizedLines)->firstWhere('method', 'cash');
            $headerMethod = count($normalizedLines) === 1 ? $normalizedLines[0]['method'] : 'mixed';
            $headerReference = count($normalizedLines) === 1 ? ($normalizedLines[0]['reference'] ?? null) : null;

            $receiptNumber = $this->generateReceiptNumber($lockedSale->business_id);
            $paymentDate = ! empty($data['payment_date'])
                ? Carbon::parse($data['payment_date'], 'America/Bogota')
                : now('America/Bogota');

            $notes = ! empty($data['notes']) ? strip_tags(trim((string) $data['notes'])) : null;

            $creditPayment = CreditPayment::create([
                'business_id' => $lockedSale->business_id,
                'sale_id' => $lockedSale->id,
                'customer_id' => $lockedSale->customer_id,
                'user_id' => $user->id,
                'receipt_number' => $receiptNumber,
                'method' => $headerMethod,
                'amount' => $amount,
                'cash_received' => $cashLine['cash_received'] ?? null,
                'change_given' => $cashLine['change_given'] ?? null,
                'reference' => $headerReference,
                'payment_date' => $paymentDate,
                'status' => 'completed',
                'notes' => $notes,
            ]);

            foreach ($normalizedLines as $line) {
                CreditPaymentLine::create([
                    'business_id' => $lockedSale->business_id,
                    'credit_payment_id' => $creditPayment->id,
                    'method' => $line['method'],
                    'amount' => $line['amount'],
                    'reference' => $line['reference'],
                    'cash_received' => $line['cash_received'],
                    'change_given' => $line['change_given'],
                ]);
            }

            $newPaid = round((float) $lockedSale->paid_amount + $amount, 2);
            $newBalance = max(0.00, round((float) $lockedSale->total - $newPaid, 2));
            $newPaymentStatus = $newBalance <= 0.00 ? 'paid' : 'partial';

            $lockedSale->update([
                'paid_amount' => $newPaid,
                'balance' => $newBalance,
                'payment_status' => $newPaymentStatus,
            ]);

            return $creditPayment->load(['sale.customer', 'sale.business', 'customer', 'user', 'lines']);
        });
    }

    /**
     * Normaliza y valida las líneas de pago de un abono (formato multi-línea o legado de 1 método).
     *
     * @return array<int, array{method: string, amount: float, reference: ?string, cash_received: ?float, change_given: ?float}>
     *
     * @throws InvalidSalePaymentException
     */
    protected function normalizePaymentLines(array $data): array
    {
        $rawLines = (! empty($data['payments']) && is_array($data['payments']))
            ? $data['payments']
            : [[
                'method' => $data['method'] ?? 'cash',
                'amount' => $data['amount'] ?? 0,
                'reference' => $data['reference'] ?? null,
                'cash_received' => $data['cash_received'] ?? null,
            ]];

        if (count($rawLines) < 1 || count($rawLines) > 5) {
            throw new InvalidSalePaymentException('El abono debe tener entre 1 y 5 líneas de pago.');
        }

        $normalized = [];
        $cashCount = 0;

        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                throw new InvalidSalePaymentException('Formato inválido en una de las líneas de pago.');
            }

            $rawMethod = strtolower(trim((string) ($line['method'] ?? 'cash')));
            $reference = ! empty($line['reference']) ? strip_tags(trim((string) $line['reference'])) : null;

            if (in_array($rawMethod, ['nequi', 'daviplata'], true)) {
                if (empty($reference)) {
                    $reference = ucfirst($rawMethod);
                }
                $rawMethod = 'transfer';
            }

            if (! in_array($rawMethod, ['cash', 'card', 'transfer', 'other'], true)) {
                throw new InvalidSalePaymentException("El método de pago '{$rawMethod}' no es válido para el abono.");
            }

            if ($reference !== null && mb_strlen($reference) > 60) {
                $reference = mb_substr($reference, 0, 60);
            }

            $lineAmount = round($this->parseAmount($line['amount'] ?? 0), 2);
            if ($lineAmount <= 0) {
                throw new InvalidSalePaymentException('Cada medio de pago debe tener un valor mayor a cero.');
            }

            $cashReceived = null;
            $changeGiven = null;

            if ($rawMethod === 'cash') {
                $cashCount++;
                if ($cashCount > 1) {
                    throw new InvalidSalePaymentException('Solo se permite una línea en efectivo por abono.');
                }

                if (isset($line['cash_received']) && $line['cash_received'] !== '' && $line['cash_received'] !== null) {
                    $cashReceived = round($this->parseAmount($line['cash_received']), 2);
                    if (($lineAmount - $cashReceived) > 0.01) {
                        throw new InvalidSalePaymentException('El efectivo recibido no puede ser menor al monto asignado.');
                    }
                    $changeGiven = round(max(0.00, $cashReceived - $lineAmount), 2);
                } else {
                    $cashReceived = $lineAmount;
                    $changeGiven = 0.00;
                }
            }

            $normalized[] = [
                'method' => $rawMethod,
                'amount' => $lineAmount,
                'reference' => $reference,
                'cash_received' => $cashReceived,
                'change_given' => $changeGiven,
            ];
        }

        return $normalized;
    }

    /**
     * Anula un abono registrado y restaura el saldo pendiente de la factura asociada.
     */
    public function cancelPayment(CreditPayment $payment): CreditPayment
    {
        return DB::transaction(function () use ($payment) {
            $lockedPayment = CreditPayment::withoutGlobalScopes()
                ->where('business_id', $payment->business_id)
                ->lockForUpdate()
                ->findOrFail($payment->id);

            if ($lockedPayment->status === 'cancelled') {
                return $lockedPayment->load(['sale.customer', 'customer', 'user']);
            }

            $lockedSale = Sale::withoutGlobalScopes()
                ->where('business_id', $lockedPayment->business_id)
                ->lockForUpdate()
                ->findOrFail($lockedPayment->sale_id);

            $lockedPayment->update(['status' => 'cancelled']);

            $newPaid = max(0.00, round((float) $lockedSale->paid_amount - (float) $lockedPayment->amount, 2));
            $newBalance = max(0.00, round((float) $lockedSale->total - $newPaid, 2));
            $newPaymentStatus = $newBalance <= 0.00
                ? 'paid'
                : ($newPaid > 0.00 ? 'partial' : 'pending');

            $lockedSale->update([
                'paid_amount' => $newPaid,
                'balance' => $newBalance,
                'payment_status' => $newPaymentStatus,
            ]);

            return $lockedPayment->fresh(['sale.customer', 'customer', 'user']);
        });
    }

    /**
     * Calcula KPIs consolidados de cartera para el negocio activo.
     */
    public function getPortfolioSummary(int $businessId): array
    {
        $nowBogota = Carbon::now('America/Bogota');
        $todayStr = $nowBogota->toDateString();
        $dueSoonLimitStr = $nowBogota->copy()->addDays(7)->toDateString();
        $startOfMonth = $nowBogota->copy()->startOfMonth();
        $endOfMonth = $nowBogota->copy()->endOfMonth();

        $activeCredits = Sale::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->where('is_credit', true)
            ->where('balance', '>', 0);

        $totalActiveBalance = round((float) (clone $activeCredits)->sum('balance'), 2);
        $activeCount = (int) (clone $activeCredits)->count();
        $debtorCustomersCount = (int) (clone $activeCredits)->whereNotNull('customer_id')->distinct('customer_id')->count('customer_id');

        $overdueQuery = (clone $activeCredits)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', $todayStr);
        $overdueBalance = round((float) (clone $overdueQuery)->sum('balance'), 2);
        $overdueCount = (int) (clone $overdueQuery)->count();

        $dueSoonQuery = (clone $activeCredits)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '>=', $todayStr)
            ->whereDate('due_date', '<=', $dueSoonLimitStr);
        $dueSoonBalance = round((float) (clone $dueSoonQuery)->sum('balance'), 2);
        $dueSoonCount = (int) (clone $dueSoonQuery)->count();

        $collectedThisMonth = round((float) CreditPayment::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->whereBetween('payment_date', [$startOfMonth, $endOfMonth])
            ->sum('amount'), 2);

        return [
            'total_active_balance' => $totalActiveBalance,
            'overdue_balance' => $overdueBalance,
            'overdue_count' => $overdueCount,
            'due_soon_balance' => $dueSoonBalance,
            'due_soon_count' => $dueSoonCount,
            'collected_this_month' => $collectedThisMonth,
            'active_credit_sales_count' => $activeCount,
            'debtor_customers_count' => $debtorCustomersCount,
        ];
    }

    /**
     * Construye un mensaje amable de cobro por WhatsApp para una factura puntual.
     */
    public function buildWhatsAppReminderMessageForSale(Sale $sale, ?Business $business = null): string
    {
        $businessName = $business?->name ?? $sale->business?->name ?? config('app.name', 'PuntoStock');
        $rawSnapName = trim((string) ($sale->customer_name ?? ''));
        $customerName = ($rawSnapName !== '' && strtoupper($rawSnapName) !== 'CONSUMIDOR FINAL')
            ? $rawSnapName
            : ($sale->customer?->name ?: 'Cliente');
        $balanceFmt = number_format((float) $sale->balance, 0, ',', '.');
        $dueFmt = $sale->due_date ? $sale->due_date->format('d/m/Y') : 'Por definir';

        return "Hola {$customerName}, te saludamos de {$businessName}. Te recordamos el saldo pendiente de tu factura {$sale->invoice_number} por valor de \${$balanceFmt} (vencimiento: {$dueFmt}). ¡Muchas gracias!";
    }

    /**
     * Construye un mensaje consolidado de estado de cuenta por WhatsApp para un cliente.
     */
    public function buildWhatsAppReminderMessageForCustomer(Customer $customer, Collection $pendingSales, ?Business $business = null): string
    {
        $businessName = $business?->name ?? config('app.name', 'PuntoStock');
        $totalBalance = round((float) $pendingSales->sum('balance'), 2);
        $totalFmt = number_format($totalBalance, 0, ',', '.');

        $lines = $pendingSales->take(5)->map(function (Sale $sale) {
            $bal = number_format((float) $sale->balance, 0, ',', '.');
            $due = $sale->due_date ? $sale->due_date->format('d/m/Y') : 'Sin fecha';

            return "- {$sale->invoice_number}: \${$bal} (vence {$due})";
        })->implode("\n");

        if ($pendingSales->count() > 5) {
            $extra = $pendingSales->count() - 5;
            $lines .= "\n- Y {$extra} factura(s) adicional(es).";
        }

        return "Hola {$customer->name}, te saludamos de {$businessName}. Compartimos tu estado de cuenta con un saldo total pendiente de \${$totalFmt}:\n{$lines}\n¡Muchas gracias!";
    }

    protected function parseAmount(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        if (! is_string($value)) {
            return (float) ($value ?? 0);
        }

        $str = preg_replace('/[^\d,\.]/', '', trim($value)) ?? '';
        if ($str === '') {
            return 0.0;
        }

        if (str_contains($str, '.') && str_contains($str, ',')) {
            $str = strrpos($str, ',') > strrpos($str, '.')
                ? str_replace(['.', ','], ['', '.'], $str)
                : str_replace(',', '', $str);
        } elseif (str_contains($str, ',')) {
            $str = (substr_count($str, ',') > 1 || preg_match('/,\d{3}$/', $str))
                ? str_replace(',', '', $str)
                : str_replace(',', '.', $str);
        } elseif (str_contains($str, '.')) {
            if (substr_count($str, '.') > 1 || preg_match('/\.\d{3}$/', $str)) {
                $str = str_replace('.', '', $str);
            }
        }

        return (float) $str;
    }
}

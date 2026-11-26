<?php

namespace App\AI\Tools;

use App\AI\DTOs\AiQueryResult;
use App\Models\Quotation;
use App\Models\SaleReturn;
use Carbon\Carbon;

class RetailCommercialAiTools
{
    /**
     * Resumen de cotizaciones / proformas del negocio activo (solo lectura).
     */
    public function quotationsSummary(int $businessId, array $filters = []): AiQueryResult
    {
        $tz = 'America/Bogota';
        $todayStr = Carbon::now($tz)->toDateString();
        $startOfMonth = Carbon::now($tz)->startOfMonth();
        $endOfMonth = Carbon::now($tz)->endOfMonth();

        $pendingValid = Quotation::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('status', 'pending')
            ->whereDate('valid_until', '>=', $todayStr);

        $activeCount = (int) (clone $pendingValid)->count();
        $activeTotal = round((float) (clone $pendingValid)->sum('total'), 2);

        $expiredCount = (int) Quotation::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('status', 'pending')
            ->whereDate('valid_until', '<', $todayStr)
            ->count();

        $convertedMonthCount = (int) Quotation::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('status', 'converted')
            ->whereBetween('quotation_date', [$startOfMonth, $endOfMonth])
            ->count();

        $recent = Quotation::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->orderByDesc('quotation_date')
            ->limit(10)
            ->get();

        if ($recent->isEmpty()) {
            return new AiQueryResult(
                intent: 'quotations_summary',
                summary: 'Aún no se han registrado cotizaciones ni proformas en tu negocio.',
                data: [],
                meta: ['domain' => 'quotations', 'active_count' => 0]
            );
        }

        $activeFmt = '$' . number_format($activeTotal, 0, ',', '.');
        $summary = "Cotizaciones actuales: {$activeCount} vigente(s) por {$activeFmt}. " .
            "Convertidas a venta este mes: {$convertedMonthCount}. " .
            "Vencidas sin convertir: {$expiredCount}.";

        $rows = $recent->map(fn (Quotation $q) => [
            'COTIZACIÓN' => $q->quotation_number,
            'CLIENTE' => $q->display_customer_name,
            'VIGENCIA' => $q->valid_until?->format('d/m/Y') ?? '—',
            'TOTAL' => '$' . number_format((float) $q->total, 0, ',', '.'),
            'ESTADO' => match ($q->displayStatus()) {
                'converted' => 'Convertida',
                'expired' => 'Vencida',
                'cancelled' => 'Anulada',
                default => 'Vigente',
            },
        ])->all();

        return new AiQueryResult(
            intent: 'quotations_summary',
            summary: $summary,
            data: $rows,
            meta: [
                'domain' => 'quotations',
                'active_count' => $activeCount,
                'active_total' => $activeTotal,
                'expired_count' => $expiredCount,
                'converted_month_count' => $convertedMonthCount,
            ]
        );
    }

    /**
     * Resumen de devoluciones, cambios y notas crédito del período (solo lectura).
     */
    public function returnsSummary(int $businessId, array $filters = []): AiQueryResult
    {
        $tz = 'America/Bogota';
        $rawPeriod = strtolower(trim((string) ($filters['period'] ?? 'month')));
        $period = match ($rawPeriod) {
            'today', 'hoy' => 'today',
            'yesterday', 'ayer' => 'yesterday',
            'week', 'this_week', 'semana' => 'week',
            default => 'month',
        };

        [$dateFrom, $dateTo, $periodLabel] = match ($period) {
            'today' => [Carbon::now($tz)->startOfDay(), Carbon::now($tz)->endOfDay(), 'el día de hoy'],
            'yesterday' => [Carbon::yesterday($tz)->startOfDay(), Carbon::yesterday($tz)->endOfDay(), 'el día de ayer'],
            'week' => [Carbon::now($tz)->startOfWeek(), Carbon::now($tz)->endOfWeek(), 'esta semana'],
            default => [Carbon::now($tz)->startOfMonth(), Carbon::now($tz)->endOfMonth(), 'este mes'],
        };

        $returns = SaleReturn::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->whereBetween('return_date', [$dateFrom, $dateTo])
            ->with(['sale'])
            ->orderByDesc('return_date')
            ->get();

        if ($returns->isEmpty()) {
            return new AiQueryResult(
                intent: 'returns_summary',
                summary: "No se registran devoluciones ni notas crédito en {$periodLabel}.",
                data: [],
                meta: ['domain' => 'returns', 'count' => 0, 'period' => $period]
            );
        }

        $count = $returns->count();
        $totalReturned = round((float) $returns->sum('returned_total'), 2);
        $totalRefunded = round((float) $returns->sum('refund_amount'), 2);
        $totalCreditOffset = round((float) $returns->sum('credit_offset_amount'), 2);
        $totalAdditional = round((float) $returns->sum('additional_payment_amount'), 2);

        $summary = "En {$periodLabel} se emitieron {$count} nota(s) crédito por valor devuelto de $" .
            number_format($totalReturned, 0, ',', '.') .
            ' (reembolsado en caja/bancos: $' . number_format($totalRefunded, 0, ',', '.') .
            ', cruce cartera: $' . number_format($totalCreditOffset, 0, ',', '.') . ').';

        $rows = $returns->take(10)->map(fn (SaleReturn $r) => [
            'NOTA CRÉDITO' => $r->return_number,
            'FACTURA' => $r->sale?->invoice_number ?? 'N/A',
            'TIPO' => $r->type === 'exchange' ? 'Cambio' : 'Devolución',
            'MOTIVO' => $r->reason,
            'VALOR DEVUELTO' => '$' . number_format((float) $r->returned_total, 0, ',', '.'),
            'REEMBOLSO' => '$' . number_format((float) $r->refund_amount, 0, ',', '.'),
        ])->all();

        return new AiQueryResult(
            intent: 'returns_summary',
            summary: $summary,
            data: $rows,
            meta: [
                'domain' => 'returns',
                'period' => $period,
                'count' => $count,
                'total_returned' => $totalReturned,
                'total_refunded' => $totalRefunded,
                'total_credit_offset' => $totalCreditOffset,
                'total_additional' => $totalAdditional,
            ]
        );
    }
}

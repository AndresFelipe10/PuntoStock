<?php

namespace App\AI\Tools;

use App\AI\DTOs\AiQueryResult;
use App\Models\Purchase;
use Carbon\Carbon;

class PurchaseAiTools
{
    /**
     * Resumen de compras a proveedores registradas en el período (solo lectura).
     */
    public function purchasesSummary(int $businessId, array $filters = []): AiQueryResult
    {
        $tz = 'America/Bogota';
        $rawPeriod = strtolower(trim((string) ($filters['period'] ?? 'month')));
        $now = Carbon::now($tz);

        [$start, $end, $periodLabel] = match ($rawPeriod) {
            'today', 'hoy' => [$now->copy()->startOfDay(), $now->copy()->endOfDay(), 'hoy'],
            'yesterday', 'ayer' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay(), 'ayer'],
            'week', 'this_week', 'semana' => [$now->copy()->startOfWeek(), $now->copy()->endOfDay(), 'esta semana'],
            default => [$now->copy()->startOfMonth(), $now->copy()->endOfDay(), 'este mes'],
        };

        $baseQuery = Purchase::withoutGlobalScopes()
            ->with('supplier')
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->whereBetween('purchase_date', [$start, $end]);

        $purchases = (clone $baseQuery)
            ->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->get();

        if ($purchases->isEmpty()) {
            return new AiQueryResult(
                intent: 'purchases_summary',
                summary: "No se encontraron compras a proveedores registradas {$periodLabel} en tu negocio.",
                data: [],
                meta: [
                    'domain' => 'purchases',
                    'period' => $rawPeriod,
                    'count' => 0,
                    'total_amount' => 0.0,
                    'paid_amount' => 0.0,
                    'balance_amount' => 0.0,
                ]
            );
        }

        $count = $purchases->count();
        $totalAmount = round((float) $purchases->sum('total'), 2);
        $paidAmount = round((float) $purchases->sum('paid_amount'), 2);
        $balanceAmount = round((float) $purchases->sum('balance'), 2);

        $fmt = fn (float $v) => '$' . number_format($v, 0, ',', '.');
        $summary = "Compras a proveedores {$periodLabel}: {$count} factura(s) por {$fmt($totalAmount)} " .
            "(pagado: {$fmt($paidAmount)}, saldo por pagar: {$fmt($balanceAmount)}).";

        $rows = $purchases->take(10)->map(function (Purchase $p) use ($fmt) {
            return [
                'COMPRA' => $p->purchase_number,
                'PROVEEDOR' => $p->supplier?->name ?? 'Proveedor',
                'FECHA' => $p->purchase_date->format('d/m/Y'),
                'TOTAL' => $fmt((float) $p->total),
                'SALDO' => $fmt((float) $p->balance),
                'ESTADO' => match ($p->payableBadgeStatus()) {
                    'paid' => 'Pagada',
                    'overdue' => 'Vencida',
                    'due_soon' => 'Por vencer',
                    'partial' => 'Parcial',
                    default => 'Pendiente',
                },
            ];
        })->all();

        return new AiQueryResult(
            intent: 'purchases_summary',
            summary: $summary,
            data: $rows,
            meta: [
                'domain' => 'purchases',
                'period' => $rawPeriod,
                'count' => $count,
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'balance_amount' => $balanceAmount,
            ]
        );
    }

    /**
     * Resumen consolidado de Cuentas por Pagar (CxP) a proveedores del negocio activo (solo lectura).
     */
    public function payablesSummary(int $businessId, array $filters = []): AiQueryResult
    {
        $tz = 'America/Bogota';
        $today = Carbon::now($tz)->startOfDay();
        $todayStr = $today->toDateString();
        $soonStr = $today->copy()->addDays(7)->toDateString();

        $openPurchases = Purchase::withoutGlobalScopes()
            ->with('supplier')
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->where('balance', '>', 0)
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END ASC, due_date ASC, balance DESC')
            ->get();

        if ($openPurchases->isEmpty()) {
            return new AiQueryResult(
                intent: 'payables_summary',
                summary: 'No tienes saldos pendientes ni cuentas por pagar vencidas con tus proveedores.',
                data: [],
                meta: [
                    'domain' => 'payables',
                    'total_balance' => 0.0,
                    'pending_invoices_count' => 0,
                    'overdue_balance' => 0.0,
                    'overdue_count' => 0,
                ]
            );
        }

        $totalBalance = round((float) $openPurchases->sum('balance'), 2);
        $pendingCount = $openPurchases->count();
        $suppliersCount = $openPurchases->pluck('supplier_id')->unique()->count();

        $overdueItems = $openPurchases->filter(fn (Purchase $p) => $p->due_date !== null && $p->due_date->toDateString() < $todayStr);
        $overdueBalance = round((float) $overdueItems->sum('balance'), 2);
        $overdueCount = $overdueItems->count();

        $dueSoonItems = $openPurchases->filter(fn (Purchase $p) => $p->due_date !== null
            && $p->due_date->toDateString() >= $todayStr
            && $p->due_date->toDateString() <= $soonStr);
        $dueSoonBalance = round((float) $dueSoonItems->sum('balance'), 2);
        $dueSoonCount = $dueSoonItems->count();

        $fmt = fn (float $v) => '$' . number_format($v, 0, ',', '.');
        $summary = "Cuentas por pagar actuales: {$fmt($totalBalance)} en {$pendingCount} factura(s) de {$suppliersCount} proveedor(es). " .
            "Vencidas: {$overdueCount} por {$fmt($overdueBalance)}. " .
            "Por vencer (próx. 7 días): {$dueSoonCount} por {$fmt($dueSoonBalance)}.";

        $rows = $openPurchases->take(10)->map(function (Purchase $p) use ($fmt) {
            return [
                'COMPRA' => $p->purchase_number,
                'FACT. PROV.' => $p->supplier_invoice_number ?: 'S/N',
                'PROVEEDOR' => $p->supplier?->name ?? 'Proveedor',
                'VENCIMIENTO' => $p->due_date ? $p->due_date->format('d/m/Y') : 'Sin fecha',
                'SALDO' => $fmt((float) $p->balance),
                'ESTADO' => match ($p->payableBadgeStatus()) {
                    'overdue' => 'Vencida',
                    'due_soon' => 'Por vencer',
                    'partial' => 'Parcial',
                    default => 'Pendiente',
                },
            ];
        })->all();

        return new AiQueryResult(
            intent: 'payables_summary',
            summary: $summary,
            data: $rows,
            meta: [
                'domain' => 'payables',
                'total_balance' => $totalBalance,
                'pending_invoices_count' => $pendingCount,
                'suppliers_with_debt_count' => $suppliersCount,
                'overdue_balance' => $overdueBalance,
                'overdue_count' => $overdueCount,
                'due_soon_balance' => $dueSoonBalance,
                'due_soon_count' => $dueSoonCount,
            ]
        );
    }
}

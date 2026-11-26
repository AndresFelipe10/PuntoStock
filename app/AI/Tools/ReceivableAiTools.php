<?php

namespace App\AI\Tools;

use App\AI\DTOs\AiQueryResult;
use App\Models\Sale;
use App\Services\Sales\CreditService;

class ReceivableAiTools
{
    public function __construct(
        protected CreditService $creditService
    ) {}

    /**
     * Resumen general de Cartera / Cuentas por Cobrar del negocio activo (solo lectura).
     */
    public function summary(int $businessId, array $filters = []): AiQueryResult
    {
        $summary = $this->creditService->getPortfolioSummary($businessId);

        $totalFmt = '$' . number_format($summary['total_active_balance'], 0, ',', '.');
        $overdueFmt = '$' . number_format($summary['overdue_balance'], 0, ',', '.');
        $dueSoonFmt = '$' . number_format($summary['due_soon_balance'], 0, ',', '.');
        $collectedFmt = '$' . number_format($summary['collected_this_month'], 0, ',', '.');

        if ($summary['total_active_balance'] <= 0 && $summary['collected_this_month'] <= 0) {
            $text = 'Actualmente no tienes saldos pendientes por cobrar en Cartera ni abonos registrados en este mes.';
        } else {
            $text = "Estado actual de Cartera: saldo total pendiente {$totalFmt} ({$summary['active_credit_sales_count']} factura(s) de {$summary['debtor_customers_count']} cliente(s)). " .
                "Cartera vencida: {$overdueFmt} ({$summary['overdue_count']} factura(s)). " .
                "Por vencer en 7 días: {$dueSoonFmt} ({$summary['due_soon_count']} factura(s)). " .
                "Recaudado en abonos este mes: {$collectedFmt}.";
        }

        return new AiQueryResult(
            intent: 'receivables_summary',
            summary: $text,
            data: [
                [
                    'Concepto' => 'Cartera Total Activa',
                    'Facturas' => $summary['active_credit_sales_count'],
                    'Monto' => $totalFmt,
                ],
                [
                    'Concepto' => 'Cartera Vencida',
                    'Facturas' => $summary['overdue_count'],
                    'Monto' => $overdueFmt,
                ],
                [
                    'Concepto' => 'Por Vencer (7 días)',
                    'Facturas' => $summary['due_soon_count'],
                    'Monto' => $dueSoonFmt,
                ],
                [
                    'Concepto' => 'Recaudado este Mes (Abonos)',
                    'Facturas' => '—',
                    'Monto' => $collectedFmt,
                ],
            ],
            meta: array_merge(['domain' => 'receivables'], $summary)
        );
    }

    /**
     * Ranking de clientes con mayor saldo pendiente en cartera (solo lectura).
     */
    public function topDebtors(int $businessId, array $filters = []): AiQueryResult
    {
        $rawLimit = $filters['limit'] ?? 10;
        $limit = is_numeric($rawLimit) ? (int) $rawLimit : 10;
        $limit = max(1, min(20, $limit));

        $pendingSales = Sale::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->where('is_credit', true)
            ->where('balance', '>', 0)
            ->with('customer')
            ->get();

        if ($pendingSales->isEmpty()) {
            return new AiQueryResult(
                intent: 'top_debtors',
                summary: 'No hay clientes con saldos pendientes en cartera en este momento.',
                data: [],
                meta: ['domain' => 'receivables', 'debtors_count' => 0]
            );
        }

        $grouped = $pendingSales->groupBy(fn (Sale $sale) => $sale->customer_id ?? ('name:' . $sale->display_customer_name))
            ->map(function ($sales) {
                $first = $sales->first();
                $customer = $first->customer;
                $totalDebt = round((float) $sales->sum('balance'), 2);
                $hasOverdue = $sales->contains(fn (Sale $s) => $s->isOverdue());

                return [
                    'customer_name' => $customer?->name ?? $first->display_customer_name,
                    'phone' => $customer?->phone ?: 'Sin teléfono',
                    'invoices_count' => $sales->count(),
                    'balance_raw' => $totalDebt,
                    'is_overdue' => $hasOverdue,
                ];
            })
            ->sortByDesc('balance_raw')
            ->take($limit)
            ->values();

        $table = $grouped->map(fn ($row) => [
            'CLIENTE' => $row['customer_name'],
            'TELÉFONO' => $row['phone'],
            'FACTURAS PENDIENTES' => $row['invoices_count'],
            'SALDO PENDIENTE' => '$' . number_format($row['balance_raw'], 0, ',', '.'),
            'ESTADO' => $row['is_overdue'] ? 'Vencida' : 'Al día',
        ])->all();

        $top = $grouped->first();
        $totalListed = round((float) $grouped->sum('balance_raw'), 2);
        $summary = "Se encontraron {$grouped->count()} cliente(s) con saldo pendiente en cartera (total listado: $" .
            number_format($totalListed, 0, ',', '.') . "). Mayor deudor: {$top['customer_name']} con $" .
            number_format($top['balance_raw'], 0, ',', '.') . '.';

        return new AiQueryResult(
            intent: 'top_debtors',
            summary: $summary,
            data: $table,
            meta: [
                'domain' => 'receivables',
                'debtors_count' => $grouped->count(),
                'total_debt_listed' => $totalListed,
            ]
        );
    }
}

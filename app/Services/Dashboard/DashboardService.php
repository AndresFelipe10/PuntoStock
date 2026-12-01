<?php

namespace App\Services\Dashboard;

use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Services\Purchases\PurchaseService;
use App\Services\Sales\CreditService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    /**
     * Get operational and financial metrics strictly scoped to the specified tenant.
     * Uses America/Bogota timezone for accurate date boundaries.
     *
     * @param int $businessId
     * @param bool $isAdmin
     * @return array
     */
    public function getMetrics(int $businessId, bool $isAdmin = false): array
    {
        $nowBogota = Carbon::now('America/Bogota');
        $today = $nowBogota->copy()->startOfDay();
        $startOfMonth = $nowBogota->copy()->startOfMonth();
        $endOfMonth = $nowBogota->copy()->endOfMonth();

        // 1. Métricas de Ventas de Hoy (solo completadas)
        $todayMetrics = Sale::where('business_id', $businessId)
            ->where('status', 'completed')
            ->whereDate('sale_date', $today->toDateString())
            ->selectRaw('COUNT(*) as aggregate_count, COALESCE(SUM(total), 0) as aggregate_total')
            ->first();

        $todaySalesTotal = (float) ($todayMetrics->aggregate_total ?? 0);
        $todaySalesCount = (int) ($todayMetrics->aggregate_count ?? 0);

        $todayReturns = SaleReturn::where('business_id', $businessId)
            ->where('status', 'completed')
            ->whereDate('return_date', $today->toDateString())
            ->selectRaw('COALESCE(SUM(returned_total), 0) as ret_total, COALESCE(SUM(exchange_total), 0) as ex_total')
            ->first();
        $todayReturnsNet = round((float) ($todayReturns->ret_total ?? 0) - (float) ($todayReturns->ex_total ?? 0), 2);
        if ($todayReturnsNet != 0.0) {
            $todaySalesTotal = max(0.0, round($todaySalesTotal - $todayReturnsNet, 2));
        }

        // 2. Métricas de Ventas del Mes (solo completadas)
        $monthMetrics = Sale::where('business_id', $businessId)
            ->where('status', 'completed')
            ->whereBetween('sale_date', [$startOfMonth, $endOfMonth])
            ->selectRaw('COUNT(*) as aggregate_count, COALESCE(SUM(total), 0) as aggregate_total, COALESCE(SUM(tax_iva), 0) as aggregate_iva')
            ->first();

        $monthSalesTotal = (float) ($monthMetrics->aggregate_total ?? 0);
        $monthSalesCount = (int) ($monthMetrics->aggregate_count ?? 0);
        $monthIvaTotal = round((float) ($monthMetrics->aggregate_iva ?? 0), 2);

        $monthReturns = SaleReturn::where('business_id', $businessId)
            ->where('status', 'completed')
            ->whereBetween('return_date', [$startOfMonth, $endOfMonth])
            ->selectRaw('COALESCE(SUM(returned_total), 0) as ret_total, COALESCE(SUM(exchange_total), 0) as ex_total, COALESCE(SUM(returned_tax_iva), 0) as ret_iva, COALESCE(SUM(exchange_tax_iva), 0) as ex_iva')
            ->first();
        $monthReturnsNet = round((float) ($monthReturns->ret_total ?? 0) - (float) ($monthReturns->ex_total ?? 0), 2);
        $monthReturnsIvaNet = round((float) ($monthReturns->ret_iva ?? 0) - (float) ($monthReturns->ex_iva ?? 0), 2);
        if ($monthReturnsNet != 0.0 || $monthReturnsIvaNet != 0.0) {
            $monthSalesTotal = max(0.0, round($monthSalesTotal - $monthReturnsNet, 2));
            $monthIvaTotal = max(0.0, round($monthIvaTotal - $monthReturnsIvaNet, 2));
        }

        // 3. Métricas de Catálogo y Clientes
        $totalProducts = Product::where('business_id', $businessId)
            ->where('is_active', true)
            ->count();

        $totalCustomers = Customer::where('business_id', $businessId)
            ->where('is_active', true)
            ->count();

        // 4. Resolución de tipo de negocio
        $business = \App\Models\Business::find($businessId);
        $isRestaurant = $business ? $business->isRestaurant() : false;

        // 5. Alertas de Stock Crítico (stock <= min_stock) - Exclusivo Comercio (Retail)
        if ($isRestaurant) {
            $lowStockCount = 0;
            $outOfStockCount = 0;
            $lowStockProducts = collect();
        } else {
            $simpleLowQuery = Product::where('business_id', $businessId)
                ->where('is_active', true)
                ->where('has_variants', false)
                ->whereColumn('stock', '<=', 'min_stock');

            $variantLowQuery = \App\Models\ProductVariant::where('business_id', $businessId)
                ->where('is_active', true)
                ->whereHas('product', fn ($q) => $q->where('is_active', true)->where('has_variants', true))
                ->whereColumn('stock', '<=', 'min_stock');

            $lowStockCount = (int) (clone $simpleLowQuery)->count() + (int) (clone $variantLowQuery)->count();

            $outOfStockCount = (int) Product::where('business_id', $businessId)
                ->where('is_active', true)
                ->where('has_variants', false)
                ->where('stock', '<=', 0)
                ->count()
                + (int) \App\Models\ProductVariant::where('business_id', $businessId)
                    ->where('is_active', true)
                    ->whereHas('product', fn ($q) => $q->where('is_active', true)->where('has_variants', true))
                    ->where('stock', '<=', 0)
                    ->count();

            $simpleAlerts = (clone $simpleLowQuery)
                ->with('category')
                ->orderBy('stock', 'asc')
                ->limit(5)
                ->get();

            $variantAlerts = (clone $variantLowQuery)
                ->with('product.category')
                ->orderBy('stock', 'asc')
                ->limit(5)
                ->get()
                ->map(function ($variant) {
                    $prod = $variant->product;
                    return (object) [
                        'id' => $prod?->id,
                        'variant_id' => $variant->id,
                        'name' => ($prod?->name ?? 'Producto') . ' — Talla: ' . $variant->size_label,
                        'sku' => $variant->sku,
                        'stock' => $variant->stock,
                        'min_stock' => $variant->min_stock,
                        'category' => $prod?->category,
                    ];
                });

            $lowStockProducts = $simpleAlerts->concat($variantAlerts)
                ->sortBy(fn ($item) => (float) ($item->stock ?? 0))
                ->take(5)
                ->values();
        }

        // 6. Ventas Recientes
        $recentSales = Sale::where('business_id', $businessId)
            ->with(['customer', 'user'])
            ->latest('sale_date')
            ->latest('id')
            ->limit(5)
            ->get();

        // 7. Top 5 Productos Más Vendidos
        $topProducts = SaleDetail::join('sales', 'sale_details.sale_id', '=', 'sales.id')
            ->join('products', 'sale_details.product_id', '=', 'products.id')
            ->where('sales.business_id', $businessId)
            ->where('sales.status', 'completed')
            ->select(
                'products.id',
                'products.name',
                'products.sku',
                'products.stock',
                DB::raw('SUM(sale_details.quantity) as total_sold_quantity'),
                DB::raw('SUM(sale_details.subtotal) as total_sold_revenue')
            )
            ->groupBy('products.id', 'products.name', 'products.sku', 'products.stock')
            ->orderByDesc('total_sold_quantity')
            ->limit(5)
            ->get();

        // 8. Métricas Operativas de Restaurante (Bloque R-D)
        $restaurantMetrics = [];
        if ($isRestaurant) {
            $totalTables = \App\Models\RestaurantTable::where('business_id', $businessId)->count();
            $occupiedTables = \App\Models\RestaurantTable::where('business_id', $businessId)
                ->whereIn('status', ['occupied', 'billed'])
                ->count();

            $activeDeliveries = \App\Models\RestaurantOrder::where('business_id', $businessId)
                ->whereIn('order_type', ['delivery', 'takeout'])
                ->whereIn('status', ['open', 'in_kitchen', 'dispatched'])
                ->count();

            $todayTips = (float) Sale::where('business_id', $businessId)
                ->where('status', 'completed')
                ->whereDate('sale_date', $today->toDateString())
                ->sum('service_fee');

            $restaurantMetrics = [
                'is_restaurant' => true,
                'total_tables' => $totalTables,
                'occupied_tables' => $occupiedTables,
                'active_deliveries' => $activeDeliveries,
                'today_tips' => round($todayTips, 2),
            ];
        } else {
            $restaurantMetrics = [
                'is_restaurant' => false,
                'total_tables' => 0,
                'occupied_tables' => 0,
                'active_deliveries' => 0,
                'today_tips' => 0.00,
            ];
        }

        $baseMetrics = array_merge([
            'today_sales_count' => $todaySalesCount,
            'month_sales_count' => $monthSalesCount,
            'total_products' => $totalProducts,
            'total_customers' => $totalCustomers,
            'low_stock_count' => $lowStockCount,
            'out_of_stock_count' => $outOfStockCount,
            'low_stock_products' => $lowStockProducts,
            'recent_sales' => $recentSales,
            'top_products' => $topProducts,
        ], $restaurantMetrics);

        // Métricas Financieras: Exclusivas para Administradores
        if ($isAdmin) {
            $expenseAggregates = Expense::where('business_id', $businessId)
                ->whereBetween('issue_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
                ->selectRaw('COALESCE(SUM(amount), 0) as total_amount, COALESCE(SUM(CASE WHEN status = \'pending\' THEN amount ELSE 0 END), 0) as pending_amount')
                ->first();

            $monthExpensesTotal = (float) ($expenseAggregates->total_amount ?? 0);
            $monthExpensesPending = (float) ($expenseAggregates->pending_amount ?? 0);

            $purchaseAggregates = Purchase::where('business_id', $businessId)
                ->where('status', 'completed')
                ->whereBetween('purchase_date', [$startOfMonth, $endOfMonth])
                ->selectRaw('COALESCE(SUM(total), 0) as total_amount, COALESCE(SUM(balance), 0) as pending_amount')
                ->first();

            $monthPurchasesTotal = round((float) ($purchaseAggregates->total_amount ?? 0), 2);
            $monthPurchasesPending = round((float) ($purchaseAggregates->pending_amount ?? 0), 2);

            $monthOutflowsTotal = round($monthExpensesTotal + $monthPurchasesTotal, 2);
            $monthOutflowsPending = round($monthExpensesPending + $monthPurchasesPending, 2);

            $estimatedNetProfit = round(($monthSalesTotal - $monthIvaTotal) - $monthOutflowsTotal, 2);

            $payablesSummary = app(PurchaseService::class)->getPayablesSummary($businessId);

            $todayCreditPendingTotal = 0.00;
            $todayCreditPaymentsTotal = 0.00;
            $receivablesSummary = [
                'total_active_balance' => 0.00,
                'overdue_balance' => 0.00,
                'overdue_count' => 0,
            ];

            if (! $isRestaurant) {
                $todayCreditPendingTotal = round((float) Sale::where('business_id', $businessId)
                    ->where('status', 'completed')
                    ->where('is_credit', true)
                    ->whereDate('sale_date', $today->toDateString())
                    ->selectRaw('COALESCE(SUM(GREATEST(total - paid_amount, 0)), 0) as fiado')
                    ->value('fiado'), 2);

                $todayCreditPaymentsTotal = round((float) CreditPayment::where('business_id', $businessId)
                    ->where('status', 'completed')
                    ->whereDate('payment_date', $today->toDateString())
                    ->sum('amount'), 2);

                $receivablesSummary = app(CreditService::class)->getPortfolioSummary($businessId);
            }

            return array_merge($baseMetrics, [
                'today_sales_total' => $todaySalesTotal,
                'month_sales_total' => $monthSalesTotal,
                'month_iva_total' => $monthIvaTotal,
                'month_expenses_total' => $monthExpensesTotal,
                'month_expenses_pending' => $monthExpensesPending,
                'month_purchases_total' => $monthPurchasesTotal,
                'month_purchases_pending' => $monthPurchasesPending,
                'month_outflows_total' => $monthOutflowsTotal,
                'month_outflows_pending' => $monthOutflowsPending,
                'estimated_net_profit' => $estimatedNetProfit,
                'payables_total_balance' => $payablesSummary['total_balance'],
                'payables_pending_count' => $payablesSummary['pending_invoices_count'],
                'payables_overdue_balance' => $payablesSummary['overdue_balance'],
                'payables_overdue_count' => $payablesSummary['overdue_count'],
                'payables_due_soon_balance' => $payablesSummary['due_soon_balance'],
                'payables_due_soon_count' => $payablesSummary['due_soon_count'],
                'today_credit_pending_total' => $todayCreditPendingTotal,
                'today_credit_payments_total' => $todayCreditPaymentsTotal,
                'receivables_total_balance' => $receivablesSummary['total_active_balance'],
                'receivables_overdue_balance' => $receivablesSummary['overdue_balance'],
                'receivables_overdue_count' => $receivablesSummary['overdue_count'],
            ]);
        }

        return $baseMetrics;
    }
}

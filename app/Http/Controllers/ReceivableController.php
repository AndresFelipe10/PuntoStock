<?php

namespace App\Http\Controllers;

use App\Exceptions\Sales\InvalidSalePaymentException;
use App\Http\Requests\Sales\StoreCreditPaymentRequest;
use App\Models\Business;
use App\Models\CreditPayment;
use App\Models\Customer;
use App\Models\Sale;
use App\Services\Sales\CreditService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReceivableController extends Controller
{
    public function __construct(
        protected CreditService $creditService
    ) {}

    /**
     * Panel principal de Cartera (Cuentas por Cobrar).
     */
    public function index(Request $request): View
    {
        $businessId = (int) session('current_business_id');
        $business = Business::findOrFail($businessId);

        $search = trim((string) $request->input('search', ''));
        $statusFilter = $request->input('status', 'pending_all');
        $viewMode = $request->input('view', 'invoices') === 'customers' ? 'customers' : 'invoices';

        $todayStr = Carbon::now('America/Bogota')->toDateString();
        $dueSoonLimitStr = Carbon::now('America/Bogota')->addDays(7)->toDateString();

        $summary = $this->creditService->getPortfolioSummary($businessId);

        $query = Sale::with(['customer', 'user', 'creditPayments' => fn ($q) => $q->where('status', 'completed')->with('lines')->latest('payment_date')])
            ->where('status', 'completed')
            ->where('is_credit', true);

        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped) {
                $q->where('invoice_number', 'like', "%{$escaped}%")
                  ->orWhere('customer_name', 'like', "%{$escaped}%")
                  ->orWhere('customer_document', 'like', "%{$escaped}%")
                  ->orWhereHas('customer', function ($cq) use ($escaped) {
                      $cq->where('name', 'like', "%{$escaped}%")
                         ->orWhere('document', 'like', "%{$escaped}%")
                         ->orWhere('phone', 'like', "%{$escaped}%");
                  });
            });
        }

        match ($statusFilter) {
            'overdue' => $query->where('balance', '>', 0)->whereNotNull('due_date')->whereDate('due_date', '<', $todayStr),
            'due_soon' => $query->where('balance', '>', 0)->whereNotNull('due_date')->whereDate('due_date', '>=', $todayStr)->whereDate('due_date', '<=', $dueSoonLimitStr),
            'current' => $query->where('balance', '>', 0)->where(function ($q) use ($dueSoonLimitStr) {
                $q->whereNull('due_date')->orWhereDate('due_date', '>', $dueSoonLimitStr);
            }),
            'paid' => $query->where('balance', '<=', 0),
            default => $query->where('balance', '>', 0),
        };

        $creditSales = $query
            ->orderByRaw('CASE WHEN balance > 0 AND due_date IS NOT NULL THEN 0 ELSE 1 END')
            ->orderBy('due_date', 'asc')
            ->orderByDesc('sale_date')
            ->paginate(15)
            ->withQueryString();

        // Adjuntar URL de WhatsApp para cada factura
        $creditSales->getCollection()->transform(function (Sale $sale) use ($business) {
            $msg = $this->creditService->buildWhatsAppReminderMessageForSale($sale, $business);
            $sale->whatsapp_url = $sale->customer?->whatsappReminderUrl($msg);

            return $sale;
        });

        // Agrupación por cliente para la vista Resumen por Cliente
        $customerSummaries = collect();
        if ($viewMode === 'customers') {
            $pendingByCustomer = Sale::with('customer')
                ->where('status', 'completed')
                ->where('is_credit', true)
                ->where('balance', '>', 0)
                ->when($search !== '', function ($q) use ($search) {
                    $escaped = addcslashes($search, '%_\\');
                    $q->where(function ($sub) use ($escaped) {
                        $sub->where('customer_name', 'like', "%{$escaped}%")
                            ->orWhere('customer_document', 'like', "%{$escaped}%");
                    });
                })
                ->get()
                ->groupBy('customer_id');

            foreach ($pendingByCustomer as $custId => $custSales) {
                $cust = $custSales->first()->customer;
                if (! $cust) {
                    continue;
                }
                $overdueBal = round((float) $custSales->filter(fn ($s) => $s->isOverdue())->sum('balance'), 2);
                $totalBal = round((float) $custSales->sum('balance'), 2);
                $oldestDue = $custSales->pluck('due_date')->filter()->sort()->first();
                $msg = $this->creditService->buildWhatsAppReminderMessageForCustomer($cust, $custSales, $business);

                $customerSummaries->push([
                    'customer' => $cust,
                    'invoices_count' => $custSales->count(),
                    'total_balance' => $totalBal,
                    'overdue_balance' => $overdueBal,
                    'oldest_due_date' => $oldestDue,
                    'whatsapp_url' => $cust->whatsappReminderUrl($msg),
                ]);
            }

            $customerSummaries = $customerSummaries->sortByDesc('total_balance')->values();
        }

        return view('receivables.index', [
            'summary' => $summary,
            'creditSales' => $creditSales,
            'customerSummaries' => $customerSummaries,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'viewMode' => $viewMode,
            'business' => $business,
        ]);
    }

    /**
     * Estado de cuenta consolidado de un cliente específico.
     */
    public function customer(Customer $customer): View
    {
        $businessId = (int) session('current_business_id');
        abort_if($customer->business_id !== $businessId, 403);

        $business = Business::findOrFail($businessId);

        $creditSales = Sale::with(['user', 'creditPayments.user', 'creditPayments.lines'])
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->where('is_credit', true)
            ->orderByDesc('sale_date')
            ->get();

        $pendingSales = $creditSales->filter(fn ($s) => (float) $s->balance > 0);
        $totalBalance = round((float) $pendingSales->sum('balance'), 2);
        $overdueBalance = round((float) $pendingSales->filter(fn ($s) => $s->isOverdue())->sum('balance'), 2);

        $creditPayments = CreditPayment::with(['sale', 'user', 'lines'])
            ->where('customer_id', $customer->id)
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->get();

        $creditSales->transform(function (Sale $sale) use ($business, $customer) {
            $msg = $this->creditService->buildWhatsAppReminderMessageForSale($sale, $business);
            $sale->whatsapp_url = $customer->whatsappReminderUrl($msg);

            return $sale;
        });

        $consolidatedWhatsappUrl = $pendingSales->isNotEmpty()
            ? $customer->whatsappReminderUrl($this->creditService->buildWhatsAppReminderMessageForCustomer($customer, $pendingSales, $business))
            : null;

        return view('receivables.customer', [
            'customer' => $customer,
            'business' => $business,
            'creditSales' => $creditSales,
            'creditPayments' => $creditPayments,
            'totalBalance' => $totalBalance,
            'overdueBalance' => $overdueBalance,
            'pendingCount' => $pendingSales->count(),
            'consolidatedWhatsappUrl' => $consolidatedWhatsappUrl,
        ]);
    }

    /**
     * Registra un nuevo abono sobre una factura a crédito.
     */
    public function storePayment(StoreCreditPaymentRequest $request, Sale $sale): RedirectResponse|JsonResponse
    {
        $businessId = (int) session('current_business_id');
        abort_if($sale->business_id !== $businessId, 403);

        try {
            $payment = $this->creditService->registerPayment($sale, $request->validated(), $request->user());
        } catch (InvalidSalePaymentException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['amount' => [$e->getMessage()]],
                ], 422);
            }

            return redirect()->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }

        $sale->refresh();
        $msg = (float) $sale->balance <= 0
            ? "Abono {$payment->receipt_number} registrado por $" . number_format($payment->amount, 0, ',', '.') . ". Factura {$sale->invoice_number} saldada."
            : "Abono {$payment->receipt_number} registrado por $" . number_format($payment->amount, 0, ',', '.') . ". Saldo restante: $" . number_format($sale->balance, 0, ',', '.') . '.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $msg,
                'credit_payment_id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'balance' => (float) $sale->balance,
            ]);
        }

        return redirect()->back()
            ->with('status', $msg)
            ->with('last_credit_payment_id', $payment->id);
    }

    /**
     * Comprobante térmico 80 mm para un recibo de abono (ABN-YYYYMM-XXXX).
     */
    public function printReceipt(CreditPayment $creditPayment): View
    {
        $businessId = (int) session('current_business_id');
        abort_if($creditPayment->business_id !== $businessId, 403);

        $creditPayment->load(['sale.customer', 'sale.business', 'customer', 'user', 'lines']);
        $business = Business::findOrFail($businessId);

        // Calcular saldo previo antes de este abono si el abono está activo
        $sale = $creditPayment->sale;
        $previousBalance = $creditPayment->status === 'completed'
            ? round((float) $sale->balance + (float) $creditPayment->amount, 2)
            : round((float) $sale->balance, 2);

        return view('receivables.print-payment-receipt', [
            'payment' => $creditPayment,
            'sale' => $sale,
            'business' => $business,
            'previousBalance' => $previousBalance,
        ]);
    }

    /**
     * Anula un abono previamente registrado (Solo Administrador).
     */
    public function destroyPayment(CreditPayment $creditPayment): RedirectResponse
    {
        $businessId = (int) session('current_business_id');
        abort_if($creditPayment->business_id !== $businessId, 403);

        $cancelled = $this->creditService->cancelPayment($creditPayment);

        return redirect()->back()
            ->with('status', "Abono {$cancelled->receipt_number} anulado. El saldo de la factura {$cancelled->sale->invoice_number} fue actualizado.");
    }
}

<?php

namespace App\Http\Controllers;

use App\Exceptions\Purchases\InvalidPurchaseException;
use App\Http\Requests\Purchase\StorePurchasePaymentRequest;
use App\Http\Requests\Purchase\StorePurchaseRequest;
use App\Models\Business;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\Supplier;
use App\Services\Purchases\PurchaseService;
use App\Services\Tenant\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class PurchaseController extends Controller
{
    public function __construct(
        protected PurchaseService $purchaseService
    ) {}

    /**
     * Listado general de compras a proveedores y tablero de Cuentas por Pagar (CxP).
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Purchase::class);

        $businessId = (int) (app(TenantManager::class)->id() ?? session('current_business_id') ?? auth()->user()->business_id);

        $search = trim((string) $request->input('q', ''));
        $supplierId = $request->filled('supplier_id') ? (int) $request->input('supplier_id') : null;
        $paymentStatus = (string) $request->input('payment_status', 'all');
        $status = (string) $request->input('status', 'all');
        $from = trim((string) $request->input('from', ''));
        $to = trim((string) $request->input('to', ''));

        $todayStr = now('America/Bogota')->toDateString();
        $soonStr = now('America/Bogota')->addDays(7)->toDateString();

        $query = Purchase::with(['supplier', 'user'])
            ->where('business_id', $businessId);

        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped) {
                $q->where('purchase_number', 'like', "%{$escaped}%")
                    ->orWhere('supplier_invoice_number', 'like', "%{$escaped}%")
                    ->orWhereHas('supplier', function ($sq) use ($escaped) {
                        $sq->where('name', 'like', "%{$escaped}%")
                            ->orWhere('identification_number', 'like', "%{$escaped}%");
                    });
            });
        }

        if ($supplierId) {
            $query->where('supplier_id', $supplierId);
        }

        if ($status !== 'all' && in_array($status, ['completed', 'cancelled'], true)) {
            $query->where('status', $status);
        }

        if ($paymentStatus === 'paid') {
            $query->where('status', 'completed')->where('payment_status', 'paid');
        } elseif ($paymentStatus === 'unpaid') {
            $query->where('status', 'completed')->where('balance', '>', 0);
        } elseif ($paymentStatus === 'overdue') {
            $query->where('status', 'completed')
                ->where('balance', '>', 0)
                ->whereNotNull('due_date')
                ->where('due_date', '<', $todayStr);
        } elseif ($paymentStatus === 'due_soon') {
            $query->where('status', 'completed')
                ->where('balance', '>', 0)
                ->whereNotNull('due_date')
                ->whereBetween('due_date', [$todayStr, $soonStr]);
        } elseif (in_array($paymentStatus, ['pending', 'partial'], true)) {
            $query->where('status', 'completed')->where('payment_status', $paymentStatus);
        }

        if ($from !== '') {
            $query->whereDate('purchase_date', '>=', $from);
        }
        if ($to !== '') {
            $query->whereDate('purchase_date', '<=', $to);
        }

        $purchases = $query->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $suppliers = Supplier::where('business_id', $businessId)
            ->orderBy('name')
            ->get(['id', 'name', 'is_active']);

        $payablesSummary = $this->purchaseService->getPayablesSummary($businessId);

        return view('purchases.index', [
            'purchases' => $purchases,
            'suppliers' => $suppliers,
            'payablesSummary' => $payablesSummary,
            'search' => $search,
            'supplierId' => $supplierId,
            'paymentStatus' => $paymentStatus,
            'status' => $status,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Formulario POS para registrar una nueva factura de compra a proveedor.
     */
    public function create(Request $request): View
    {
        Gate::authorize('create', Purchase::class);

        $business = app(TenantManager::class)->get()
            ?? Business::findOrFail(session('current_business_id') ?? auth()->user()->business_id);

        $suppliers = Supplier::where('business_id', $business->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $isRestaurant = $business->isRestaurant();

        $isRetail = ! $isRestaurant;
        $initialProducts = Product::where('business_id', $business->id)
            ->where('is_active', true)
            ->where(function ($q) use ($isRestaurant) {
                $q->whereNull('product_type')
                    ->orWhere('product_type', 'standard');

                if ($isRestaurant) {
                    $q->orWhere('product_type', 'raw_material');
                }
            })
            ->with(['activeVariants'])
            ->orderBy('name')
            ->limit(25)
            ->get()
            ->map(function (Product $p) use ($business, $isRetail) {
                $hasVariants = $isRetail && $p->isStandard() && (bool) $p->has_variants;
                $variants = $hasVariants
                    ? $p->activeVariants->map(fn ($v) => [
                        'id' => $v->id,
                        'size_label' => $v->size_label,
                        'sku' => $v->sku,
                        'stock' => (float) $v->stock,
                        'min_stock' => (float) $v->min_stock,
                        'is_active' => (bool) $v->is_active,
                    ])->values()->all()
                    : [];

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'product_type' => $p->product_type ?? 'standard',
                    'is_raw_material' => $p->isRawMaterial(),
                    'base_unit' => $p->base_unit ?? 'unit',
                    'unit_abbreviation' => $p->unitAbbreviation(),
                    'stock' => (float) ($p->stock ?? 0),
                    'cost_price' => (float) ($p->cost_price ?? 0),
                    'cost_per_unit' => round($p->getBaseUnitCost(), 6),
                    'cost_reference_qty' => (float) ($p->cost_reference_qty ?? 1),
                    'cost_reference_label' => $p->cost_reference_label,
                    'sale_price' => (float) ($p->sale_price ?? 0),
                    'wholesale_price' => ($isRetail && ! $p->isRawMaterial() && $p->hasWholesalePrice()) ? (float) $p->wholesale_price : null,
                    'wholesale_min_qty' => ($isRetail && ! $p->isRawMaterial() && $p->hasWholesalePrice() && $p->wholesale_min_qty !== null) ? (float) $p->wholesale_min_qty : null,
                    'tax_rate' => $p->tax_rate !== null ? (float) $p->tax_rate : $p->effectiveTaxRate($business),
                    'effective_tax_rate' => $p->effectiveTaxRate($business),
                    'has_variants' => $hasVariants,
                    'variants' => $variants,
                ];
            })
            ->values();

        return view('purchases.create', [
            'business' => $business,
            'suppliers' => $suppliers,
            'initialProducts' => $initialProducts,
            'selectedSupplierId' => $request->filled('supplier_id') ? (int) $request->input('supplier_id') : null,
            'isVatResponsible' => $business->isVatResponsible(),
            'isRestaurant' => $isRestaurant,
            'defaultTaxRate' => $business->isVatResponsible() ? (int) ($business->default_tax_rate ?? 19) : 0,
        ]);
    }

    /**
     * Registra la compra a proveedor de forma atómica.
     */
    public function store(StorePurchaseRequest $request): RedirectResponse|JsonResponse
    {
        Gate::authorize('create', Purchase::class);

        $business = app(TenantManager::class)->get();

        try {
            $purchase = $this->purchaseService->createPurchase($request->validated(), $request->user(), $business);
        } catch (InvalidPurchaseException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                ], 422);
            }

            $field = str_contains(mb_strtolower($e->getMessage()), 'factura n°')
                ? 'supplier_invoice_number'
                : 'purchase_error';

            return back()
                ->withErrors([$field => $e->getMessage()])
                ->with('error', $e->getMessage())
                ->withInput();
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => "Compra {$purchase->purchase_number} registrada exitosamente.",
                'purchase' => $purchase,
            ], 201);
        }

        return redirect()->route('purchases.show', $purchase)
            ->with('status', "Compra {$purchase->purchase_number} registrada exitosamente y stock actualizado en Kardex.");
    }

    /**
     * Detalle completo de una factura de compra, ítems, Kardex y pagos asociados.
     */
    public function show(Purchase $purchase): View
    {
        Gate::authorize('view', $purchase);

        $purchase->load([
            'business',
            'supplier',
            'user',
            'items.product',
            'items.variant',
            'payments' => fn ($q) => $q->latest('payment_date')->latest('id'),
            'payments.lines',
            'payments.user',
            'inventoryMovements' => fn ($q) => $q->latest('id'),
            'inventoryMovements.product',
            'inventoryMovements.variant',
        ]);

        return view('purchases.show', [
            'purchase' => $purchase,
        ]);
    }

    /**
     * Anula una factura de compra completa (requiere pagos anulados previamente y stock suficiente).
     */
    public function destroy(Purchase $purchase): RedirectResponse
    {
        Gate::authorize('cancel', $purchase);

        try {
            $this->purchaseService->cancelPurchase($purchase, request()->user());
        } catch (InvalidPurchaseException $e) {
            return redirect()->route('purchases.show', $purchase)
                ->with('error', $e->getMessage());
        }

        return redirect()->route('purchases.show', $purchase)
            ->with('status', "Compra {$purchase->purchase_number} anulada y revertida en inventario.");
    }

    /**
     * Vista imprimible formato Carta / A4 del comprobante de ingreso de compra.
     */
    public function print(Purchase $purchase): View
    {
        Gate::authorize('view', $purchase);

        $purchase->load([
            'business',
            'supplier',
            'user',
            'items.product',
            'items.variant',
            'payments' => fn ($q) => $q->where('status', 'completed')->with('lines')->orderBy('payment_date'),
        ]);

        return view('purchases.print', [
            'purchase' => $purchase,
            'business' => $purchase->business ?? app(TenantManager::class)->get(),
        ]);
    }

    /**
     * Registra un pago o abono posterior (simple o mixto) sobre una factura de compra.
     */
    public function storePayment(StorePurchasePaymentRequest $request, Purchase $purchase): RedirectResponse|JsonResponse
    {
        Gate::authorize('pay', $purchase);

        try {
            $payment = $this->purchaseService->registerPayment($purchase, $request->validated(), $request->user());
        } catch (InvalidPurchaseException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                ], 422);
            }

            return redirect()->route('purchases.show', $purchase)
                ->withErrors(['payment_error' => $e->getMessage()])
                ->with('error', $e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => "Comprobante {$payment->receipt_number} registrado exitosamente.",
                'payment' => $payment,
            ], 201);
        }

        return redirect()->route('purchases.show', $purchase)
            ->with('status', "Abono {$payment->receipt_number} registrado exitosamente.");
    }

    /**
     * Anula un pago individual al proveedor y recalcula el saldo de la factura.
     */
    public function destroyPayment(Purchase $purchase, PurchasePayment $payment): RedirectResponse
    {
        abort_if((int) $payment->purchase_id !== (int) $purchase->id, 404);
        abort_if((int) $payment->business_id !== (int) session('current_business_id'), 403);
        Gate::authorize('cancelPayment', $purchase);

        try {
            $this->purchaseService->cancelPayment($payment, request()->user());
        } catch (InvalidPurchaseException $e) {
            return redirect()->route('purchases.show', $purchase)
                ->with('error', $e->getMessage());
        }

        return redirect()->route('purchases.show', $purchase)
            ->with('status', "Comprobante {$payment->receipt_number} anulado y saldo pendiente recalculado.");
    }

    /**
     * Recibo térmico 80 mm de egreso / pago a proveedor.
     */
    public function printPaymentReceipt(Purchase $purchase, PurchasePayment $payment): View
    {
        abort_if((int) $payment->purchase_id !== (int) $purchase->id, 404);
        abort_if((int) $payment->business_id !== (int) session('current_business_id'), 403);
        Gate::authorize('view', $purchase);

        $payment->load([
            'purchase.business',
            'purchase.supplier',
            'supplier',
            'user',
            'lines',
        ]);

        return view('purchases.print-payment-receipt', [
            'purchase' => $payment->purchase,
            'payment' => $payment,
            'business' => $payment->purchase?->business ?? app(TenantManager::class)->get(),
        ]);
    }
}

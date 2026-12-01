<?php

namespace App\Http\Controllers;

use App\Enums\PaymentMethod;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\Sales\InvalidSaleItemException;
use App\Exceptions\Sales\InvalidSalePaymentException;
use App\Http\Requests\Sale\ConvertQuotationRequest;
use App\Http\Requests\Sale\StoreQuotationRequest;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\Sales\QuotationService;
use App\Services\Tenant\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class QuotationController extends Controller
{
    public function __construct(
        protected QuotationService $quotationService
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Quotation::class);

        $businessId = (int) session('current_business_id');
        $todayStr = now('America/Bogota')->toDateString();
        $startOfMonth = now('America/Bogota')->startOfMonth();
        $endOfMonth = now('America/Bogota')->endOfMonth();

        // KPIs agregados del módulo de Cotizaciones
        $validPendingQuery = Quotation::where('business_id', $businessId)
            ->where('status', 'pending')
            ->whereDate('valid_until', '>=', $todayStr);

        $kpis = [
            'active_count' => (int) (clone $validPendingQuery)->count(),
            'active_total' => round((float) (clone $validPendingQuery)->sum('total'), 2),
            'converted_month_count' => (int) Quotation::where('business_id', $businessId)
                ->where('status', 'converted')
                ->whereBetween('quotation_date', [$startOfMonth, $endOfMonth])
                ->count(),
            'expired_count' => (int) Quotation::where('business_id', $businessId)
                ->where('status', 'pending')
                ->whereDate('valid_until', '<', $todayStr)
                ->count(),
        ];

        $query = Quotation::with(['customer', 'user', 'convertedSale'])
            ->where('business_id', $businessId);

        $statusFilter = $request->input('status', '');
        if ($statusFilter === 'pending') {
            $query->where('status', 'pending')->whereDate('valid_until', '>=', $todayStr);
        } elseif ($statusFilter === 'expired') {
            $query->where('status', 'pending')->whereDate('valid_until', '<', $todayStr);
        } elseif (in_array($statusFilter, ['converted', 'cancelled'], true)) {
            $query->where('status', $statusFilter);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped) {
                $q->where('quotation_number', 'like', "%{$escaped}%")
                    ->orWhere('customer_name', 'like', "%{$escaped}%")
                    ->orWhere('customer_document', 'like', "%{$escaped}%");
            });
        }

        $quotations = $query->latest('quotation_date')->latest('id')->paginate(15)->withQueryString();

        return view('quotations.index', [
            'quotations' => $quotations,
            'kpis' => $kpis,
            'search' => $search,
            'selectedStatus' => $statusFilter,
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', Quotation::class);

        $business = app(TenantManager::class)->get()
            ?? Business::find(session('current_business_id'));

        $products = Product::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('product_type')
                    ->orWhere('product_type', '!=', 'raw_material');
            })
            ->with(['activeVariants'])
            ->orderBy('name')
            ->get();

        $isRetail = $business ? $business->isRetail() : true;
        $catalogProducts = $products->map(function ($p) use ($business, $isRetail) {
            $hasVariants = $isRetail && $p->isStandard() && (bool) $p->has_variants;

            return [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'sale_price' => (float) $p->sale_price,
                'price' => (float) $p->sale_price,
                'wholesale_price' => ($isRetail && $p->isStandard() && $p->hasWholesalePrice()) ? (float) $p->wholesale_price : null,
                'wholesale_min_qty' => ($isRetail && $p->isStandard() && $p->hasWholesalePrice() && $p->wholesale_min_qty !== null) ? (float) $p->wholesale_min_qty : null,
                'tax_rate' => $p->tax_rate !== null ? (float) $p->tax_rate : null,
                'effective_tax_rate' => $p->effectiveTaxRate($business),
                'stock' => (float) $p->stock,
                'product_type' => $p->product_type ?? 'standard',
                'is_standard' => $p->isStandard(),
                'has_variants' => $hasVariants,
                'variants' => $hasVariants
                    ? $p->activeVariants->map(fn ($v) => [
                        'id' => $v->id,
                        'size_label' => $v->size_label,
                        'sku' => $v->sku,
                        'stock' => (float) $v->stock,
                        'min_stock' => (float) $v->min_stock,
                    ])->values()->all()
                    : [],
            ];
        })->values();

        $selectedCustomer = old('customer_id') ? Customer::find(old('customer_id')) : null;

        return view('quotations.create', [
            'products' => $products,
            'catalogProducts' => $catalogProducts,
            'selectedCustomer' => $selectedCustomer,
            'defaultCustomerName' => config('sales.default_customer_name', 'CONSUMIDOR FINAL'),
            'defaultCustomerDocument' => config('sales.default_customer_document', '222222222222'),
            'businessTaxEnabled' => $business?->isVatResponsible() ?? false,
            'businessDefaultTaxRate' => (float) ($business->default_tax_rate ?? 19.0),
            'businessTaxIncluded' => (bool) ($business->tax_included ?? true),
        ]);
    }

    public function store(StoreQuotationRequest $request): RedirectResponse
    {
        try {
            $quotation = $this->quotationService->createQuotation(
                data: $request->validated(),
                businessId: (int) session('current_business_id'),
                userId: (int) auth()->id()
            );

            return redirect()->route('quotations.show', $quotation)
                ->with('status', "Cotización {$quotation->quotation_number} generada exitosamente.");
        } catch (InvalidSaleItemException $e) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['items' => $e->getMessage()])
                ->with('error', $e->getMessage());
        }
    }

    public function show(Quotation $quotation): View
    {
        Gate::authorize('view', $quotation);

        $quotation->load(['items.product', 'items.variant', 'customer', 'user', 'convertedSale', 'business']);
        $business = $quotation->business ?? app(TenantManager::class)->get();

        $waMessage = $this->quotationService->buildWhatsAppMessage($quotation, $business);
        $waUrl = $quotation->whatsappShareUrl($waMessage);

        // Verificación informativa de stock actual para alertar antes de convertir (talla específica o producto)
        $stockAlerts = [];
        foreach ($quotation->items as $item) {
            $prod = $item->product;
            if (! $prod || ! $prod->is_active) {
                $stockAlerts[] = "{$item->product_name}: producto inactivo o no disponible.";
            } elseif ($item->product_variant_id !== null) {
                $variant = $item->variant;
                $sizeLabel = $item->display_variant_label ?: $variant?->size_label ?: '';
                $labelPrefix = $sizeLabel !== '' ? "{$item->product_name} (Talla {$sizeLabel})" : $item->product_name;
                if (! $variant || ! $variant->is_active) {
                    $stockAlerts[] = "{$labelPrefix}: talla inactiva o no disponible.";
                } elseif ((float) $variant->stock < (float) $item->quantity) {
                    $availFmt = Product::formatQuantityValue($variant->stock);
                    $qtyFmt = Product::formatQuantityValue($item->quantity);
                    $stockAlerts[] = "{$labelPrefix}: stock actual ({$availFmt}) menor al cotizado ({$qtyFmt}).";
                }
            } elseif ($prod->isStandard() && (float) $prod->stock < (float) $item->quantity) {
                $stockAlerts[] = "{$item->product_name}: stock actual ({$prod->stock}) menor al cotizado ({$item->quantity}).";
            }
        }

        $customers = Customer::where('business_id', $quotation->business_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('quotations.show', [
            'quotation' => $quotation,
            'waUrl' => $waUrl,
            'stockAlerts' => $stockAlerts,
            'paymentMethods' => PaymentMethod::cases(),
            'customers' => $customers,
        ]);
    }

    public function print(Quotation $quotation): View
    {
        Gate::authorize('view', $quotation);

        $quotation->load(['items.product', 'items.variant', 'customer', 'user', 'business']);
        $business = $quotation->business ?? Business::findOrFail(session('current_business_id'));

        return view('quotations.print', [
            'quotation' => $quotation,
            'business' => $business,
        ]);
    }

    public function convert(ConvertQuotationRequest $request, Quotation $quotation): RedirectResponse|JsonResponse
    {
        try {
            $sale = $this->quotationService->convertToSale(
                quotation: $quotation,
                conversionData: $request->validated(),
                userId: (int) auth()->id()
            );

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => "Cotización {$quotation->quotation_number} convertida en la venta {$sale->invoice_number}.",
                    'sale_id' => $sale->id,
                    'invoice_number' => $sale->invoice_number,
                ]);
            }

            return redirect()->route('sales.show', $sale)
                ->with('status', "Cotización {$quotation->quotation_number} convertida en la venta {$sale->invoice_number}.");
        } catch (InsufficientStockException | InvalidSaleItemException | InvalidSalePaymentException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['payments' => [$e->getMessage()]],
                ], 422);
            }

            return redirect()->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }
    }

    public function destroy(Quotation $quotation): RedirectResponse
    {
        Gate::authorize('delete', $quotation);

        try {
            $this->quotationService->cancelQuotation($quotation);

            return redirect()->route('quotations.show', $quotation)
                ->with('status', "Cotización {$quotation->quotation_number} anulada correctamente.");
        } catch (InvalidSaleItemException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}

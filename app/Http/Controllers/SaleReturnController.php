<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\Sales\InvalidSaleItemException;
use App\Exceptions\Sales\InvalidSalePaymentException;
use App\Http\Requests\Sale\StoreSaleReturnRequest;
use App\Models\Business;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\Sales\SaleReturnService;
use App\Services\Tenant\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class SaleReturnController extends Controller
{
    public function __construct(
        protected SaleReturnService $saleReturnService
    ) {}

    public function create(Sale $sale): View|RedirectResponse
    {
        Gate::authorize('create', SaleReturn::class);
        abort_if((int) $sale->business_id !== (int) session('current_business_id'), 403);

        if ($sale->status !== 'completed') {
            return redirect()->route('sales.show', $sale)
                ->with('error', 'No es posible registrar devoluciones sobre una factura anulada.');
        }

        $sale->load(['details.product', 'details.variant', 'customer', 'business']);
        $returnableMap = $this->saleReturnService->getReturnableQuantities($sale);
        $hasRemaining = collect($returnableMap)->contains(fn ($r) => $r['remaining_qty'] > 0);

        if (! $hasRemaining) {
            return redirect()->route('sales.show', $sale)
                ->with('info', 'Todos los productos de esta factura ya fueron devueltos.');
        }

        $business = $sale->business ?? app(TenantManager::class)->get();
        $products = Product::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('product_type')
                    ->orWhere('product_type', 'standard');
            })
            ->with('activeVariants')
            ->orderBy('name')
            ->get();

        $isRetail = $business ? $business->isRetail() : true;
        $catalogProducts = $products->map(function ($p) use ($business, $isRetail) {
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
                'sale_price' => (float) $p->sale_price,
                'wholesale_price' => ($isRetail && $p->hasWholesalePrice()) ? (float) $p->wholesale_price : null,
                'wholesale_min_qty' => ($isRetail && $p->hasWholesalePrice() && $p->wholesale_min_qty !== null) ? (float) $p->wholesale_min_qty : null,
                'stock' => (float) $p->stock,
                'effective_tax_rate' => $p->effectiveTaxRate($business),
                'has_variants' => $hasVariants,
                'variants' => $variants,
            ];
        })->values();

        $returnableJson = collect($returnableMap)->map(function ($entry) use ($sale) {
            $detail = $entry['detail'];
            if ((float) ($detail->base_amount ?? 0) > 0 || (float) ($detail->tax_amount ?? 0) > 0) {
                $netTotal = round((float) $detail->base_amount + (float) $detail->tax_amount, 2);
            } else {
                $discountPct = (float) ($sale->discount_percentage ?? 0);
                if ($discountPct <= 0 && (float) $sale->discount > 0 && (float) $sale->subtotal > 0) {
                    $discountPct = ((float) $sale->discount / (float) $sale->subtotal) * 100;
                }
                $netTotal = max(0.0, round((float) $detail->subtotal - ((float) $detail->subtotal * ($discountPct / 100)), 2));
            }
            $netUnitValue = $entry['original_qty'] > 0 ? round($netTotal / $entry['original_qty'], 4) : 0;

            return [
                'sale_detail_id' => $detail->id,
                'name' => $detail->product?->name ?? 'Producto',
                'variant_label' => $detail->display_variant_label,
                'sku' => $detail->product_sku ?: ($detail->variant?->sku ?: ($detail->product?->sku ?? '')),
                'original_qty' => $entry['original_qty'],
                'returned_qty' => $entry['returned_qty'],
                'remaining_qty' => $entry['remaining_qty'],
                'net_unit_value' => $netUnitValue,
                'price_type' => $detail->price_type ?? 'retail',
            ];
        })->values();

        return view('sale-returns.create', [
            'sale' => $sale,
            'business' => $business,
            'returnableMap' => $returnableMap,
            'returnableJson' => $returnableJson,
            'catalogProducts' => $catalogProducts,
            'businessTaxEnabled' => $business?->isVatResponsible() ?? false,
            'businessTaxIncluded' => (bool) ($business->tax_included ?? true),
        ]);
    }

    public function store(StoreSaleReturnRequest $request, Sale $sale): RedirectResponse|JsonResponse
    {
        abort_if((int) $sale->business_id !== (int) session('current_business_id'), 403);

        try {
            $saleReturn = $this->saleReturnService->processReturnOrExchange(
                sale: $sale,
                data: $request->validated(),
                userId: (int) auth()->id()
            );

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => "Nota Crédito {$saleReturn->return_number} registrada exitosamente.",
                    'sale_return_id' => $saleReturn->id,
                    'return_number' => $saleReturn->return_number,
                ], 201);
            }

            return redirect()->route('sales.show', $sale)
                ->with('status', "Nota Crédito {$saleReturn->return_number} registrada exitosamente.")
                ->with('last_sale_return_id', $saleReturn->id);
        } catch (InsufficientStockException | InvalidSaleItemException | InvalidSalePaymentException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['additional_payments' => [$e->getMessage()]],
                ], 422);
            }

            return redirect()->back()
                ->withInput()
                ->withErrors(['additional_payments' => $e->getMessage()])
                ->with('error', $e->getMessage());
        }
    }

    public function printReceipt(SaleReturn $saleReturn): View
    {
        Gate::authorize('view', $saleReturn);
        abort_if((int) $saleReturn->business_id !== (int) session('current_business_id'), 403);

        $saleReturn->load(['sale', 'customer', 'user', 'items.product', 'items.variant', 'exchangeItems.product', 'exchangeItems.variant', 'payments', 'business']);
        $business = $saleReturn->business ?? Business::findOrFail(session('current_business_id'));

        return view('sale-returns.print-receipt', [
            'saleReturn' => $saleReturn,
            'business' => $business,
        ]);
    }

    public function printInvoice(SaleReturn $saleReturn): View
    {
        Gate::authorize('view', $saleReturn);
        abort_if((int) $saleReturn->business_id !== (int) session('current_business_id'), 403);

        $saleReturn->load(['sale', 'customer', 'user', 'items.product', 'items.variant', 'exchangeItems.product', 'exchangeItems.variant', 'payments', 'business']);
        $business = $saleReturn->business ?? Business::findOrFail(session('current_business_id'));

        return view('sale-returns.print-invoice', [
            'saleReturn' => $saleReturn,
            'business' => $business,
        ]);
    }
}

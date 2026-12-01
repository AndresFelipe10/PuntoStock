<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStockException;
use App\Http\Requests\Inventory\StoreInventoryMovementRequest;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Services\Inventory\InventoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class InventoryController extends Controller
{
    /**
     * Display a listing of inventory movements.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', InventoryMovement::class);

        $query = InventoryMovement::with(['product', 'variant', 'user']);

        if ($productId = $request->input('product_id')) {
            $query->where('product_id', $productId);
        }

        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }

        if ($dateFrom = $request->input('date_from')) {
            $query->whereDate('movement_date', '>=', $dateFrom);
        }

        if ($dateTo = $request->input('date_to')) {
            $query->whereDate('movement_date', '<=', $dateTo);
        }

        $movements = $query->latest('movement_date')->paginate(20)->withQueryString();
        $products = Product::where(function ($q) {
            $q->whereIn('product_type', ['standard', 'raw_material'])
              ->orWhereNull('product_type');
        })->orderBy('name')->get();

        return view('inventory.index', [
            'movements' => $movements,
            'products' => $products,
            'selectedProduct' => $productId,
            'selectedType' => $type,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ]);
    }

    /**
     * Show the form for creating a new inventory movement.
     */
    public function create(Request $request): View
    {
        Gate::authorize('create', InventoryMovement::class);

        $products = Product::where('is_active', true)
            ->where(function ($q) {
                $q->whereIn('product_type', ['standard', 'raw_material'])
                  ->orWhereNull('product_type');
            })
            ->with(['activeVariants'])
            ->orderBy('name')
            ->get();
        $selectedProductId = $request->input('product_id');

        $productVariantsMap = $products->filter(fn ($p) => (bool) $p->has_variants)
            ->mapWithKeys(fn ($p) => [
                $p->id => $p->activeVariants->map(fn ($v) => [
                    'id' => $v->id,
                    'size_label' => $v->size_label,
                    'sku' => $v->sku,
                    'stock' => (float) $v->stock,
                ])->values(),
            ]);

        return view('inventory.create', [
            'products' => $products,
            'selectedProductId' => $selectedProductId,
            'selectedVariantId' => $request->input('variant_id'),
            'productVariantsMap' => $productVariantsMap,
        ]);
    }

    /**
     * Store a newly created inventory movement in storage.
     */
    public function store(StoreInventoryMovementRequest $request, InventoryService $inventoryService): RedirectResponse
    {
        try {
            $variantId = $request->filled('product_variant_id') ? (int) $request->input('product_variant_id') : null;

            $movement = $inventoryService->registerMovement(
                product: (int) $request->product_id,
                type: $request->type,
                quantity: (float) $request->quantity,
                reason: $request->reason,
                userId: $request->user()->id,
                saleId: null,
                purchaseId: null,
                variantId: $variantId
            );

            // Actualización opcional del costo de compra en entradas de inventario
            if ($request->filled('new_cost_price') && $request->type === \App\Models\InventoryMovement::TYPE_ENTRY) {
                $rawNewCost = $request->input('new_cost_price');
                $cleanCost = (float) preg_replace('/[^0-9]/', '', $rawNewCost);
                if ($cleanCost > 0) {
                    $prod = \App\Models\Product::find($request->product_id);
                    if ($prod) {
                        $prod->cost_price = $cleanCost;
                        $refQty = (float) ($prod->cost_reference_qty ?: 1);
                        $prod->cost_per_unit = round($cleanCost / $refQty, 6);
                        $prod->save();
                    }
                }
            }

            $movement->loadMissing('variant');
            $targetLabel = $movement->product->name . ($movement->variant ? " (Talla {$movement->variant->size_label})" : '');

            return redirect()->route('inventory.index')
                ->with('status', "Movimiento registrado exitosamente. Nuevo stock para '{$targetLabel}': {$movement->new_stock} unidades.");
        } catch (InsufficientStockException | \InvalidArgumentException $e) {
            return back()->withInput()->withErrors([
                'quantity' => $e->getMessage(),
            ]);
        }
    }
}

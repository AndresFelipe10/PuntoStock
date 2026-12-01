<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Barcode\Code128SvgGenerator;
use App\Services\Tenant\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ProductBarcodeController extends Controller
{
    public function __construct(
        protected Code128SvgGenerator $barcodeGenerator
    ) {}

    /**
     * Constructor de lote de etiquetas de código de barras SKU (solo comercios Retail).
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Product::class);

        $business = app(TenantManager::class)->get();
        $products = Product::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('product_type')
                    ->orWhere('product_type', 'standard');
            })
            ->with(['activeVariants'])
            ->orderBy('name')
            ->get();

        $preselectedIds = collect($request->input('product_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if (empty($preselectedIds) && $products->isNotEmpty()) {
            $preselectedIds = [$products->first()->id];
        }

        return view('products.labels', [
            'business' => $business,
            'products' => $products,
            'preselectedIds' => $preselectedIds,
            'defaultLayout' => $request->input('layout', 'thermal_50x25'),
        ]);
    }

    /**
     * Vista de impresión para un lote personalizado de etiquetas.
     */
    public function printBatch(Request $request): View
    {
        Gate::authorize('viewAny', Product::class);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.copies' => ['required', 'integer', 'min:1', 'max:100'],
            'layout' => ['nullable', 'in:thermal_50x25,thermal_80mm,letter_3col'],
            'show_business_name' => ['nullable', 'boolean'],
            'show_price' => ['nullable', 'boolean'],
            'show_sku' => ['nullable', 'boolean'],
        ], [
            'items.required' => 'Selecciona al menos un producto para imprimir sus etiquetas.',
            'items.min' => 'Selecciona al menos un producto para imprimir sus etiquetas.',
        ]);

        $business = app(TenantManager::class)->get();
        $businessId = $business?->id ?? (int) session('current_business_id');

        $requestedIds = collect($validated['items'])->pluck('product_id')->unique()->all();
        $productsById = Product::where('business_id', $businessId)
            ->whereIn('id', $requestedIds)
            ->get()
            ->keyBy('id');

        $requestedVariantIds = collect($validated['items'])->pluck('variant_id')->filter()->unique()->all();
        $variantsById = ! empty($requestedVariantIds)
            ? ProductVariant::where('business_id', $businessId)
                ->whereIn('id', $requestedVariantIds)
                ->get()
                ->keyBy('id')
            : collect();

        $labels = [];
        foreach ($validated['items'] as $entry) {
            $product = $productsById->get((int) $entry['product_id']);
            if (! $product) {
                continue;
            }

            $variant = null;
            if (! empty($entry['variant_id'])) {
                $candidateVariant = $variantsById->get((int) $entry['variant_id']);
                if (! $candidateVariant || (int) $candidateVariant->product_id !== (int) $product->id) {
                    continue;
                }
                $variant = $candidateVariant;
            }

            $skuToEncode = (string) ($variant?->sku ?: $product->sku);
            $copies = min(100, max(1, (int) $entry['copies']));
            $svg = $this->barcodeGenerator->generateSvg($skuToEncode);
            for ($i = 0; $i < $copies; $i++) {
                $labels[] = [
                    'product' => $product,
                    'variant' => $variant,
                    'sku' => $skuToEncode,
                    'svg' => $svg,
                ];
            }
        }

        abort_if(empty($labels), 422, 'No se encontraron productos válidos del negocio activo para generar etiquetas.');

        return view('products.labels-print', [
            'business' => $business,
            'labels' => $labels,
            'layout' => $validated['layout'] ?? 'thermal_50x25',
            'showBusinessName' => $request->boolean('show_business_name', true),
            'showPrice' => $request->boolean('show_price', true),
            'showSku' => $request->boolean('show_sku', true),
        ]);
    }

    /**
     * Impresión rápida de etiqueta individual para un producto puntual.
     */
    public function printSingle(Request $request, Product $product): View
    {
        Gate::authorize('view', $product);

        $copies = min(100, max(1, (int) $request->input('copies', 1)));
        $layout = in_array($request->input('layout'), ['thermal_50x25', 'thermal_80mm', 'letter_3col'], true)
            ? $request->input('layout')
            : 'thermal_50x25';

        $business = app(TenantManager::class)->get();
        $variant = null;
        if ($request->filled('variant_id')) {
            $variant = ProductVariant::where('business_id', $product->business_id)
                ->where('product_id', $product->id)
                ->find((int) $request->input('variant_id'));
        }

        $skuToEncode = (string) ($variant?->sku ?: $product->sku);
        $svg = $this->barcodeGenerator->generateSvg($skuToEncode);

        $labels = array_fill(0, $copies, [
            'product' => $product,
            'variant' => $variant,
            'sku' => $skuToEncode,
            'svg' => $svg,
        ]);

        return view('products.labels-print', [
            'business' => $business,
            'labels' => $labels,
            'layout' => $layout,
            'showBusinessName' => $request->boolean('show_business_name', true),
            'showPrice' => $request->boolean('show_price', true),
            'showSku' => $request->boolean('show_sku', true),
        ]);
    }
}

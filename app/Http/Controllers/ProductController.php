<?php

namespace App\Http\Controllers;

use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Barcode\Code128SvgGenerator;
use App\Services\ProductImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ProductController extends Controller
{
    /**
     * Display a listing of the products.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Product::class);

        $query = Product::with(['category', 'variants']);

        if ($search = $request->input('search')) {
            $escaped = addcslashes(trim((string) $search), '%_\\');
            $query->where(function ($q) use ($escaped) {
                $q->where('name', 'like', "%{$escaped}%")
                  ->orWhere('sku', 'like', "%{$escaped}%")
                  ->orWhere('description', 'like', "%{$escaped}%")
                  ->orWhereHas('variants', function ($vq) use ($escaped) {
                      $vq->where('sku', 'like', "%{$escaped}%")
                         ->orWhere('size_label', 'like', "%{$escaped}%");
                  });
            });
        }

        if ($categoryId = $request->input('category_id')) {
            $query->where('category_id', $categoryId);
        }

        if ($request->filled('status')) {
            $query->where('is_active', $request->boolean('status'));
        }

        if ($request->boolean('low_stock')) {
            $query->where(function ($q) {
                $q->where(function ($simpleQ) {
                    $simpleQ->where('has_variants', false)
                        ->whereColumn('stock', '<=', 'min_stock');
                })->orWhere(function ($varQ) {
                    $varQ->where('has_variants', true)
                        ->whereHas('activeVariants', fn ($av) => $av->whereColumn('stock', '<=', 'min_stock'));
                });
            });
        }

        $tenant = app(\App\Services\Tenant\TenantManager::class)->get();
        $isRestaurant = $tenant?->isRestaurant() ?? false;
        $tab = $request->input('tab', 'all');

        if ($isRestaurant) {
            if ($tab === 'menu') {
                $query->where('product_type', 'dish');
            } elseif ($tab === 'merchandise') {
                $query->where('product_type', 'standard');
            } elseif ($tab === 'ingredients') {
                $query->where('product_type', 'raw_material');
            }
        }

        $products = $query->latest()->paginate(15)->withQueryString();
        $categories = Category::where('is_active', true)->orderBy('name')->get();

        return view('products.index', [
            'products' => $products,
            'categories' => $categories,
            'search' => $search,
            'selectedCategory' => $categoryId,
            'selectedStatus' => $request->input('status'),
            'lowStockOnly' => $request->boolean('low_stock'),
            'activeTab' => $tab,
        ]);
    }

    /**
     * Show the form for creating a new product.
     */
    public function create(): View
    {
        Gate::authorize('create', Product::class);

        $categories = Category::where('is_active', true)->orderBy('name')->get();
        $tenant = app(\App\Services\Tenant\TenantManager::class)->get();
        $isRestaurant = $tenant?->isRestaurant() ?? false;

        $availableIngredients = $isRestaurant
            ? Product::where('business_id', $tenant->id)
                ->whereIn('product_type', ['standard', 'raw_material'])
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
            : collect();

        return view('products.create', [
            'categories' => $categories,
            'availableIngredients' => $availableIngredients,
        ]);
    }

    /**
     * Store a newly created product in storage.
     */
    public function store(StoreProductRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $variantsPayload = $data['variants'] ?? [];
        unset($data['variants']);
        $recipeItems = $request->input('recipe_items', []);

        $product = DB::transaction(function () use ($data, $variantsPayload, $recipeItems) {
            $tenantId = app(\App\Services\Tenant\TenantManager::class)->id();
            if (empty($data['sku'])) {
                $data['sku'] = Product::generateUniqueSku($tenantId, $data['product_type'] ?? 'standard');
            }

            if (! empty($data['has_variants'])) {
                $data['stock'] = 0;
                $data['initial_stock'] = 0;
                $data['min_stock'] = 0;
            }

            $created = Product::create($data);

            if ($created->has_variants && ! empty($variantsPayload)) {
                foreach ($variantsPayload as $index => $variantData) {
                    $sizeLabel = trim((string) ($variantData['size_label'] ?? ''));
                    $variantSku = ProductVariant::resolveSkuForVariant(
                        $variantData['sku'] ?? null,
                        (string) $created->sku
                    );

                    ProductVariant::create([
                        'business_id' => $created->business_id,
                        'product_id' => $created->id,
                        'size_label' => $sizeLabel,
                        'sku' => $variantSku,
                        'stock' => round((float) ($variantData['stock'] ?? 0), 3),
                        'min_stock' => round((float) ($variantData['min_stock'] ?? 0), 3),
                        'sort_order' => $index,
                        'is_active' => (bool) ($variantData['is_active'] ?? true),
                    ]);
                }

                $syncedStock = $created->syncStockFromVariants();
                $created->update(['initial_stock' => $syncedStock]);
            }

            if (!empty($recipeItems) && ($created->product_type === 'dish' || empty($created->product_type))) {
                $created->syncRecipeItems($recipeItems);
            }

            return $created;
        });

        return redirect()->route('products.index')
            ->with('status', "Producto '{$product->name}' (SKU: {$product->sku}) registrado exitosamente.");
    }

    /**
     * Display the specified product.
     */
    public function show(Product $product, Code128SvgGenerator $barcodeGenerator): View
    {
        Gate::authorize('view', $product);

        $product->load(['category', 'variants', 'recipeItems.ingredient', 'inventoryMovements' => function ($q) {
            $q->with('variant')->latest()->take(10);
        }]);

        $tenant = app(\App\Services\Tenant\TenantManager::class)->get();
        $barcodeSvg = (! ($tenant?->isRestaurant() ?? false) && filled($product->sku))
            ? $barcodeGenerator->generateSvg((string) $product->sku)
            : null;

        return view('products.show', [
            'product' => $product,
            'barcodeSvg' => $barcodeSvg,
        ]);
    }

    /**
     * Show the form for editing the specified product.
     */
    public function edit(Product $product): View
    {
        Gate::authorize('update', $product);

        $product->load(['variants', 'recipeItems.ingredient']);
        $categories = Category::where('is_active', true)->orderBy('name')->get();
        $tenant = app(\App\Services\Tenant\TenantManager::class)->get();
        $isRestaurant = $tenant?->isRestaurant() ?? false;

        $availableIngredients = $isRestaurant
            ? Product::where('business_id', $tenant->id)
                ->whereIn('product_type', ['standard', 'raw_material'])
                ->where('id', '!=', $product->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
            : collect();

        return view('products.edit', [
            'product' => $product,
            'categories' => $categories,
            'availableIngredients' => $availableIngredients,
        ]);
    }

    /**
     * Update the specified product in storage.
     */
    public function update(UpdateProductRequest $request, Product $product): RedirectResponse
    {
        $data = $request->validated();
        $variantsPayload = $data['variants'] ?? [];
        unset($data['variants']);
        $recipeItems = $request->input('recipe_items', []);

        DB::transaction(function () use ($product, $data, $variantsPayload, $recipeItems, $request) {
            $lockedProduct = Product::withoutGlobalScopes()
                ->where('business_id', $product->business_id)
                ->lockForUpdate()
                ->findOrFail($product->id);

            $hasVariants = ! empty($data['has_variants']);

            if ($hasVariants) {
                unset($data['stock'], $data['min_stock'], $data['initial_stock']);
                $previousParentSku = trim((string) $lockedProduct->sku);
                $lockedProduct->update($data);
                $newParentSku = trim((string) $lockedProduct->sku);
                $parentSkuChanged = $previousParentSku !== ''
                    && mb_strtoupper($previousParentSku) !== mb_strtoupper($newParentSku);

                $existingVariants = ProductVariant::withoutGlobalScopes()
                    ->where('business_id', $lockedProduct->business_id)
                    ->where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->get();

                $byId = $existingVariants->keyBy('id');
                $bySize = $existingVariants->keyBy(fn ($v) => mb_strtolower(trim($v->size_label)));

                $keptIds = [];
                foreach ($variantsPayload as $index => $variantData) {
                    $sizeLabel = trim((string) ($variantData['size_label'] ?? ''));
                    $variantId = ! empty($variantData['id']) ? (int) $variantData['id'] : null;

                    $existing = $variantId && $byId->has($variantId)
                        ? $byId->get($variantId)
                        : $bySize->get(mb_strtolower($sizeLabel));

                    $submittedSku = isset($variantData['sku']) ? trim((string) $variantData['sku']) : '';
                    $existingSku = $existing ? trim((string) $existing->sku) : '';

                    if ($submittedSku === '') {
                        $resolvedSku = $newParentSku;
                    } elseif (
                        $parentSkuChanged
                        && ($existingSku === '' || mb_strtoupper($existingSku) === mb_strtoupper($previousParentSku))
                        && mb_strtoupper($submittedSku) === mb_strtoupper($previousParentSku)
                    ) {
                        $resolvedSku = $newParentSku;
                    } else {
                        $resolvedSku = $submittedSku;
                    }

                    $attrs = [
                        'size_label' => $sizeLabel,
                        'sku' => $resolvedSku,
                        'stock' => round((float) ($variantData['stock'] ?? 0), 3),
                        'min_stock' => round((float) ($variantData['min_stock'] ?? 0), 3),
                        'sort_order' => $index,
                        'is_active' => (bool) ($variantData['is_active'] ?? true),
                    ];

                    if ($existing) {
                        $existing->update($attrs);
                        $keptIds[] = $existing->id;
                    } else {
                        $createdVariant = ProductVariant::create(array_merge($attrs, [
                            'business_id' => $lockedProduct->business_id,
                            'product_id' => $lockedProduct->id,
                        ]));
                        $keptIds[] = $createdVariant->id;
                    }
                }

                foreach ($existingVariants as $existingVariant) {
                    if (in_array($existingVariant->id, $keptIds, true)) {
                        continue;
                    }

                    if ($existingVariant->hasTransactionalHistory()) {
                        $existingVariant->update(['is_active' => false]);
                    } else {
                        $existingVariant->delete();
                    }
                }

                $lockedProduct->syncStockFromVariants();
            } else {
                if ($lockedProduct->has_variants) {
                    $lockedProduct->variants()->delete();
                }
                $lockedProduct->update($data);
            }

            if ($request->has('recipe_items')) {
                $lockedProduct->syncRecipeItems($recipeItems);
            }
        });

        return redirect()->route('products.index')
            ->with('status', "Producto '{$product->name}' actualizado correctamente.");
    }

    /**
     * Remove the specified product from storage.
     */
    public function destroy(Product $product): RedirectResponse
    {
        Gate::authorize('delete', $product);

        $hasHistory = $product->saleDetails()->exists()
            || $product->inventoryMovements()->exists()
            || $product->quotationItems()->exists()
            || $product->saleReturnItems()->exists()
            || $product->saleReturnExchangeItems()->exists()
            || $product->purchaseItems()->exists()
            || \App\Models\RestaurantOrderItem::withoutGlobalScopes()->where('product_id', $product->id)->exists()
            || $product->hasVariantHistory();

        if ($hasHistory) {
            DB::transaction(function () use ($product) {
                $product->update(['is_active' => false]);
                if ($product->has_variants) {
                    $product->variants()->update(['is_active' => false]);
                }
            });

            return redirect()->route('products.index')
                ->with('info', "El producto '{$product->name}' no se puede eliminar porque tiene historial de ventas, cotizaciones, compras, comandas o movimientos de inventario registrados. Ha sido desactivado para conservar la trazabilidad.");
        }

        $name = $product->name;
        $product->delete();

        return redirect()->route('products.index')
            ->with('status', "Producto '{$name}' eliminado correctamente.");
    }

    /**
     * Download the official Excel template according to the authenticated business type.
     */
    public function downloadTemplate(Request $request, ProductImportService $importService): BinaryFileResponse
    {
        Gate::authorize('viewAny', Product::class);

        $business = auth()->user()?->business
            ?? app(\App\Services\Tenant\TenantManager::class)->get()
            ?? auth()->user()?->businesses()->first();

        // Determinar vertical: default es retail a menos que sea explícitamente restaurante
        $type = 'retail';

        // Asegurar que solo si el negocio tiene como categoría, tipo o nombre restaurant se le envíe la de restaurante
        $businessType = strtolower($business->business_type ?? $business->category ?? '');

        if (str_contains($businessType, 'restaurant') || str_contains($businessType, 'gastronomic') || $request->query('type') === 'restaurant') {
            $type = 'restaurant';
        }

        if ($request->query('type') === 'retail' || $request->query('type') === 'commerce') {
            $type = 'retail';
        }

        $fileName = $type === 'restaurant'
            ? 'Plantilla_Restaurante_PuntoStock.xlsx'
            : 'Plantilla_Comercio_Retail_PuntoStock.xlsx';

        $filePath = $importService->ensureTemplateExists($type);

        $response = response()->download($filePath, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }

    /**
     * Process bulk import of products and inventory from Excel (.xlsx) or CSV (.csv).
     */
    public function import(Request $request, ProductImportService $importService): RedirectResponse
    {
        Gate::authorize('create', Product::class);

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240'],
            'update_existing' => ['nullable', 'boolean'],
        ], [
            'file.required' => 'Debe seleccionar un archivo Excel o CSV para importar.',
            'file.mimes' => 'El archivo debe estar en formato Excel (.xlsx, .xls) o CSV (.csv).',
            'file.max' => 'El archivo no puede superar los 10MB.',
        ]);

        $tenant = app(\App\Services\Tenant\TenantManager::class)->get()
            ?? auth()->user()?->business
            ?? auth()->user()?->businesses()->first();
        $userId = (int) auth()->id();
        $updateExisting = $request->boolean('update_existing', true);

        $result = $importService->import(
            $request->file('file'),
            $tenant,
            $userId,
            $updateExisting
        );

        return redirect()->route('products.index')
            ->with('import_result', $result);
    }
}

<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductRecipe;
use App\Models\ProductVariant;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

class ProductImportService
{
    /**
     * Asegura la existencia física de la plantilla oficial según el tipo de negocio.
     * Si no existe en public/templates/, la genera al vuelo.
     */
    public function ensureTemplateExists(string $type = 'retail'): string
    {
        $templatesDir = public_path('templates');
        if (! is_dir($templatesDir)) {
            mkdir($templatesDir, 0755, true);
        }

        $filename = $type === 'restaurant'
            ? 'Plantilla_Restaurante_PuntoStock.xlsx'
            : 'Plantilla_Comercio_Retail_PuntoStock.xlsx';

        $fullPath = $templatesDir . DIRECTORY_SEPARATOR . $filename;
        $serviceMtime = @filemtime(__FILE__) ?: 0;
        $templateMtime = @filemtime($fullPath) ?: 0;

        if (file_exists($fullPath) && filesize($fullPath) > 0 && $templateMtime >= $serviceMtime) {
            return $fullPath;
        }

        $this->generateTemplate($type, $fullPath);

        return $fullPath;
    }

    /**
     * Resuelve la ruta y nombre de la plantilla según el negocio o tipo especificado.
     *
     * @return array{path: string, filename: string}
     */
    public function getTemplateForBusiness(?Business $business, ?string $requestedType = null): array
    {
        $type = 'retail';
        $businessType = strtolower($business->business_type ?? $business->category ?? '');

        if (str_contains($businessType, 'restaurant') || str_contains($businessType, 'gastronomic') || $requestedType === 'restaurant') {
            $type = 'restaurant';
        }

        if ($requestedType === 'retail' || $requestedType === 'commerce') {
            $type = 'retail';
        }

        $path = $this->ensureTemplateExists($type);
        $filename = basename($path);

        return [
            'path' => $path,
            'filename' => $filename,
        ];
    }

    /**
     * Procesa la importación masiva de productos, inventario y recetas en dos pases dentro de una transacción atómica.
     *
     * @return array{
     *     created_count: int,
     *     updated_count: int,
     *     variants_created_count: int,
     *     variants_updated_count: int,
     *     skipped_count: int,
     *     errors: array<int, string>,
     *     total_rows_processed: int,
     *     dishes_count: int,
     *     merchandise_count: int,
     *     raw_materials_count: int,
     *     recipes_count: int,
     *     message: string
     * }
     */
    public function import(UploadedFile|string $file, Business $business, int $userId, bool $updateExisting = true): array
    {
        $realPath = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        $originalName = $file instanceof UploadedFile ? $file->getClientOriginalName() : basename($realPath);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        $sheetData = $this->readSpreadsheetRows($realPath, $extension);
        $rows = $sheetData['sheet1'];
        $recipeRows = $sheetData['sheet2'];
        /** @var ?Worksheet $sheet1Worksheet */
        $sheet1Worksheet = $sheetData['sheet1_worksheet'] ?? null;

        if (empty($rows)) {
            return [
                'created_count' => 0,
                'updated_count' => 0,
                'variants_created_count' => 0,
                'variants_updated_count' => 0,
                'skipped_count' => 0,
                'errors' => ['El archivo cargado está vacío o no contiene filas procesables.'],
                'total_rows_processed' => 0,
                'dishes_count' => 0,
                'merchandise_count' => 0,
                'raw_materials_count' => 0,
                'recipes_count' => 0,
                'message' => 'El archivo cargado está vacío.',
            ];
        }

        // 1. Detectar fila de encabezados en el catálogo (primeras 10 filas)
        $headerInfo = $this->detectHeaderRow($rows);
        if (! $headerInfo) {
            return [
                'created_count' => 0,
                'updated_count' => 0,
                'variants_created_count' => 0,
                'variants_updated_count' => 0,
                'skipped_count' => 0,
                'errors' => ['No se encontraron los encabezados requeridos. Verifique que el archivo contenga la columna "Nombre del Producto" o "Nombre del Plato".'],
                'total_rows_processed' => 0,
                'dishes_count' => 0,
                'merchandise_count' => 0,
                'raw_materials_count' => 0,
                'recipes_count' => 0,
                'message' => 'No se encontraron los encabezados requeridos.',
            ];
        }

        $headerRowIndex = $headerInfo['row_index'];
        $columnMap = $headerInfo['column_map'];

        $isRestaurant = $business->isRestaurant();

        return DB::transaction(function () use (
            $rows,
            $recipeRows,
            $sheet1Worksheet,
            $headerRowIndex,
            $columnMap,
            $business,
            $userId,
            $updateExisting,
            $isRestaurant
        ) {
            // Caché en memoria para optimizar rendimiento y mantener aislamiento multi-tenant
            $categoriesCache = Category::where('business_id', $business->id)
                ->get()
                ->keyBy(fn ($c) => mb_strtolower(trim($c->name)));

            $existingProductsBySku = Product::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->whereNotNull('sku')
                ->get()
                ->keyBy(fn ($p) => mb_strtoupper(trim($p->sku)));

            $existingProductsByName = Product::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->get()
                ->keyBy(fn ($p) => mb_strtolower($this->normalizeString($p->name)));

            $existingVariantsBySku = ProductVariant::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->with('product')
                ->get()
                ->keyBy(fn ($v) => mb_strtoupper(trim($v->sku)));

            $existingVariantOwnersBySku = [];
            foreach ($existingVariantsBySku as $variantSkuKey => $variantRow) {
                $existingVariantOwnersBySku[$variantSkuKey] = [
                    'product_id' => (int) $variantRow->product_id,
                    'product_name' => $variantRow->product ? $this->normalizeString($variantRow->product->name) : '',
                ];
            }

            $createdProductIds = [];
            $updatedProductIds = [];
            $parentSkuLockedInImport = [];

            $variantsCreatedCount = 0;
            $variantsUpdatedCount = 0;
            $processedRowsCount = 0;
            $skipped = 0;
            $dishesCount = 0;
            $merchandiseCount = 0;
            $rawMaterialsCount = 0;
            $recipesCount = 0;
            $errors = [];

            // ==========================================
            // PASO 1: Procesar Catálogo de Productos (Hoja 1)
            // ==========================================
            $totalRows = count($rows);
            for ($i = $headerRowIndex + 1; $i < $totalRows; $i++) {
                $row = $rows[$i];
                $visualRowNumber = $i + 1;

                // Ignorar fila si está completamente vacía
                if ($this->isRowEmpty($row)) {
                    continue;
                }

                $rawName = isset($columnMap['name']) ? ($row[$columnMap['name']] ?? null) : null;
                $normName = $this->normalizeString($rawName);

                if ($normName === '') {
                    $errors[] = "Fila {$visualRowNumber}: El nombre del producto es obligatorio.";
                    $skipped++;
                    continue;
                }

                // Resolver modalidad y tipo de producto
                $rawModality = isset($columnMap['modality']) ? ($row[$columnMap['modality']] ?? null) : null;
                $productType = $this->resolveProductType($isRestaurant, $rawModality, $row, $columnMap);

                // Parsear especificación de Talla / Variante (solo Retail estándar) antes de validar Stock Inicial
                $variantSpec = [
                    'valid' => true,
                    'mode' => 'simple',
                    'uses_inline_stock' => false,
                    'variants' => [],
                    'error' => null,
                ];
                if (! $isRestaurant && $productType === 'standard' && isset($columnMap['variant_size']) && $sheet1Worksheet) {
                    $variantCell = $sheet1Worksheet->getCell([$columnMap['variant_size'] + 1, $visualRowNumber]);
                    $variantSpec = $this->parseVariantCellSpec($variantCell);
                    if (! $variantSpec['valid']) {
                        $errors[] = "Fila {$visualRowNumber} ({$normName}): " . $variantSpec['error'];
                        $skipped++;
                        continue;
                    }
                }

                // Validar Precio de Compra / Costo
                $rawPurchasePrice = isset($columnMap['purchase_price']) ? ($row[$columnMap['purchase_price']] ?? null) : null;
                $parsedPurchasePrice = $this->parseCopCurrency($rawPurchasePrice) ?? 0.00;

                if ($parsedPurchasePrice < 0) {
                    $errors[] = "Fila {$visualRowNumber}: El Precio de Compra / Costo no puede ser negativo.";
                    $skipped++;
                    continue;
                }

                // Validar Precio de Venta
                $rawSalePrice = isset($columnMap['sale_price']) ? ($row[$columnMap['sale_price']] ?? null) : null;
                $parsedSalePrice = $this->parseCopCurrency($rawSalePrice);

                if ($productType === 'raw_material') {
                    $parsedSalePrice = $parsedSalePrice ?? 0.00;
                } else {
                    if ($parsedSalePrice === null || $parsedSalePrice < 0) {
                        $errors[] = "Fila {$visualRowNumber}: El Precio de Venta es obligatorio y debe ser mayor o igual a cero.";
                        $skipped++;
                        continue;
                    }
                }

                // Stock y Stock Mínimo (Stock Inicial * se ignora cuando el stock viene inline en Talla:Cantidad)
                if ($productType === 'dish') {
                    $stock = 0.0;
                    $minStock = 0.0;
                } else {
                    $rawMinStock = isset($columnMap['min_stock']) ? ($row[$columnMap['min_stock']] ?? null) : null;
                    $minStock = $this->parseStock($rawMinStock) ?? 0.0;
                    if ($minStock < 0) {
                        $minStock = 0.0;
                    }

                    if ($variantSpec['uses_inline_stock']) {
                        $stock = 0.0;
                    } else {
                        $rawStock = isset($columnMap['stock']) ? ($row[$columnMap['stock']] ?? null) : null;
                        $stock = $this->parseStock($rawStock) ?? 0.0;
                        if ($stock < 0) {
                            $stock = 0.0;
                        }
                    }
                }

                // Unidades y Presentación de Costo de Insumos
                if ($productType === 'raw_material') {
                    $rawBaseUnit = isset($columnMap['base_unit']) ? ($row[$columnMap['base_unit']] ?? null) : null;
                    $baseUnit = $this->resolveBaseUnit($rawBaseUnit);

                    $rawPreset = isset($columnMap['cost_reference_preset']) ? ($row[$columnMap['cost_reference_preset']] ?? null) : null;
                    [$costReferenceQty, $costReferenceLabel] = $this->resolveCostReference($rawPreset, $baseUnit, $stock);
                    $costPerUnit = round($parsedPurchasePrice / ($costReferenceQty > 0 ? $costReferenceQty : 1.0), 6);
                } else {
                    $baseUnit = 'unit';
                    $costReferenceQty = 1.0;
                    $costReferenceLabel = 'Unidad (1 und)';
                    $costPerUnit = $productType === 'standard' ? $parsedPurchasePrice : 0.00;
                }

                // Categoría
                $rawCategory = isset($columnMap['category']) ? ($row[$columnMap['category']] ?? null) : null;
                $categoryName = trim((string) $rawCategory);
                $categoryId = null;

                if ($categoryName !== '') {
                    $catKey = mb_strtolower($categoryName);
                    if (isset($categoriesCache[$catKey])) {
                        $categoryId = $categoriesCache[$catKey]->id;
                    } else {
                        $newCategory = Category::create([
                            'business_id' => $business->id,
                            'name' => $categoryName,
                            'is_active' => true,
                        ]);
                        $categoriesCache[$catKey] = $newCategory;
                        $categoryId = $newCategory->id;
                    }
                } else {
                    $fallbackName = ($productType === 'raw_material') ? 'Insumos' : 'General';
                    $catKey = mb_strtolower($fallbackName);
                    if (isset($categoriesCache[$catKey])) {
                        $categoryId = $categoriesCache[$catKey]->id;
                    } else {
                        $genCat = Category::firstOrCreate(
                            ['business_id' => $business->id, 'name' => $fallbackName],
                            ['is_active' => true]
                        );
                        $categoriesCache[$catKey] = $genCat;
                        $categoryId = $genCat->id;
                    }
                }

                // SKU y Descripción
                $rawSku = isset($columnMap['sku']) ? ($row[$columnMap['sku']] ?? null) : null;
                $sku = trim((string) $rawSku);
                $sku = $sku !== '' ? $sku : null;

                $rawDesc = isset($columnMap['description']) ? ($row[$columnMap['description']] ?? null) : null;
                $description = trim((string) $rawDesc);
                $description = $description !== '' ? $description : null;

                // Tarifa de IVA (opcional en Retail)
                $hasTaxRateColumn = isset($columnMap['tax_rate']);
                $parsedTaxRate = null;
                if ($hasTaxRateColumn) {
                    $rawTaxRate = $row[$columnMap['tax_rate']] ?? null;
                    [$taxValid, $parsedTaxRate] = $this->parseTaxRate($rawTaxRate);
                    if (! $taxValid) {
                        $errors[] = "Fila {$visualRowNumber}: La tarifa IVA '{$rawTaxRate}' no es válida. Valores permitidos: 19%, 5%, 0% o Heredar del negocio.";
                        $skipped++;
                        continue;
                    }
                }

                // Precio al por Mayor y Cant. Mínima Mayorista (opcionales en Retail estándar)
                $hasWholesalePriceCol = isset($columnMap['wholesale_price']);
                $parsedWholesalePrice = null;
                if ($hasWholesalePriceCol && ! $isRestaurant && $productType === 'standard') {
                    $rawWholesale = $row[$columnMap['wholesale_price']] ?? null;
                    if ($rawWholesale !== null && trim((string) $rawWholesale) !== '') {
                        $parsedWholesalePrice = $this->parseCopCurrency($rawWholesale);
                        if ($parsedWholesalePrice === null || $parsedWholesalePrice <= 0) {
                            $errors[] = "Fila {$visualRowNumber}: El Precio al por Mayor '{$rawWholesale}' debe ser un número mayor a cero.";
                            $skipped++;
                            continue;
                        }
                        if ($parsedWholesalePrice > $parsedSalePrice) {
                            $errors[] = "Fila {$visualRowNumber}: El Precio al por Mayor ($" . number_format($parsedWholesalePrice, 0, ',', '.') . ") no puede ser superior al Precio de Venta Al Detal ($" . number_format($parsedSalePrice, 0, ',', '.') . ").";
                            $skipped++;
                            continue;
                        }
                    }
                }

                $hasWholesaleMinQtyCol = isset($columnMap['wholesale_min_qty']);
                $parsedWholesaleMinQty = null;
                if ($hasWholesaleMinQtyCol && ! $isRestaurant && $productType === 'standard') {
                    $rawWholesaleMinQty = $row[$columnMap['wholesale_min_qty']] ?? null;
                    if ($rawWholesaleMinQty !== null && trim((string) $rawWholesaleMinQty) !== '') {
                        $parsedWholesaleMinQty = $this->parseStock($rawWholesaleMinQty);
                        if ($parsedWholesaleMinQty === null || $parsedWholesaleMinQty < 2) {
                            $errors[] = "Fila {$visualRowNumber}: La Cant. Mínima Mayorista '{$rawWholesaleMinQty}' debe ser mayor o igual a 2.";
                            $skipped++;
                            continue;
                        }
                    }
                }

                // Flujo específico para productos Retail con Talla / Variante (modo clásico 1 fila por talla o compacto Talla:Stock)
                if (! empty($variantSpec['variants'])) {
                    if (mb_strlen($normName) > 255) {
                        $errors[] = "Fila {$visualRowNumber}: El nombre del producto no puede superar los 255 caracteres.";
                        $skipped++;
                        continue;
                    }

                    if ($sku !== null && mb_strlen($sku) > 60) {
                        $errors[] = "Fila {$visualRowNumber}: El código SKU '{$sku}' no puede superar los 60 caracteres.";
                        $skipped++;
                        continue;
                    }

                    $skuKey = $sku !== null ? mb_strtoupper($sku) : null;
                    $nameKey = mb_strtolower($normName);
                    $parentProduct = $existingProductsByName[$nameKey] ?? null;

                    if (! $parentProduct && $skuKey !== null && isset($existingProductsBySku[$skuKey])) {
                        $candidateBySku = $existingProductsBySku[$skuKey];
                        $candidateName = $this->normalizeString($candidateBySku->name);
                        if (mb_strtolower($candidateName) === $nameKey) {
                            $parentProduct = $candidateBySku;
                        }
                    }

                    // Validar que el SKU no pertenezca a OTRO producto diferente (ni padre ni variante de otro producto)
                    if ($skuKey !== null && isset($existingProductsBySku[$skuKey])) {
                        $ownerProd = $existingProductsBySku[$skuKey];
                        if (! $parentProduct || (int) $ownerProd->id !== (int) $parentProduct->id) {
                            $errors[] = "Fila {$visualRowNumber}: El SKU '{$sku}' ya pertenece a otro producto ('{$ownerProd->name}').";
                            $skipped++;
                            continue;
                        }
                    }

                    if ($skuKey !== null && isset($existingVariantOwnersBySku[$skuKey])) {
                        $ownerInfo = $existingVariantOwnersBySku[$skuKey];
                        if (! $parentProduct || (int) $ownerInfo['product_id'] !== (int) $parentProduct->id) {
                            $ownerName = $ownerInfo['product_name'] !== '' ? $ownerInfo['product_name'] : 'otro artículo';
                            $errors[] = "Fila {$visualRowNumber}: El SKU '{$sku}' ya pertenece a otro producto ('{$ownerName}').";
                            $skipped++;
                            continue;
                        }
                    }

                    if ($hasWholesaleMinQtyCol && $parsedWholesaleMinQty !== null && ($parsedWholesalePrice === null || $parsedWholesalePrice <= 0)) {
                        $effectiveW = $hasWholesalePriceCol ? $parsedWholesalePrice : $parentProduct?->wholesale_price;
                        if ($effectiveW === null || (float) $effectiveW <= 0) {
                            $errors[] = "Fila {$visualRowNumber}: Para asignar Cant. Mínima Mayorista debe especificar también un Precio al por Mayor válido.";
                            $skipped++;
                            continue;
                        }
                    }

                    if (! $parentProduct && $sku !== null && mb_strlen($sku) > 50) {
                        $errors[] = "Fila {$visualRowNumber}: El SKU del producto '{$sku}' no puede superar los 50 caracteres.";
                        $skipped++;
                        continue;
                    }

                    if ($parentProduct && ! $parentProduct->isStandard()) {
                        $errors[] = "Fila {$visualRowNumber}: El producto '{$normName}' no es estándar y no admite variantes.";
                        $skipped++;
                        continue;
                    }

                    $resolvedVariantItems = array_map(
                        fn (array $item): array => [
                            'size' => $item['size'],
                            'stock' => $variantSpec['uses_inline_stock'] ? (float) $item['stock'] : (float) $stock,
                        ],
                        $variantSpec['variants']
                    );

                    if ($parentProduct) {
                        $isNewParentInRun = isset($createdProductIds[$parentProduct->id]);
                        $oldParentSku = trim((string) $parentProduct->sku);
                        $oldParentSkuKey = mb_strtoupper($oldParentSku);
                        $shouldSyncParentSku = $sku !== null
                            && ! isset($parentSkuLockedInImport[$parentProduct->id])
                            && ($updateExisting || $isNewParentInRun || $this->isAutogeneratedSku($oldParentSku));
                        $willChangeParentSku = $shouldSyncParentSku && ($oldParentSku !== $sku);

                        $existingVariantsByLower = $parentProduct->variants()
                            ->get()
                            ->keyBy(fn (ProductVariant $v): string => mb_strtolower(trim((string) $v->size_label)));

                        if (count($resolvedVariantItems) === 1 && ! $updateExisting && ! $willChangeParentSku) {
                            $singleKey = mb_strtolower($resolvedVariantItems[0]['size']);
                            if ($existingVariantsByLower->has($singleKey)) {
                                if ($sku !== null && ! isset($parentSkuLockedInImport[$parentProduct->id]) && $oldParentSku === $sku) {
                                    $parentSkuLockedInImport[$parentProduct->id] = true;
                                }
                                $skipped++;
                                continue;
                            }
                        }

                        if (! $updateExisting && ! $willChangeParentSku) {
                            $hasAnyNewVariant = false;
                            foreach ($resolvedVariantItems as $vItem) {
                                if (! $existingVariantsByLower->has(mb_strtolower($vItem['size']))) {
                                    $hasAnyNewVariant = true;
                                    break;
                                }
                            }
                            if (! $hasAnyNewVariant) {
                                if ($sku !== null && ! isset($parentSkuLockedInImport[$parentProduct->id]) && $oldParentSku === $sku) {
                                    $parentSkuLockedInImport[$parentProduct->id] = true;
                                }
                                $skipped++;
                                continue;
                            }
                        }

                        try {
                            $txResult = DB::transaction(function () use (
                                $parentProduct,
                                $isNewParentInRun,
                                $updateExisting,
                                $shouldSyncParentSku,
                                $willChangeParentSku,
                                $oldParentSkuKey,
                                $existingVariantsByLower,
                                $resolvedVariantItems,
                                $parsedSalePrice,
                                $hasWholesalePriceCol,
                                $parsedWholesalePrice,
                                $hasWholesaleMinQtyCol,
                                $parsedWholesaleMinQty,
                                $parsedPurchasePrice,
                                $costPerUnit,
                                $categoryId,
                                $description,
                                $hasTaxRateColumn,
                                $parsedTaxRate,
                                $business,
                                $sku,
                                $minStock,
                                $userId
                            ) {
                                if (! $parentProduct->has_variants) {
                                    $parentProduct->has_variants = true;
                                }

                                if ($willChangeParentSku) {
                                    $parentProduct->sku = $sku;
                                }

                                if ($updateExisting || $isNewParentInRun) {
                                    $parentProduct->sale_price = $parsedSalePrice;
                                    if ($hasWholesalePriceCol) {
                                        $parentProduct->wholesale_price = $parsedWholesalePrice;
                                        if ($parsedWholesalePrice === null) {
                                            $parentProduct->wholesale_min_qty = null;
                                        }
                                    }
                                    if ($hasWholesaleMinQtyCol && $parentProduct->wholesale_price !== null && (float) $parentProduct->wholesale_price > 0) {
                                        $parentProduct->wholesale_min_qty = $parsedWholesaleMinQty;
                                    }
                                    $parentProduct->cost_price = $parsedPurchasePrice;
                                    $parentProduct->cost_per_unit = $costPerUnit;
                                    if ($categoryId) {
                                        $parentProduct->category_id = $categoryId;
                                    }
                                    if ($description !== null) {
                                        $parentProduct->description = $description;
                                    }
                                    if ($hasTaxRateColumn) {
                                        $parentProduct->tax_rate = $parsedTaxRate;
                                    }
                                }
                                $parentProduct->save();

                                $touchedVariantSkus = [];

                                // Si el SKU del producto padre cambió en la primera fila de esta corrida, sincronizar
                                // las variantes existentes que aún conservaban el SKU padre anterior (ej. ART-XXX autogenerado),
                                // dejando intactas las variantes con SKUs personalizados distintos.
                                if ($willChangeParentSku) {
                                    foreach ($existingVariantsByLower as $existingVar) {
                                        $existingVarSku = trim((string) $existingVar->sku);
                                        $existingVarSkuKey = mb_strtoupper($existingVarSku);
                                        if ($existingVarSku === '' || ($oldParentSkuKey !== '' && $existingVarSkuKey === $oldParentSkuKey)) {
                                            $existingVar->sku = $sku;
                                            $existingVar->save();
                                            $touchedVariantSkus[] = $sku;
                                        }
                                    }
                                }

                                $nextSortOrder = (int) ($parentProduct->variants()->max('sort_order') ?? -1) + 1;
                                $createdCount = 0;
                                $updatedCount = 0;

                                foreach ($resolvedVariantItems as $vItem) {
                                    $vSize = $vItem['size'];
                                    $vStock = $vItem['stock'];
                                    $vKey = mb_strtolower($vSize);
                                    $existingVariant = $existingVariantsByLower->get($vKey);

                                    if ($existingVariant) {
                                        if (! $updateExisting) {
                                            continue;
                                        }

                                        $existingVariant->size_label = $vSize;
                                        $currentVarSku = trim((string) $existingVariant->sku);
                                        $isAutogenVarSku = $this->isAutogeneratedSku($currentVarSku);

                                        if ($sku !== null) {
                                            $existingVariant->sku = $sku;
                                        } elseif ($currentVarSku === '' || $isAutogenVarSku) {
                                            $existingVariant->sku = (string) $parentProduct->sku;
                                        }
                                        $existingVariant->stock = $vStock;
                                        $existingVariant->min_stock = $minStock;
                                        $existingVariant->is_active = true;
                                        $existingVariant->save();

                                        $touchedVariantSkus[] = trim((string) $existingVariant->sku);
                                        $updatedCount++;
                                    } else {
                                        $variantSku = $sku !== null ? $sku : (string) $parentProduct->sku;

                                        $createdVariant = ProductVariant::create([
                                            'business_id' => $business->id,
                                            'product_id' => $parentProduct->id,
                                            'size_label' => $vSize,
                                            'sku' => $variantSku,
                                            'stock' => $vStock,
                                            'min_stock' => $minStock,
                                            'sort_order' => $nextSortOrder++,
                                            'is_active' => true,
                                        ]);

                                        if ($vStock > 0) {
                                            InventoryMovement::create([
                                                'business_id' => $business->id,
                                                'product_id' => $parentProduct->id,
                                                'product_variant_id' => $createdVariant->id,
                                                'user_id' => $userId,
                                                'type' => InventoryMovement::TYPE_ENTRY,
                                                'quantity' => $vStock,
                                                'previous_stock' => 0,
                                                'new_stock' => $vStock,
                                                'reason' => "Carga inicial masiva de inventario (Talla {$vSize})",
                                                'movement_date' => now(),
                                            ]);
                                        }

                                        $existingVariantsByLower->put($vKey, $createdVariant);
                                        $touchedVariantSkus[] = trim((string) $createdVariant->sku);
                                        $createdCount++;
                                    }
                                }

                                $parentProduct->syncStockFromVariants();

                                $stillHasOldSku = $oldParentSkuKey !== ''
                                    && $existingVariantsByLower->contains(
                                        fn (ProductVariant $v): bool => mb_strtoupper(trim((string) $v->sku)) === $oldParentSkuKey
                                    );

                                return [
                                    'created' => $createdCount,
                                    'updated' => $updatedCount,
                                    'skus' => $touchedVariantSkus,
                                    'parent_sku_changed' => $willChangeParentSku,
                                    'still_has_old_sku' => $stillHasOldSku,
                                ];
                            });
                        } catch (QueryException|\Throwable $e) {
                            $errors[] = $this->formatImportRowExceptionMessage($visualRowNumber, $normName, $e);
                            $skipped++;
                            continue;
                        }

                        if ($txResult['created'] === 0 && $txResult['updated'] === 0 && ! $txResult['parent_sku_changed']) {
                            if ($sku !== null && ! isset($parentSkuLockedInImport[$parentProduct->id])) {
                                $parentSkuLockedInImport[$parentProduct->id] = true;
                            }
                            $skipped++;
                            continue;
                        }

                        $newParentSkuKey = mb_strtoupper(trim((string) $parentProduct->sku));
                        if ($txResult['parent_sku_changed'] && $oldParentSkuKey !== '' && $oldParentSkuKey !== $newParentSkuKey) {
                            if (isset($existingProductsBySku[$oldParentSkuKey]) && (int) $existingProductsBySku[$oldParentSkuKey]->id === (int) $parentProduct->id) {
                                unset($existingProductsBySku[$oldParentSkuKey]);
                            }
                            if (! $txResult['still_has_old_sku'] && isset($existingVariantOwnersBySku[$oldParentSkuKey]) && (int) $existingVariantOwnersBySku[$oldParentSkuKey]['product_id'] === (int) $parentProduct->id) {
                                unset($existingVariantOwnersBySku[$oldParentSkuKey]);
                            }
                        }
                        if ($newParentSkuKey !== '') {
                            $existingProductsBySku[$newParentSkuKey] = $parentProduct;
                        }
                        if ($shouldSyncParentSku) {
                            $parentSkuLockedInImport[$parentProduct->id] = true;
                        }

                        foreach ($txResult['skus'] as $touchedSku) {
                            if ($touchedSku !== '') {
                                $existingVariantOwnersBySku[mb_strtoupper($touchedSku)] = [
                                    'product_id' => (int) $parentProduct->id,
                                    'product_name' => $normName,
                                ];
                            }
                        }

                        if (! $isNewParentInRun) {
                            $updatedProductIds[$parentProduct->id] = true;
                        }
                        $variantsCreatedCount += $txResult['created'];
                        $variantsUpdatedCount += $txResult['updated'];
                        $processedRowsCount++;
                        $merchandiseCount++;
                    } else {
                        $parentSku = $sku !== null ? $sku : Product::generateUniqueSku($business->id, 'standard');

                        try {
                            [$newProduct, $createdVariants] = DB::transaction(function () use (
                                $business,
                                $categoryId,
                                $normName,
                                $parentSku,
                                $parsedSalePrice,
                                $hasWholesalePriceCol,
                                $parsedWholesalePrice,
                                $hasWholesaleMinQtyCol,
                                $parsedWholesaleMinQty,
                                $parsedPurchasePrice,
                                $costPerUnit,
                                $description,
                                $hasTaxRateColumn,
                                $parsedTaxRate,
                                $resolvedVariantItems,
                                $minStock,
                                $userId
                            ) {
                                $createdProduct = Product::create([
                                    'business_id' => $business->id,
                                    'category_id' => $categoryId,
                                    'name' => $normName,
                                    'product_type' => 'standard',
                                    'sku' => $parentSku,
                                    'sale_price' => $parsedSalePrice,
                                    'wholesale_price' => ($hasWholesalePriceCol) ? $parsedWholesalePrice : null,
                                    'wholesale_min_qty' => ($hasWholesaleMinQtyCol && $parsedWholesalePrice !== null && $parsedWholesalePrice > 0) ? $parsedWholesaleMinQty : null,
                                    'cost_price' => $parsedPurchasePrice,
                                    'cost_per_unit' => $costPerUnit,
                                    'cost_reference_qty' => 1.0,
                                    'cost_reference_label' => '1 und',
                                    'base_unit' => 'unit',
                                    'initial_stock' => 0,
                                    'stock' => 0,
                                    'min_stock' => 0,
                                    'description' => $description,
                                    'tax_rate' => $hasTaxRateColumn ? $parsedTaxRate : null,
                                    'is_active' => true,
                                    'has_variants' => true,
                                ]);

                                $variants = [];
                                foreach ($resolvedVariantItems as $sortIndex => $vItem) {
                                    $vSize = $vItem['size'];
                                    $vStock = $vItem['stock'];

                                    $createdVariant = ProductVariant::create([
                                        'business_id' => $business->id,
                                        'product_id' => $createdProduct->id,
                                        'size_label' => $vSize,
                                        'sku' => $parentSku,
                                        'stock' => $vStock,
                                        'min_stock' => $minStock,
                                        'sort_order' => $sortIndex,
                                        'is_active' => true,
                                    ]);

                                    if ($vStock > 0) {
                                        InventoryMovement::create([
                                            'business_id' => $business->id,
                                            'product_id' => $createdProduct->id,
                                            'product_variant_id' => $createdVariant->id,
                                            'user_id' => $userId,
                                            'type' => InventoryMovement::TYPE_ENTRY,
                                            'quantity' => $vStock,
                                            'previous_stock' => 0,
                                            'new_stock' => $vStock,
                                            'reason' => "Carga inicial masiva de inventario (Talla {$vSize})",
                                            'movement_date' => now(),
                                        ]);
                                    }

                                    $variants[] = $createdVariant;
                                }

                                $syncedTotal = $createdProduct->syncStockFromVariants();
                                $createdProduct->update(['initial_stock' => $syncedTotal]);

                                return [$createdProduct, $variants];
                            });
                        } catch (QueryException|\Throwable $e) {
                            $errors[] = $this->formatImportRowExceptionMessage($visualRowNumber, $normName, $e);
                            $skipped++;
                            continue;
                        }

                        $createdProductIds[$newProduct->id] = true;
                        if ($sku !== null) {
                            $parentSkuLockedInImport[$newProduct->id] = true;
                        }
                        $existingProductsBySku[mb_strtoupper(trim($newProduct->sku))] = $newProduct;
                        $existingProductsByName[$nameKey] = $newProduct;
                        foreach ($createdVariants as $cv) {
                            $cvSkuKey = mb_strtoupper(trim((string) $cv->sku));
                            if ($cvSkuKey !== '') {
                                $existingVariantOwnersBySku[$cvSkuKey] = [
                                    'product_id' => (int) $newProduct->id,
                                    'product_name' => $normName,
                                ];
                            }
                        }

                        $variantsCreatedCount += count($createdVariants);
                        $processedRowsCount++;
                        $merchandiseCount++;
                    }

                    continue;
                }

                // Producto simple (sin talla): validar longitud y bloquear colisión contra SKUs de variantes de otro producto
                if (mb_strlen($normName) > 255) {
                    $errors[] = "Fila {$visualRowNumber}: El nombre del producto no puede superar los 255 caracteres.";
                    $skipped++;
                    continue;
                }

                if ($sku !== null && mb_strlen($sku) > 50) {
                    $errors[] = "Fila {$visualRowNumber}: El código SKU '{$sku}' no puede superar los 50 caracteres.";
                    $skipped++;
                    continue;
                }

                if ($sku !== null && isset($existingVariantOwnersBySku[mb_strtoupper($sku)])) {
                    $ownerInfo = $existingVariantOwnersBySku[mb_strtoupper($sku)];
                    $ownerName = $ownerInfo['product_name'] !== '' ? $ownerInfo['product_name'] : 'otro producto';
                    $errors[] = "Fila {$visualRowNumber}: El código SKU '{$sku}' ya pertenece a una talla/variante del producto '{$ownerName}'.";
                    $skipped++;
                    continue;
                }

                // Blindaje Anti-Sobrescritura por SKU y Búsqueda de Coincidencia
                $existingProduct = null;
                $targetSimpleSku = null;

                if ($sku !== null) {
                    $skuKey = mb_strtoupper($sku);
                    if (isset($existingProductsBySku[$skuKey])) {
                        $productWithSku = $existingProductsBySku[$skuKey];
                        $normDbName = $this->normalizeString($productWithSku->name);

                        if (mb_strtolower($normName) !== mb_strtolower($normDbName)) {
                            // Colisión destructiva detectada: QUEDA ESTRICTAMENTE PROHIBIDO sobrescribir
                            $errors[] = "Fila {$visualRowNumber}: El código SKU '{$sku}' ya pertenece al producto existente '{$productWithSku->name}'. Deje la columna SKU vacía para registrar '{$normName}' como nuevo artículo, o conserve el nombre '{$productWithSku->name}' si desea actualizarlo.";
                            $skipped++;
                            continue;
                        }

                        // Mismo SKU y mismo nombre: se actualiza
                        $existingProduct = $productWithSku;
                    } else {
                        // SKU nuevo: verificar si coincide por nombre con un producto existente
                        $nameKey = mb_strtolower($normName);
                        if (isset($existingProductsByName[$nameKey])) {
                            $existingProduct = $existingProductsByName[$nameKey];
                            if ($updateExisting) {
                                $targetSimpleSku = $sku;
                            }
                        }
                    }
                } else {
                    // SKU no provisto en el Excel: buscar coincidencia por nombre
                    $nameKey = mb_strtolower($normName);
                    if (isset($existingProductsByName[$nameKey])) {
                        $existingProduct = $existingProductsByName[$nameKey];
                    }
                }

                if ($existingProduct) {
                    if ($updateExisting) {
                        if (! $isRestaurant && $productType === 'standard' && $hasWholesaleMinQtyCol && $parsedWholesaleMinQty !== null) {
                            $effectiveWholesale = $hasWholesalePriceCol ? $parsedWholesalePrice : $existingProduct->wholesale_price;
                            if ($effectiveWholesale === null || (float) $effectiveWholesale <= 0) {
                                $errors[] = "Fila {$visualRowNumber}: Para asignar Cant. Mínima Mayorista debe especificar también un Precio al por Mayor válido.";
                                $skipped++;
                                continue;
                            }
                        }

                        $previousSimpleSku = $existingProduct->sku ? mb_strtoupper(trim($existingProduct->sku)) : null;

                        try {
                            DB::transaction(function () use (
                                $existingProduct,
                                $targetSimpleSku,
                                $normName,
                                $parsedSalePrice,
                                $isRestaurant,
                                $productType,
                                $hasWholesalePriceCol,
                                $parsedWholesalePrice,
                                $hasWholesaleMinQtyCol,
                                $parsedWholesaleMinQty,
                                $parsedPurchasePrice,
                                $costPerUnit,
                                $costReferenceQty,
                                $costReferenceLabel,
                                $baseUnit,
                                $categoryId,
                                $description,
                                $hasTaxRateColumn,
                                $parsedTaxRate,
                                $stock,
                                $minStock
                            ) {
                                if ($targetSimpleSku !== null) {
                                    $existingProduct->sku = $targetSimpleSku;
                                }
                                $existingProduct->name = $normName;
                                $existingProduct->sale_price = $parsedSalePrice;
                                if (! $isRestaurant && $productType === 'standard') {
                                    if ($hasWholesalePriceCol) {
                                        $existingProduct->wholesale_price = $parsedWholesalePrice;
                                        if ($parsedWholesalePrice === null) {
                                            $existingProduct->wholesale_min_qty = null;
                                        }
                                    }
                                    if ($hasWholesaleMinQtyCol && $existingProduct->wholesale_price !== null && (float) $existingProduct->wholesale_price > 0) {
                                        $existingProduct->wholesale_min_qty = $parsedWholesaleMinQty;
                                    }
                                }
                                $existingProduct->cost_price = $parsedPurchasePrice;
                                $existingProduct->cost_per_unit = $costPerUnit;
                                $existingProduct->cost_reference_qty = $costReferenceQty;
                                $existingProduct->cost_reference_label = $costReferenceLabel;
                                $existingProduct->base_unit = $baseUnit;
                                if ($categoryId) {
                                    $existingProduct->category_id = $categoryId;
                                }
                                if ($description !== null) {
                                    $existingProduct->description = $description;
                                }
                                if ($hasTaxRateColumn) {
                                    $existingProduct->tax_rate = $parsedTaxRate;
                                }
                                if ($productType) {
                                    $existingProduct->product_type = $productType;
                                }
                                if ($existingProduct->isStandard() || $existingProduct->isRawMaterial()) {
                                    $existingProduct->stock = $stock;
                                    $existingProduct->min_stock = $minStock;
                                }
                                $existingProduct->save();
                            });
                        } catch (QueryException|\Throwable $e) {
                            $errors[] = $this->formatImportRowExceptionMessage($visualRowNumber, $normName, $e);
                            $skipped++;
                            continue;
                        }

                        if ($previousSimpleSku && isset($existingProductsBySku[$previousSimpleSku])) {
                            unset($existingProductsBySku[$previousSimpleSku]);
                        }
                        if ($existingProduct->sku) {
                            $existingProductsBySku[mb_strtoupper(trim($existingProduct->sku))] = $existingProduct;
                        }
                        $existingProductsByName[mb_strtolower($this->normalizeString($existingProduct->name))] = $existingProduct;

                        if (! isset($createdProductIds[$existingProduct->id])) {
                            $updatedProductIds[$existingProduct->id] = true;
                        }
                        if ($sku !== null) {
                            $parentSkuLockedInImport[$existingProduct->id] = true;
                        }
                        $processedRowsCount++;
                        if ($productType === 'dish') {
                            $dishesCount++;
                        } elseif ($productType === 'raw_material') {
                            $rawMaterialsCount++;
                        } else {
                            $merchandiseCount++;
                        }
                    } else {
                        $skipped++;
                    }
                } else {
                    // Producto nuevo
                    if (! $isRestaurant && $productType === 'standard' && $hasWholesaleMinQtyCol && $parsedWholesaleMinQty !== null && ($parsedWholesalePrice === null || $parsedWholesalePrice <= 0)) {
                        $errors[] = "Fila {$visualRowNumber}: Para asignar Cant. Mínima Mayorista debe especificar también un Precio al por Mayor válido.";
                        $skipped++;
                        continue;
                    }

                    $finalSku = $sku ?: Product::generateUniqueSku($business->id, $productType);

                    try {
                        $newProduct = DB::transaction(function () use (
                            $business,
                            $categoryId,
                            $normName,
                            $productType,
                            $finalSku,
                            $parsedSalePrice,
                            $isRestaurant,
                            $hasWholesalePriceCol,
                            $parsedWholesalePrice,
                            $hasWholesaleMinQtyCol,
                            $parsedWholesaleMinQty,
                            $parsedPurchasePrice,
                            $costPerUnit,
                            $costReferenceQty,
                            $costReferenceLabel,
                            $baseUnit,
                            $stock,
                            $minStock,
                            $description,
                            $hasTaxRateColumn,
                            $parsedTaxRate,
                            $userId
                        ) {
                            $createdProd = Product::create([
                                'business_id' => $business->id,
                                'category_id' => $categoryId,
                                'name' => $normName,
                                'product_type' => $productType,
                                'sku' => $finalSku,
                                'sale_price' => $parsedSalePrice,
                                'wholesale_price' => (! $isRestaurant && $productType === 'standard' && $hasWholesalePriceCol) ? $parsedWholesalePrice : null,
                                'wholesale_min_qty' => (! $isRestaurant && $productType === 'standard' && $hasWholesaleMinQtyCol && $parsedWholesalePrice !== null && $parsedWholesalePrice > 0) ? $parsedWholesaleMinQty : null,
                                'cost_price' => $parsedPurchasePrice,
                                'cost_per_unit' => $costPerUnit,
                                'cost_reference_qty' => $costReferenceQty,
                                'cost_reference_label' => $costReferenceLabel,
                                'base_unit' => $baseUnit,
                                'initial_stock' => $stock,
                                'stock' => $stock,
                                'min_stock' => $minStock,
                                'description' => $description,
                                'tax_rate' => $hasTaxRateColumn ? $parsedTaxRate : null,
                                'is_active' => true,
                            ]);

                            if (($createdProd->isStandard() || $createdProd->isRawMaterial()) && $stock > 0) {
                                $reason = $createdProd->isRawMaterial()
                                    ? 'Carga inicial masiva de inventario (Insumo)'
                                    : 'Carga inicial masiva de inventario';
                                InventoryMovement::create([
                                    'business_id' => $business->id,
                                    'product_id' => $createdProd->id,
                                    'user_id' => $userId,
                                    'type' => InventoryMovement::TYPE_ENTRY,
                                    'quantity' => $stock,
                                    'previous_stock' => 0,
                                    'new_stock' => $stock,
                                    'reason' => $reason,
                                    'movement_date' => now(),
                                ]);
                            }

                            return $createdProd;
                        });
                    } catch (QueryException|\Throwable $e) {
                        $errors[] = $this->formatImportRowExceptionMessage($visualRowNumber, $normName, $e);
                        $skipped++;
                        continue;
                    }

                    $existingProductsBySku[mb_strtoupper(trim($finalSku))] = $newProduct;
                    $existingProductsByName[mb_strtolower($this->normalizeString($normName))] = $newProduct;

                    $createdProductIds[$newProduct->id] = true;
                    if ($sku !== null) {
                        $parentSkuLockedInImport[$newProduct->id] = true;
                    }
                    $processedRowsCount++;
                    if ($productType === 'dish') {
                        $dishesCount++;
                    } elseif ($productType === 'raw_material') {
                        $rawMaterialsCount++;
                    } else {
                        $merchandiseCount++;
                    }
                }
            }

            // ==========================================
            // PASO 2: Procesar Hoja de Recetas y Escandallo
            // ==========================================
            if (! empty($recipeRows)) {
                $recipeHeaderInfo = $this->detectRecipeHeaderRow($recipeRows);
                $recipeHeaderRowIndex = $recipeHeaderInfo ? $recipeHeaderInfo['row_index'] : 3;
                $recipeColMap = $recipeHeaderInfo ? $recipeHeaderInfo['column_map'] : ['dish' => 0, 'ingredient' => 1, 'quantity' => 2];

                $recipesByDish = []; // [dish_id => ['dish' => Product, 'ingredients' => [ingredient_id => float]]]

                $totalRecipeRows = count($recipeRows);
                for ($j = $recipeHeaderRowIndex + 1; $j < $totalRecipeRows; $j++) {
                    $rRow = $recipeRows[$j];
                    $visualRow = $j + 1;

                    if ($this->isRowEmpty($rRow)) {
                        continue;
                    }

                    $dishRef = isset($recipeColMap['dish']) ? $this->normalizeString($rRow[$recipeColMap['dish']] ?? '') : '';
                    $ingredientRef = isset($recipeColMap['ingredient']) ? $this->normalizeString($rRow[$recipeColMap['ingredient']] ?? '') : '';

                    if ($dishRef === '' && $ingredientRef === '') {
                        continue;
                    }

                    if ($dishRef === '' || $ingredientRef === '') {
                        $errors[] = "Fila {$visualRow} (Recetas): Debe indicar tanto el plato como el insumo/ingrediente.";
                        continue;
                    }

                    $rawQty = isset($recipeColMap['quantity']) ? ($rRow[$recipeColMap['quantity']] ?? null) : null;
                    $quantity = $this->parseStock($rawQty);

                    if ($quantity === null || $quantity <= 0) {
                        $errors[] = "Fila {$visualRow} (Recetas): La cantidad para '{$ingredientRef}' en el plato '{$dishRef}' debe ser un número mayor a cero.";
                        continue;
                    }

                    // Resolver Plato por Nombre o SKU dentro del tenant
                    $dishKeyName = mb_strtolower($dishRef);
                    $dishKeySku = mb_strtoupper($dishRef);
                    $dish = $existingProductsByName[$dishKeyName] ?? $existingProductsBySku[$dishKeySku] ?? null;

                    if (! $dish) {
                        $dish = Product::withoutGlobalScopes()
                            ->where('business_id', $business->id)
                            ->where(function ($q) use ($dishKeySku, $dishKeyName) {
                                $q->whereRaw('UPPER(TRIM(sku)) = ?', [$dishKeySku])
                                  ->orWhereRaw('LOWER(TRIM(name)) = ?', [$dishKeyName]);
                            })
                            ->first();

                        if ($dish) {
                            if ($dish->sku) {
                                $existingProductsBySku[mb_strtoupper(trim($dish->sku))] = $dish;
                            }
                            $existingProductsByName[mb_strtolower($this->normalizeString($dish->name))] = $dish;
                        }
                    }

                    if (! $dish) {
                        $errors[] = "Fila {$visualRow} (Recetas): No se encontró el plato '{$dishRef}' en el menú.";
                        continue;
                    }

                    if ($dish->product_type === 'raw_material') {
                        $errors[] = "Fila {$visualRow} (Recetas): El producto '{$dish->name}' es un insumo y no puede tener escandallo.";
                        continue;
                    }

                    // Resolver Insumo / Ingrediente por Nombre o SKU dentro del tenant
                    $ingKeyName = mb_strtolower($ingredientRef);
                    $ingKeySku = mb_strtoupper($ingredientRef);
                    $ingredient = $existingProductsByName[$ingKeyName] ?? $existingProductsBySku[$ingKeySku] ?? null;

                    if (! $ingredient) {
                        $ingredient = Product::withoutGlobalScopes()
                            ->where('business_id', $business->id)
                            ->where(function ($q) use ($ingKeySku, $ingKeyName) {
                                $q->whereRaw('UPPER(TRIM(sku)) = ?', [$ingKeySku])
                                  ->orWhereRaw('LOWER(TRIM(name)) = ?', [$ingKeyName]);
                            })
                            ->first();

                        if ($ingredient) {
                            if ($ingredient->sku) {
                                $existingProductsBySku[mb_strtoupper(trim($ingredient->sku))] = $ingredient;
                            }
                            $existingProductsByName[mb_strtolower($this->normalizeString($ingredient->name))] = $ingredient;
                        }
                    }

                    if (! $ingredient) {
                        $errors[] = "Fila {$visualRow} (Recetas): No se encontró el ingrediente/insumo '{$ingredientRef}' para el plato '{$dish->name}'.";
                        continue;
                    }

                    if ($ingredient->id === $dish->id) {
                        $errors[] = "Fila {$visualRow} (Recetas): Un producto no puede ser ingrediente de sí mismo ('{$ingredient->name}').";
                        continue;
                    }

                    if ($ingredient->product_type === 'dish') {
                        $errors[] = "Fila {$visualRow} (Recetas): El ingrediente '{$ingredient->name}' es un plato de cocina. Solo se admiten insumos o mercancías como ingredientes de recetas.";
                        continue;
                    }

                    if (! isset($recipesByDish[$dish->id])) {
                        $recipesByDish[$dish->id] = [
                            'dish' => $dish,
                            'ingredients' => [],
                            'units' => [],
                        ];
                    }

                    // Acumular cantidades si se repite el insumo para el mismo plato
                    $recipesByDish[$dish->id]['ingredients'][$ingredient->id] =
                        ($recipesByDish[$dish->id]['ingredients'][$ingredient->id] ?? 0.0) + $quantity;
                    $recipesByDish[$dish->id]['units'][$ingredient->id] = $ingredient->base_unit ?? 'und';
                }

                // Sincronizar las recetas agrupadas por cada plato
                foreach ($recipesByDish as $dishId => $itemData) {
                    $dishModel = $itemData['dish'];
                    $recipeItems = [];
                    foreach ($itemData['ingredients'] as $ingId => $ingQty) {
                        $recipeItems[] = [
                            'ingredient_id' => $ingId,
                            'quantity' => $ingQty,
                            'unit' => $itemData['units'][$ingId] ?? 'und',
                        ];
                    }

                    $dishModel->syncRecipeItems($recipeItems);
                    $recipesCount++;
                }
            }

            $created = count($createdProductIds);
            $updated = count($updatedProductIds);

            if ($isRestaurant) {
                $summaryMessage = "Importación completada: {$dishesCount} platos, {$merchandiseCount} mercancías, {$rawMaterialsCount} insumos y {$recipesCount} recetas vinculadas.";
            } elseif ($variantsCreatedCount > 0 || $variantsUpdatedCount > 0) {
                $summaryMessage = "Importación completada: {$created} productos nuevos y {$variantsCreatedCount} tallas/variantes nuevas; {$updated} productos y {$variantsUpdatedCount} tallas/variantes actualizadas.";
            } else {
                $summaryMessage = "Importación completada: {$created} creados, {$updated} actualizados.";
            }

            return [
                'created_count' => $created,
                'updated_count' => $updated,
                'variants_created_count' => $variantsCreatedCount,
                'variants_updated_count' => $variantsUpdatedCount,
                'skipped_count' => $skipped,
                'errors' => $errors,
                'total_rows_processed' => $processedRowsCount + $skipped + count($errors),
                'dishes_count' => $dishesCount,
                'merchandise_count' => $merchandiseCount,
                'raw_materials_count' => $rawMaterialsCount,
                'recipes_count' => $recipesCount,
                'message' => $summaryMessage,
            ];
        });
    }

    /**
     * Limpia y normaliza montos en pesos colombianos (COP).
     * Soporta enteros, decimales y strings formateados ("$ 25.000", "25,000.00", "25.000").
     */
    public function parseCopCurrency(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return round((float) $value, 2);
        }

        $str = trim((string) $value);
        $str = preg_replace('/[^\d.,]/', '', $str);

        if ($str === '') {
            return null;
        }

        if (str_contains($str, '.') && str_contains($str, ',')) {
            $lastDot = strrpos($str, '.');
            $lastComma = strrpos($str, ',');
            if ($lastComma > $lastDot) {
                $str = str_replace('.', '', $str);
                $str = str_replace(',', '.', $str);
            } else {
                $str = str_replace(',', '', $str);
            }
        } elseif (str_contains($str, '.')) {
            $parts = explode('.', $str);
            if (count($parts) > 2) {
                $str = str_replace('.', '', $str);
            } elseif (count($parts) === 2) {
                if (strlen($parts[1]) === 3) {
                    $str = str_replace('.', '', $str);
                }
            }
        } elseif (str_contains($str, ',')) {
            $parts = explode(',', $str);
            if (count($parts) > 2) {
                $str = str_replace(',', '', $str);
            } elseif (count($parts) === 2) {
                if (strlen($parts[1]) === 3) {
                    $str = str_replace(',', '', $str);
                } else {
                    $str = str_replace(',', '.', $str);
                }
            }
        }

        return is_numeric($str) ? round((float) $str, 2) : null;
    }

    /**
     * Limpia y normaliza cantidades de inventario (enteros o decimales hasta 3 dígitos).
     */
    public function parseStock(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return round((float) $value, 3);
        }

        $str = trim((string) $value);
        $str = preg_replace('/[^\d.,]/', '', $str);

        if ($str === '') {
            return null;
        }

        $str = str_replace(',', '.', $str);

        return is_numeric($str) ? round((float) $str, 3) : null;
    }

    /**
     * Resuelve el tipo de producto según el giro y la modalidad leída.
     */
    protected function resolveProductType(bool $isRestaurant, mixed $rawModality, array $row, array $columnMap): string
    {
        if (! $isRestaurant) {
            return 'standard';
        }

        $modalityStr = mb_strtolower(trim((string) $rawModality));

        if ($modalityStr !== '') {
            if (preg_match('/(insumo|materia|materia prima|ingrediente|raw)/iu', $modalityStr)) {
                return 'raw_material';
            }
            if (preg_match('/(carta|menu|menú|cocina|plato)/iu', $modalityStr)) {
                return 'dish';
            }
            if (preg_match('/(mercanc|mostrador|inventario|bebida|producto)/iu', $modalityStr)) {
                return 'standard';
            }
        }

        // Si no viene modalidad especificada en restaurante:
        $rawStock = isset($columnMap['stock']) ? ($row[$columnMap['stock']] ?? null) : null;
        $stock = $this->parseStock($rawStock) ?? 0.0;

        return $stock > 0 ? 'standard' : 'dish';
    }

    /**
     * Resuelve la unidad de medida base estandarizada (gram, milliliter, unit).
     */
    protected function resolveBaseUnit(?string $rawUnit): string
    {
        if ($rawUnit === null || trim($rawUnit) === '') {
            return 'unit';
        }

        $clean = mb_strtolower(trim($rawUnit));
        if (str_contains($clean, 'gram') || $clean === 'g') {
            return 'gram';
        }
        if (str_contains($clean, 'mili') || str_contains($clean, 'ml')) {
            return 'milliliter';
        }

        return 'unit';
    }

    /**
     * Resuelve la cantidad y etiqueta de referencia para el costo del insumo.
     *
     * @return array{0: float, 1: string}
     */
    public function resolveCostReference(?string $rawPreset, string $baseUnit, float $stock): array
    {
        return $this->parseCostPresentation($rawPreset, $baseUnit, $stock);
    }

    /**
     * Parsea la presentación de costo a cantidad numérica y etiqueta canónica.
     *
     * @return array{0: float, 1: string}
     */
    public function parseCostPresentation(?string $rawPreset, string $baseUnit, float $stock = 0.0): array
    {
        $preset = mb_strtolower(trim((string) $rawPreset));
        $preset = preg_replace('/\s+/', ' ', $preset) ?? '';

        if (str_contains($preset, 'medio litro') || (str_contains($preset, '500') && (str_contains($preset, 'ml') || str_contains($preset, 'mili')))) {
            return [500.0, 'Medio Litro (500ml)'];
        }

        if (str_contains($preset, 'libra') || str_contains($preset, '500')) {
            return [500.0, 'Libra (500g)'];
        }

        if (str_contains($preset, 'kilo') || str_contains($preset, '1.000g') || str_contains($preset, '1000g') || (str_contains($preset, '1000') && (str_contains($preset, 'g') || str_contains($preset, 'gram')))) {
            return [1000.0, 'Kilo (1.000g)'];
        }

        if (str_contains($preset, 'litro') || str_contains($preset, '1.000ml') || str_contains($preset, '1000ml') || (str_contains($preset, '1000') && (str_contains($preset, 'ml') || str_contains($preset, 'mili')))) {
            return [1000.0, 'Litro (1.000ml)'];
        }

        if (str_contains($preset, 'gramo') || str_contains($preset, '1g') || str_contains($preset, '1 g')) {
            return [1.0, 'Por Gramo (1g)'];
        }

        if (str_contains($preset, 'mililitro') || str_contains($preset, '1ml') || str_contains($preset, '1 ml')) {
            return [1.0, 'Por Mililitro (1ml)'];
        }

        if (str_contains($preset, 'stock') || str_contains($preset, 'inicial')) {
            $qty = $stock > 0 ? $stock : 1.0;
            return [$qty, 'Stock inicial'];
        }

        if (str_contains($preset, 'unidad') || str_contains($preset, '1 und') || str_contains($preset, '1und') || $baseUnit === 'unit') {
            return [1.0, 'Por Unidad (1 und)'];
        }

        // Si no se especificó preset o es unidad base
        if ($baseUnit === 'gram') {
            return [1.0, 'Por Gramo (1g)'];
        }
        if ($baseUnit === 'milliliter') {
            return [1.0, 'Por Mililitro (1ml)'];
        }

        return [1.0, 'Por Unidad (1 und)'];
    }

    /**
     * Lee las filas de la hoja de catálogo y opcionalmente de la hoja de recetas.
     *
     * @return array{sheet1: array<int, array<int, mixed>>, sheet2: array<int, array<int, mixed>>, sheet1_worksheet: Worksheet}
     */
    protected function readSpreadsheetRows(string $filePath, string $extension): array
    {
        if ($extension === 'csv' || $extension === 'txt') {
            $reader = new CsvReader();
            $reader->setDelimiter($this->detectCsvDelimiter($filePath));
            $reader->setInputEncoding('UTF-8');
            $spreadsheet = $reader->load($filePath);
            $spreadsheet->setActiveSheetIndex(0);
            $sheet1Worksheet = $spreadsheet->getActiveSheet();

            return [
                'sheet1' => $sheet1Worksheet->toArray(null, true, false, false),
                'sheet2' => [],
                'sheet1_worksheet' => $sheet1Worksheet,
            ];
        }

        $spreadsheet = IOFactory::load($filePath);
        $spreadsheet->setActiveSheetIndex(0);
        $sheet1Worksheet = $spreadsheet->getActiveSheet();
        $sheet1Rows = $sheet1Worksheet->toArray(null, true, false, false);

        $sheet2Rows = [];
        if ($spreadsheet->sheetNameExists('Recetas_Escandallo')) {
            $sheet2Rows = $spreadsheet->getSheetByName('Recetas_Escandallo')->toArray(null, true, false, false);
        } else {
            foreach ($spreadsheet->getAllSheets() as $sheet) {
                $title = mb_strtolower(trim($sheet->getTitle()));
                if (str_contains($title, 'receta') || str_contains($title, 'escandallo')) {
                    $sheet2Rows = $sheet->toArray(null, true, false, false);
                    break;
                }
            }
        }

        return [
            'sheet1' => $sheet1Rows,
            'sheet2' => $sheet2Rows,
            'sheet1_worksheet' => $sheet1Worksheet,
        ];
    }

    /**
     * Compatibilidad retroactiva: lee todas las filas de la primera hoja del archivo.
     *
     * @return array<int, array<int, mixed>>
     */
    protected function readRowsFromFile(string $filePath, string $extension): array
    {
        return $this->readSpreadsheetRows($filePath, $extension)['sheet1'];
    }

    /**
     * Parsea una celda de Columna C (Talla / Variante) soportando:
     * - Modo 1 (simple): celda vacía.
     * - Modo 2 (compact_multi): pares "Talla:Cantidad" separados por coma o punto y coma (ej. "S:20, M:20, L:30").
     * - Modo 3 (compact_single): un solo par "Talla:Cantidad" (ej. "M:15" o serial hora de Excel "39:20" -> "39:20:00").
     * - Modo 4 (classic): etiqueta de talla simple (ej. "M", "38") tomando el Stock Inicial de Columna I.
     *
     * @return array{
     *     valid: bool,
     *     mode: 'simple'|'compact_multi'|'compact_single'|'classic',
     *     uses_inline_stock: bool,
     *     variants: array<int, array{size: string, stock: float|null}>,
     *     error: string|null
     * }
     */
    public function parseVariantCellSpec(Cell $cell): array
    {
        $rawValue = $cell->isFormula() ? $cell->getCalculatedValue() : $cell->getValue();

        if ($rawValue === null || (is_string($rawValue) && $this->normalizeString($rawValue) === '')) {
            return [
                'valid' => true,
                'mode' => 'simple',
                'uses_inline_stock' => false,
                'variants' => [],
                'error' => null,
            ];
        }

        $specText = '';

        // Recuperación primaria: si Excel interpretó "39:20" o "12:05" como duración/hora (serial numérico < 20 días)
        if (is_numeric($rawValue) && (float) $rawValue >= 0 && (float) $rawValue < 20) {
            $formatCode = (string) $cell->getStyle()->getNumberFormat()->getFormatCode();
            $looksLikeTimeFormat = ExcelDate::isDateTime($cell)
                || (bool) preg_match('/(?:^|[^\w])h.*m|mm:ss/i', $formatCode);

            if ($looksLikeTimeFormat) {
                $totalSeconds = (int) round(((float) $rawValue) * 86400);
                if ($totalSeconds >= 0 && ($totalSeconds % 60) === 0) {
                    $hours = intdiv($totalSeconds, 3600);
                    $minutes = intdiv($totalSeconds % 3600, 60);
                    $specText = $hours . ':' . $minutes;
                }
            }
        }

        if ($specText === '') {
            $specText = $this->normalizeString($cell->getFormattedValue());
            if ($specText === '' && ! is_object($rawValue)) {
                $specText = $this->normalizeString((string) $rawValue);
            }
        }

        if ($specText === '') {
            return [
                'valid' => true,
                'mode' => 'simple',
                'uses_inline_stock' => false,
                'variants' => [],
                'error' => null,
            ];
        }

        // Respaldo secundario: cadena formateada tipo hora sin segundos distintos de cero ("39:20:00" -> "39:20")
        if (preg_match('/^\s*(\d{1,3}):(\d{1,2}):00\s*$/', $specText, $timeMatches)) {
            $specText = ((int) $timeMatches[1]) . ':' . ((int) $timeMatches[2]);
        }

        // Modo 2: Lista compacta separada por coma o punto y coma (ej. "S:20, M:20, L:30" o "38:10; 39:15")
        if (str_contains($specText, ',') || str_contains($specText, ';')) {
            $trimmedSpec = rtrim($specText, " \t\n\r\0\x0B,;");
            if ($trimmedSpec === '') {
                return [
                    'valid' => false,
                    'mode' => 'compact_multi',
                    'uses_inline_stock' => false,
                    'variants' => [],
                    'error' => "La especificación de tallas '{$specText}' está vacía o solo contiene separadores.",
                ];
            }

            $segments = preg_split('/[,;]/u', $trimmedSpec);
            $variants = [];
            $seenSizes = [];

            foreach ($segments as $segment) {
                $trimmedSegment = trim((string) $segment);
                if ($trimmedSegment === '') {
                    return [
                        'valid' => false,
                        'mode' => 'compact_multi',
                        'uses_inline_stock' => false,
                        'variants' => [],
                        'error' => "Formato de tallas inválido en '{$specText}': existe un segmento vacío entre separadores.",
                    ];
                }

                $pairResult = $this->validateVariantPairSegment($trimmedSegment);
                if (! $pairResult['valid']) {
                    return [
                        'valid' => false,
                        'mode' => 'compact_multi',
                        'uses_inline_stock' => false,
                        'variants' => [],
                        'error' => $pairResult['error'],
                    ];
                }

                $sizeKey = mb_strtolower($pairResult['size']);
                if (isset($seenSizes[$sizeKey])) {
                    return [
                        'valid' => false,
                        'mode' => 'compact_multi',
                        'uses_inline_stock' => false,
                        'variants' => [],
                        'error' => "La talla '{$pairResult['size']}' está duplicada dentro de '{$specText}'. Cada talla debe aparecer una sola vez.",
                    ];
                }

                $seenSizes[$sizeKey] = true;
                $variants[] = [
                    'size' => $pairResult['size'],
                    'stock' => $pairResult['stock'],
                ];
            }

            return [
                'valid' => true,
                'mode' => count($variants) > 1 ? 'compact_multi' : 'compact_single',
                'uses_inline_stock' => true,
                'variants' => $variants,
                'error' => null,
            ];
        }

        // Modo 3: Un solo par "Talla:Cantidad" (ej. "M:15" o "39:20")
        if (str_contains($specText, ':')) {
            $pairResult = $this->validateVariantPairSegment($specText);
            if (! $pairResult['valid']) {
                return [
                    'valid' => false,
                    'mode' => 'compact_single',
                    'uses_inline_stock' => false,
                    'variants' => [],
                    'error' => $pairResult['error'],
                ];
            }

            return [
                'valid' => true,
                'mode' => 'compact_single',
                'uses_inline_stock' => true,
                'variants' => [[
                    'size' => $pairResult['size'],
                    'stock' => $pairResult['stock'],
                ]],
                'error' => null,
            ];
        }

        // Modo 4: Talla clásica individual (sin ":" ni separadores, ej. "M", "38")
        if (mb_strlen($specText) > 30) {
            return [
                'valid' => false,
                'mode' => 'classic',
                'uses_inline_stock' => false,
                'variants' => [],
                'error' => "La Talla / Variante '{$specText}' no puede superar los 30 caracteres.",
            ];
        }

        return [
            'valid' => true,
            'mode' => 'classic',
            'uses_inline_stock' => false,
            'variants' => [[
                'size' => $specText,
                'stock' => null,
            ]],
            'error' => null,
        ];
    }

    /**
     * Valida un segmento individual con formato estricto "Talla:Cantidad".
     *
     * @return array{valid: bool, size: string|null, stock: float|null, error: string|null}
     */
    protected function validateVariantPairSegment(string $segment): array
    {
        $colonCount = substr_count($segment, ':');
        if ($colonCount === 0) {
            return [
                'valid' => false,
                'size' => null,
                'stock' => null,
                'error' => "Formato inválido en Talla / Variante ('{$segment}'). Parece faltar ':' entre la talla y el stock (ej. {$segment}:15). Usa Talla:Cantidad separado por comas (ej. 41:10, 42:10, 43:15, 44:10).",
            ];
        }

        if ($colonCount > 1) {
            return [
                'valid' => false,
                'size' => null,
                'stock' => null,
                'error' => "Formato inválido en Talla / Variante ('{$segment}'). Use exactamente un ':' entre la talla y la cantidad (ej. S:20, M:20 o 39:15).",
            ];
        }

        [$rawSize, $rawQty] = explode(':', $segment, 2);
        $size = $this->normalizeString($rawSize);
        $qtyText = trim($rawQty);

        if ($size === '') {
            return [
                'valid' => false,
                'size' => null,
                'stock' => null,
                'error' => "Falta el nombre de la talla en '{$segment}'. Use el formato Talla:Cantidad.",
            ];
        }

        if (mb_strlen($size) > 30) {
            return [
                'valid' => false,
                'size' => null,
                'stock' => null,
                'error' => "La Talla / Variante '{$size}' no puede superar los 30 caracteres.",
            ];
        }

        if ($qtyText === '' || ! preg_match('/^\d+(?:\.\d{1,3})?$/', $qtyText)) {
            return [
                'valid' => false,
                'size' => null,
                'stock' => null,
                'error' => "La cantidad para la talla '{$size}' ('{$qtyText}') debe ser un número mayor o igual a cero (hasta 3 decimales).",
            ];
        }

        $qty = round((float) $qtyText, 3);
        if ($qty > 999999) {
            return [
                'valid' => false,
                'size' => null,
                'stock' => null,
                'error' => "La cantidad para la talla '{$size}' no puede superar 999.999 unidades.",
            ];
        }

        return [
            'valid' => true,
            'size' => $size,
            'stock' => $qty,
            'error' => null,
        ];
    }

    /**
     * Determina si un SKU corresponde al patrón autogenerado por PuntoStock (ART-XXX, PRD-XXX, PLT-XXX, INS-XXX).
     */
    protected function isAutogeneratedSku(string $sku): bool
    {
        $clean = trim($sku);

        return $clean !== '' && (bool) preg_match('/^(?:ART|PRD|PLT|INS)-\d+$/i', $clean);
    }

    /**
     * Detecta el delimitador de un archivo CSV analizando su primera línea.
     */
    protected function detectCsvDelimiter(string $path): string
    {
        $handle = fopen($path, 'r');
        if (! $handle) {
            return ',';
        }

        $line = fgets($handle);
        fclose($handle);

        if (! $line) {
            return ',';
        }

        $semicolons = substr_count($line, ';');
        $commas = substr_count($line, ',');
        $tabs = substr_count($line, "\t");

        if ($semicolons > $commas && $semicolons > $tabs) {
            return ';';
        }
        if ($tabs > $commas && $tabs > $semicolons) {
            return "\t";
        }

        return ',';
    }

    /**
     * Resuelve dinámicamente el mapa de columnas para Comercio Retail.
     *
     * @param array<int, mixed> $headerRow
     * @return array<string, int>
     */
    public function resolveRetailColumnMap(array $headerRow): array
    {
        return $this->resolveRestaurantColumnMap($headerRow);
    }

    /**
     * Parsea la tarifa de IVA desde Excel (ej. "19%", "19% (General)", "5", "0% (Exento)", "Heredar", "").
     *
     * @return array{0: bool, 1: float|null}
     */
    public function parseTaxRate(mixed $rawTaxRate): array
    {
        if ($rawTaxRate === null || trim((string) $rawTaxRate) === '') {
            return [true, null];
        }

        $clean = mb_strtolower(trim((string) $rawTaxRate));
        $clean = strtr($clean, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
        $clean = preg_replace('/\s+/', ' ', $clean) ?? '';

        if (str_contains($clean, 'heredar') || str_contains($clean, 'defecto') || str_contains($clean, 'negocio')) {
            return [true, null];
        }

        if (str_contains($clean, 'exento') || str_contains($clean, 'excluido') || $clean === '0' || $clean === '0%' || $clean === '0.00' || $clean === '0.0') {
            return [true, 0.00];
        }

        if (preg_match('/\b19\b/', $clean) || str_contains($clean, '19%') || (is_numeric($clean) && (float) $clean == 19.0)) {
            return [true, 19.00];
        }

        if (preg_match('/\b5\b/', $clean) || str_contains($clean, '5%') || (is_numeric($clean) && (float) $clean == 5.0)) {
            return [true, 5.00];
        }

        if (preg_match('/\b0\b/', $clean) || (is_numeric($clean) && (float) $clean == 0.0)) {
            return [true, 0.00];
        }

        return [false, null];
    }

    /**
     * Resuelve dinámicamente el mapa de columnas a partir de la fila de encabezados.
     * Identifica los índices canónicos:
     * - name, modality, category, sale_price, base_unit, cost_presentation (y cost_reference_preset),
     *   cost_price (y purchase_price), stock, min_stock, sku, description.
     *
     * @param array<int, mixed> $headerRow
     * @return array<string, int>
     */
    public function resolveRestaurantColumnMap(array $headerRow): array
    {
        $map = [];

        foreach ($headerRow as $colIdx => $cellVal) {
            if ($cellVal === null || $cellVal === '') {
                continue;
            }

            $key = $this->normalizeHeader(strval($cellVal));
            if ($key && ! isset($map[$key])) {
                $map[$key] = $colIdx;
                // Aliases canónicos para retrocompatibilidad total
                if ($key === 'cost_reference_preset') {
                    $map['cost_presentation'] = $colIdx;
                } elseif ($key === 'cost_presentation') {
                    $map['cost_reference_preset'] = $colIdx;
                }
                if ($key === 'purchase_price') {
                    $map['cost_price'] = $colIdx;
                } elseif ($key === 'cost_price') {
                    $map['purchase_price'] = $colIdx;
                }
            }
        }

        return $map;
    }

    /**
     * Inspecciona las primeras 10 filas para localizar la fila de encabezados en el catálogo.
     *
     * @return array{row_index: int, column_map: array<string, int>}|null
     */
    protected function detectHeaderRow(array $rows): ?array
    {
        $maxScan = min(10, count($rows));

        for ($r = 0; $r < $maxScan; $r++) {
            $row = $rows[$r];
            $map = $this->resolveRestaurantColumnMap($row);

            // Si contiene nombre y al menos precio de venta, categoría, compra o modalidad
            if (isset($map['name']) && (isset($map['sale_price']) || isset($map['category']) || isset($map['purchase_price']) || isset($map['modality']))) {
                return [
                    'row_index' => $r,
                    'column_map' => $map,
                ];
            }
        }

        return null;
    }

    /**
     * Normaliza el texto de un encabezado a una clave canónica.
     */
    protected function normalizeHeader(string $rawHeader): ?string
    {
        $clean = mb_strtolower(trim($rawHeader));
        $clean = strtr($clean, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            '*' => '', '/' => ' ', '-' => ' ', '_' => ' ',
        ]);
        $clean = preg_replace('/\s+/', ' ', $clean);

        if (
            str_contains($clean, 'nombre del producto') ||
            str_contains($clean, 'nombre del plato') ||
            str_contains($clean, 'nombre del plato o producto') ||
            str_contains($clean, 'nombre del plato mercancia o insumo') ||
            $clean === 'nombre' ||
            $clean === 'producto' ||
            $clean === 'plato'
        ) {
            return 'name';
        }

        if (str_contains($clean, 'modalidad')) {
            return 'modality';
        }

        if (
            str_contains($clean, 'unidad de medida base') ||
            str_contains($clean, 'unidad de medida') ||
            str_contains($clean, 'unidad base') ||
            $clean === 'unidad' ||
            str_contains($clean, 'base unit')
        ) {
            return 'base_unit';
        }

        if (
            str_contains($clean, 'presentacion del costo') ||
            str_contains($clean, 'presentacion costo') ||
            str_contains($clean, 'presentacion') ||
            str_contains($clean, 'cost reference')
        ) {
            return 'cost_reference_preset';
        }

        if (str_contains($clean, 'categoria')) {
            return 'category';
        }

        if (
            str_contains($clean, 'talla') ||
            str_contains($clean, 'variante') ||
            $clean === 'size' ||
            $clean === 'sizes'
        ) {
            return 'variant_size';
        }

        if (
            str_contains($clean, 'minima mayorista') ||
            str_contains($clean, 'minimo mayorista') ||
            str_contains($clean, 'cant minima') ||
            str_contains($clean, 'cantidad minima') ||
            str_contains($clean, 'wholesale min qty') ||
            str_contains($clean, 'wholesale_min_qty')
        ) {
            return 'wholesale_min_qty';
        }

        if (
            str_contains($clean, 'por mayor') ||
            str_contains($clean, 'mayorista') ||
            str_contains($clean, 'wholesale price') ||
            str_contains($clean, 'wholesale_price')
        ) {
            return 'wholesale_price';
        }

        if (
            str_contains($clean, 'precio de venta') ||
            str_contains($clean, 'precio venta') ||
            str_contains($clean, 'al detal') ||
            $clean === 'pvp' ||
            $clean === 'precio'
        ) {
            return 'sale_price';
        }

        if (str_contains($clean, 'compra') || str_contains($clean, 'costo') || str_contains($clean, 'cost_price')) {
            return 'purchase_price';
        }

        if (str_contains($clean, 'minimo') || str_contains($clean, 'min stock') || str_contains($clean, 'stock min')) {
            return 'min_stock';
        }

        if (str_contains($clean, 'stock inicial') || $clean === 'stock' || str_contains($clean, 'existencias') || str_contains($clean, 'cantidad')) {
            return 'stock';
        }

        if (str_contains($clean, 'codigo') || str_contains($clean, 'sku')) {
            return 'sku';
        }

        if (str_contains($clean, 'descripcion') || str_contains($clean, 'acompan') || str_contains($clean, 'notas') || str_contains($clean, 'detalle')) {
            return 'description';
        }

        if (
            str_contains($clean, 'tarifa iva') ||
            str_contains($clean, 'iva') ||
            str_contains($clean, 'impuesto') ||
            str_contains($clean, 'tax_rate') ||
            str_contains($clean, 'tax rate')
        ) {
            return 'tax_rate';
        }

        return null;
    }

    /**
     * Inspecciona las primeras 10 filas de la hoja de recetas para localizar los encabezados.
     *
     * @return array{row_index: int, column_map: array<string, int>}|null
     */
    protected function detectRecipeHeaderRow(array $rows): ?array
    {
        $maxScan = min(10, count($rows));

        for ($r = 0; $r < $maxScan; $r++) {
            $row = $rows[$r];
            $map = [];

            foreach ($row as $colIdx => $cellVal) {
                if ($cellVal === null || $cellVal === '') {
                    continue;
                }

                $clean = mb_strtolower(trim((string) $cellVal));
                $clean = strtr($clean, [
                    'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
                    '*' => '', '/' => ' ', '-' => ' ', '_' => ' ',
                ]);
                $clean = preg_replace('/\s+/', ' ', $clean);

                if (str_contains($clean, 'plato') || str_contains($clean, 'producto final') || str_contains($clean, 'receta')) {
                    $map['dish'] = $colIdx;
                } elseif (str_contains($clean, 'insumo') || str_contains($clean, 'ingrediente') || str_contains($clean, 'materia prima')) {
                    $map['ingredient'] = $colIdx;
                } elseif (str_contains($clean, 'cantidad') || str_contains($clean, 'porcion') || str_contains($clean, 'gramaje')) {
                    $map['quantity'] = $colIdx;
                } elseif (str_contains($clean, 'nota') || str_contains($clean, 'merma') || str_contains($clean, 'instruccion')) {
                    $map['notes'] = $colIdx;
                }
            }

            if (isset($map['dish']) && isset($map['ingredient']) && isset($map['quantity'])) {
                return [
                    'row_index' => $r,
                    'column_map' => $map,
                ];
            }
        }

        return null;
    }

    /**
     * Verifica si una fila está completamente vacía.
     */
    protected function isRowEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if ($cell !== null && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Normaliza cadenas de texto eliminando espacios sobrantes e ignorando diferencias sutiles.
     */
    public function normalizeString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $str = trim((string) $value);

        return preg_replace('/\s+/', ' ', $str) ?? '';
    }

    /**
     * Genera una plantilla Excel oficial (.xlsx) de nivel corporativo para Retail o Restaurante.
     */
    public function generateTemplate(string $type, string $destPath): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Segoe UI');

        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'CBD5E1'],
                ],
            ],
        ];

        $headerStyleNavy = [
            'font' => [
                'name' => 'Segoe UI',
                'size' => 11,
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '002060'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
        ];

        $headerStyleBlue = [
            'font' => [
                'name' => 'Segoe UI',
                'size' => 11,
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1E3A8A'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
        ];

        if ($type === 'restaurant') {
            // ==========================================
            // HOJA 1: Menu_y_Productos
            // ==========================================
            $sheet1 = $spreadsheet->getActiveSheet();
            $sheet1->setTitle('Menu_y_Productos');

            $sheet1->setCellValue('A1', 'PUNTOSTOCK — PLANTILLA OFICIAL DE MENÚ, MERCANCÍA E INSUMOS (RESTAURANTES Y GASTROBARES)');
            $sheet1->getStyle('A1')->getFont()->setSize(16)->setBold(true)->getColor()->setRGB('0F172A');

            $sheet1->setCellValue('A2', 'Diligencie sus platos, bebidas e insumos a partir de la fila 5. No modifique los encabezados de la fila 4. Los campos con (*) son obligatorios.');
            $sheet1->getStyle('A2')->getFont()->setSize(11)->setItalic(true)->getColor()->setRGB('475569');

            $headers1 = [
                'A4' => 'Nombre del Plato, Mercancía o Insumo *',
                'B4' => 'Modalidad *',
                'C4' => 'Categoría *',
                'D4' => 'Precio de Venta (COP) *',
                'E4' => 'Unidad de Medida Base *',
                'F4' => 'Presentación del Costo',
                'G4' => 'Precio de Compra / Costo (COP)',
                'H4' => 'Stock Inicial',
                'I4' => 'Stock Mínimo',
                'J4' => 'Código / SKU',
                'K4' => 'Descripción / Notas',
            ];
            foreach ($headers1 as $cell => $val) {
                $sheet1->setCellValue($cell, $val);
            }

            // Ejemplos representativos (dejar columna J vacía/null para que se autogenere el SKU sin colisionar)
            $sheet1->setCellValue('A5', 'Hamburguesa Especial');
            $sheet1->setCellValue('B5', 'Carta');
            $sheet1->setCellValue('C5', 'Hamburguesas');
            $sheet1->setCellValue('D5', 28000);
            $sheet1->setCellValue('E5', 'Unidad (und)');
            $sheet1->setCellValue('F5', 'Por Unidad (1 und)');
            $sheet1->setCellValue('G5', 0);
            $sheet1->setCellValue('H5', 0);
            $sheet1->setCellValue('I5', 0);
            $sheet1->setCellValue('J5', null);
            $sheet1->setCellValue('K5', 'Hamburguesa artesanal con carne angus, pan brioche y vegetales');

            $sheet1->setCellValue('A6', 'Gaseosa 400ml');
            $sheet1->setCellValue('B6', 'Mercancía');
            $sheet1->setCellValue('C6', 'Bebidas');
            $sheet1->setCellValue('D6', 4500);
            $sheet1->setCellValue('E6', 'Unidad (und)');
            $sheet1->setCellValue('F6', 'Por Unidad (1 und)');
            $sheet1->setCellValue('G6', 2500);
            $sheet1->setCellValue('H6', 48);
            $sheet1->setCellValue('I6', 12);
            $sheet1->setCellValue('J6', null);
            $sheet1->setCellValue('K6', 'Botella pet no retornable');

            $sheet1->setCellValue('A7', 'Carne de Res Molida');
            $sheet1->setCellValue('B7', 'Insumo / Materia Prima');
            $sheet1->setCellValue('C7', 'Carnes');
            $sheet1->setCellValue('D7', null);
            $sheet1->setCellValue('E7', 'Gramos (g)');
            $sheet1->setCellValue('F7', 'Por Libra (500g)');
            $sheet1->setCellValue('G7', 16000);
            $sheet1->setCellValue('H7', 5000);
            $sheet1->setCellValue('I7', 1000);
            $sheet1->setCellValue('J7', null);
            $sheet1->setCellValue('K7', 'Carne molida magra 80/20');

            $sheet1->setCellValue('A8', 'Aceite Vegetal');
            $sheet1->setCellValue('B8', 'Insumo / Materia Prima');
            $sheet1->setCellValue('C8', 'Abarrotes');
            $sheet1->setCellValue('D8', null);
            $sheet1->setCellValue('E8', 'Mililitros (ml)');
            $sheet1->setCellValue('F8', 'Por Litro (1.000ml)');
            $sheet1->setCellValue('G8', 12000);
            $sheet1->setCellValue('H8', 3000);
            $sheet1->setCellValue('I8', 500);
            $sheet1->setCellValue('J8', null);
            $sheet1->setCellValue('K8', 'Aceite vegetal para freidora');

            $sheet1->setCellValue('A9', 'Pan Brioche Artesanal');
            $sheet1->setCellValue('B9', 'Insumo / Materia Prima');
            $sheet1->setCellValue('C9', 'Panadería');
            $sheet1->setCellValue('D9', null);
            $sheet1->setCellValue('E9', 'Unidad (und)');
            $sheet1->setCellValue('F9', 'Por Unidad (1 und)');
            $sheet1->setCellValue('G9', 2000);
            $sheet1->setCellValue('H9', 60);
            $sheet1->setCellValue('I9', 10);
            $sheet1->setCellValue('J9', null);
            $sheet1->setCellValue('K9', 'Pan brioche individual para hamburguesa');

            // Validaciones de lista desplegable como rangos limpios
            $modalityVal = new DataValidation();
            $modalityVal->setType(DataValidation::TYPE_LIST);
            $modalityVal->setErrorStyle(DataValidation::STYLE_INFORMATION);
            $modalityVal->setAllowBlank(false);
            $modalityVal->setShowDropDown(true);
            $modalityVal->setShowErrorMessage(true);
            $modalityVal->setShowInputMessage(true);
            $modalityVal->setErrorTitle('Modalidad no válida');
            $modalityVal->setError('Seleccione: Carta, Mercancía o Insumo / Materia Prima');
            $modalityVal->setPromptTitle('Modalidad del producto');
            $modalityVal->setPrompt('Elija: Carta (cocina), Mercancía (mostrador con stock) o Insumo / Materia Prima.');
            $modalityVal->setFormula1('"Carta,Mercancía,Insumo / Materia Prima"');

            $unitVal = new DataValidation();
            $unitVal->setType(DataValidation::TYPE_LIST);
            $unitVal->setErrorStyle(DataValidation::STYLE_INFORMATION);
            $unitVal->setAllowBlank(true);
            $unitVal->setShowDropDown(true);
            $unitVal->setShowErrorMessage(true);
            $unitVal->setShowInputMessage(true);
            $unitVal->setErrorTitle('Unidad no válida');
            $unitVal->setError('Seleccione: Gramos (g), Mililitros (ml) o Unidad (und)');
            $unitVal->setPromptTitle('Unidad de Medida Base');
            $unitVal->setPrompt('Requerido para Insumos: Gramos (g), Mililitros (ml) o Unidad (und).');
            $unitVal->setFormula1('"Gramos (g),Mililitros (ml),Unidad (und)"');

            $presetVal = new DataValidation();
            $presetVal->setType(DataValidation::TYPE_LIST);
            $presetVal->setErrorStyle(DataValidation::STYLE_INFORMATION);
            $presetVal->setAllowBlank(true);
            $presetVal->setShowDropDown(true);
            $presetVal->setShowErrorMessage(true);
            $presetVal->setShowInputMessage(true);
            $presetVal->setErrorTitle('Presentación no válida');
            $presetVal->setError('Seleccione una opción de presentación de costo válida.');
            $presetVal->setPromptTitle('Presentación del Costo');
            $presetVal->setPrompt('Indica a qué cantidad corresponde el costo digitado.');
            $presetVal->setFormula1('"Por Libra (500g),Por Kilo (1.000g),Por Gramo (1g),Por Litro (1.000ml),Por Medio Litro (500ml),Por Mililitro (1ml),Por Unidad (1 und),Por Stock Inicial"');

            $sheet1->setDataValidation('B5:B500', $modalityVal);
            $sheet1->setDataValidation('E5:E500', $unitVal);
            $sheet1->setDataValidation('F5:F500', $presetVal);

            $sheet1->getStyle('A4:K4')->applyFromArray($headerStyleNavy);
            $sheet1->getStyle('A4:K9')->applyFromArray($borderStyle);
            $sheet1->getStyle('D5:D9')->getNumberFormat()->setFormatCode('#,##0');
            $sheet1->getStyle('G5:G9')->getNumberFormat()->setFormatCode('#,##0');
            $sheet1->getStyle('H5:I9')->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet1->getRowDimension(1)->setRowHeight(26.0);
            $sheet1->getRowDimension(4)->setRowHeight(36.0);
            $sheet1->freezePane('A5');

            $sheet1Widths = [
                'A' => 44.0,
                'B' => 28.0,
                'C' => 18.0,
                'D' => 24.0,
                'E' => 28.0,
                'F' => 30.0,
                'G' => 32.0,
                'H' => 18.0,
                'I' => 18.0,
                'J' => 18.0,
                'K' => 60.0,
            ];
            foreach ($sheet1Widths as $col => $w) {
                $sheet1->getColumnDimension($col)->setWidth($w);
            }

            // ==========================================
            // HOJA 2: Recetas_Escandallo
            // ==========================================
            $sheet2 = $spreadsheet->createSheet();
            $sheet2->setTitle('Recetas_Escandallo');

            $sheet2->setCellValue('A1', 'PUNTOSTOCK — CONFIGURACIÓN DE RECETAS Y ESCANDALLO (BOM)');
            $sheet2->getStyle('A1')->getFont()->setSize(16)->setBold(true)->getColor()->setRGB('0F172A');

            $sheet2->setCellValue('A2', 'Relacione los insumos que componen cada plato de su menú. Si un plato tiene varios insumos, ingrese una fila por cada insumo repitiendo el nombre o SKU del plato.');
            $sheet2->getStyle('A2')->getFont()->setSize(11)->setItalic(true)->getColor()->setRGB('475569');

            $headers2 = [
                'A4' => 'Nombre o SKU del Plato *',
                'B4' => 'Nombre o SKU del Insumo / Ingrediente *',
                'C4' => 'Cantidad Utilizada *',
                'D4' => 'Unidad de Medida (Informativo)',
                'E4' => 'Costo Estimado Renglón (COP)',
                'F4' => 'Notas / Merma / Instrucciones',
            ];
            foreach ($headers2 as $cell => $val) {
                $sheet2->setCellValue($cell, $val);
            }

            // Filas de ejemplo de receta para Hamburguesa Especial
            $sheet2->setCellValue('A5', 'Hamburguesa Especial');
            $sheet2->setCellValue('B5', 'Carne de Res Molida');
            $sheet2->setCellValue('C5', 150);
            $sheet2->setCellValue('F5', 'Porción de carne angus 150g');

            $sheet2->setCellValue('A6', 'Hamburguesa Especial');
            $sheet2->setCellValue('B6', 'Pan Brioche Artesanal');
            $sheet2->setCellValue('C6', 1);
            $sheet2->setCellValue('F6', 'Pan base artesanal');

            $sheet2->setCellValue('A7', 'Hamburguesa Especial');
            $sheet2->setCellValue('B7', 'Aceite Vegetal');
            $sheet2->setCellValue('C7', 20);
            $sheet2->setCellValue('F7', 'Para sellado en plancha');

            // Fórmulas 100% dinámicas para D y E desde la fila 5 hasta la 100 leyendo Col F (Presentación) de Menu_y_Productos
            $costFmt = 'IFERROR(INDEX(Menu_y_Productos!$G$5:$G$500, MATCH(TRIM(B%d), Menu_y_Productos!$A$5:$A$500, 0)), IFERROR(INDEX(Menu_y_Productos!$G$5:$G$500, MATCH(TRIM(B%d), Menu_y_Productos!$J$5:$J$500, 0)), 0))';
            $presetFmt = 'IFERROR(INDEX(Menu_y_Productos!$F$5:$F$500, MATCH(TRIM(B%d), Menu_y_Productos!$A$5:$A$500, 0)), IFERROR(INDEX(Menu_y_Productos!$F$5:$F$500, MATCH(TRIM(B%d), Menu_y_Productos!$J$5:$J$500, 0)), ""))';
            $stockFmt = 'IFERROR(INDEX(Menu_y_Productos!$H$5:$H$500, MATCH(TRIM(B%d), Menu_y_Productos!$A$5:$A$500, 0)), IFERROR(INDEX(Menu_y_Productos!$H$5:$H$500, MATCH(TRIM(B%d), Menu_y_Productos!$J$5:$J$500, 0)), 1))';

            for ($r = 5; $r <= 100; $r++) {
                $sheet2->setCellValue(
                    "D{$r}",
                    "=IF(TRIM(B{$r})=\"\", \"\", IFERROR(INDEX(Menu_y_Productos!\$E\$5:\$E\$500, MATCH(TRIM(B{$r}), Menu_y_Productos!\$A\$5:\$A\$500, 0)), IFERROR(INDEX(Menu_y_Productos!\$E\$5:\$E\$500, MATCH(TRIM(B{$r}), Menu_y_Productos!\$J\$5:\$J\$500, 0)), \"Verificar Insumo\")))"
                );

                $c = sprintf($costFmt, $r, $r);
                $p = sprintf($presetFmt, $r, $r);
                $st = sprintf($stockFmt, $r, $r);
                $div = "IF(ISNUMBER(SEARCH(\"500\", {$p})), 500, IF(OR(ISNUMBER(SEARCH(\"kilo\", {$p})), ISNUMBER(SEARCH(\"litro\", {$p})), ISNUMBER(SEARCH(\"1.000\", {$p}))), 1000, IF(ISNUMBER(SEARCH(\"stock\", {$p})), MAX(1, {$st}), 1)))";

                $sheet2->setCellValue("E{$r}", "=IF(OR(TRIM(B{$r})=\"\", C{$r}=\"\"), \"\", IFERROR(ROUND(C{$r} * ({$c} / ({$div})), 2), 0))");
            }

            // Validación de cantidad > 0 en Columna C como rango limpio
            $qtyVal = new DataValidation();
            $qtyVal->setType(DataValidation::TYPE_DECIMAL);
            $qtyVal->setOperator(DataValidation::OPERATOR_GREATERTHAN);
            $qtyVal->setFormula1('0');
            $qtyVal->setAllowBlank(false);
            $qtyVal->setShowErrorMessage(true);
            $qtyVal->setErrorTitle('Cantidad no válida');
            $qtyVal->setError('La cantidad utilizada debe ser un número decimal o entero mayor a cero.');

            $sheet2->setDataValidation('C5:C500', $qtyVal);

            $sheet2->getStyle('A4:F4')->applyFromArray($headerStyleNavy);
            $sheet2->getStyle('A4:F7')->applyFromArray($borderStyle);
            $sheet2->getStyle('C5:C100')->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet2->getStyle('E5:E100')->getNumberFormat()->setFormatCode('#,##0');
            $sheet2->getRowDimension(1)->setRowHeight(26.0);
            $sheet2->getRowDimension(4)->setRowHeight(36.0);
            $sheet2->freezePane('A5');

            $sheet2Widths = [
                'A' => 40.0,
                'B' => 42.0,
                'C' => 24.0,
                'D' => 24.0,
                'E' => 30.0,
                'F' => 38.0,
            ];
            foreach ($sheet2Widths as $col => $w) {
                $sheet2->getColumnDimension($col)->setWidth($w);
            }

            // ==========================================
            // HOJA 3: Instrucciones_Restaurante
            // ==========================================
            $sheet3 = $spreadsheet->createSheet();
            $sheet3->setTitle('Instrucciones_Restaurante');

            $sheet3->setCellValue('A1', 'GUÍA OFICIAL DE IMPORTACIÓN — MENÚ, PRODUCTOS Y ESCANDALLO (RESTAURANTES)');
            $sheet3->getStyle('A1')->getFont()->setSize(16)->setBold(true)->getColor()->setRGB('0F172A');

            $sheet3->setCellValue('A2', 'Lea atentamente estas instrucciones antes de diligenciar o importar su archivo a PuntoStock POS SaaS.');
            $sheet3->getStyle('A2')->getFont()->setSize(11)->setItalic(true)->getColor()->setRGB('475569');

            $headers3 = [
                'A4' => 'Sección / Concepto',
                'B4' => 'Descripción y Reglas de Negocio',
                'C4' => 'Ejemplo / Formato Recomendado',
            ];
            foreach ($headers3 as $cell => $val) {
                $sheet3->setCellValue($cell, $val);
            }

            $instructionsData = [
                ['1. Modalidades de Producto', 'Carta: Preparaciones de cocina sin stock directo. Mercancía: Bebidas y snacks con control de existencias en mostrador. Insumo / Materia Prima: Ingredientes base (carnes, quesos, verduras) que componen recetas y descuentan stock al vender.', 'Carta, Mercancía o Insumo / Materia Prima'],
                ['2. Unidad de Medida Base (Insumos)', 'Columna E: Define cómo se controla el insumo en inventario y recetas. Opciones: Gramos (g), Mililitros (ml) o Unidad (und). Para Mercancía y Carta se fija automáticamente en Unidad.', 'Gramos (g), Mililitros (ml) o Unidad (und)'],
                ['3. Presentación del Costo y Compra (Insumos)', 'Columnas F y G: Permite indicar a qué cantidad corresponde el Precio de Compra ingresado en Columna G. Por ejemplo, carne a $16.000 la libra calcula automáticamente $32/gramo. Opciones: Por Libra (500g), Por Kilo (1.000g), Por Litro (1.000ml), Por Medio Litro (500ml), Por Gramo (1g), Por Mililitro (1ml), Por Unidad (1 und) o Por Stock Inicial.', 'Por Libra (500g), Por Kilo (1.000g), etc.'],
                ['4. Existencias y Código SKU', 'Columnas H e I indican existencias iniciales y mínimas. Columna J permite asignar un SKU propio o dejarlo vacío para que PuntoStock autogenere consecutivos limpios (MNU-, ART-, INS-).', 'Dejar Columna J vacía para SKU automático'],
                ['5. Hoja Recetas_Escandallo', 'Permite vincular automáticamente los ingredientes a cada plato. Indique el nombre o SKU exacto del plato en Columna A y el insumo en Columna B con su porción en Columna C. Si un plato lleva varios ingredientes, use una fila por cada ingrediente repitiendo el nombre del plato.', 'Hamburguesa Especial | Carne Molida | 150'],
                ['6. Descuento Automático de Stock', 'Al cobrar una comanda con un plato de Carta, el sistema deduce del inventario las cantidades de cada insumo según la receta configurada. Si un insumo no tiene suficiente stock, la comanda se cobra con advertencia sin bloquear la venta.', 'Deducción BOM en tiempo real'],
                ['7. Integridad y Restricciones', 'Un plato de Carta NO puede ser ingrediente de otro plato en esta versión. Si se repite el mismo insumo para un plato, el importador suma automáticamente sus cantidades. Los nombres o SKUs deben coincidir con la Hoja 1.', 'Solo Insumos o Mercancías como ingredientes'],
                ['8. Reglas de Formato', 'No altere los títulos ni elimine las filas de encabezado (Fila 4). Los precios y cantidades deben ser números limpios sin símbolos ($) ni comas confusas.', '28000 (Correcto) / $ 28.000 (Aceptado)'],
            ];

            $instRow = 5;
            foreach ($instructionsData as $item) {
                $sheet3->setCellValue("A{$instRow}", $item[0]);
                $sheet3->setCellValue("B{$instRow}", $item[1]);
                $sheet3->setCellValue("C{$instRow}", $item[2]);
                $instRow++;
            }

            $sheet3->getStyle('A4:C4')->applyFromArray($headerStyleBlue);
            $sheet3->getStyle("A4:C" . ($instRow - 1))->applyFromArray($borderStyle);
            $sheet3->getRowDimension(1)->setRowHeight(26.0);
            $sheet3->getRowDimension(4)->setRowHeight(36.0);
            $sheet3->freezePane('A4');

            $sheet3Widths = [
                'A' => 41.2,
                'B' => 120.0,
                'C' => 51.8,
            ];
            foreach ($sheet3Widths as $col => $w) {
                $sheet3->getColumnDimension($col)->setWidth($w);
            }

            $spreadsheet->setActiveSheetIndex(0);
        } else {
            // ==========================================
            // HOJA 1: Inventario_Retail
            // ==========================================
            $sheet1 = $spreadsheet->getActiveSheet();
            $sheet1->setTitle('Inventario_Retail');

            $sheet1->setCellValue('A1', 'PUNTOSTOCK — PLANTILLA OFICIAL DE PRODUCTOS E INVENTARIO (COMERCIO RETAIL)');
            $sheet1->mergeCells('A1:L1');
            $sheet1->getStyle('A1')->getFont()->setSize(16)->setBold(true)->getColor()->setRGB('0F172A');
            $sheet1->getStyle('A1')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

            $sheet1->setCellValue('A2', 'Diligencie sus productos desde la fila 5. Para tallas en 1 sola fila escriba Talla:Cantidad separado por comas en Columna C (ej. S:20, M:20, L:30) y deje Stock Inicial vacío.');
            $sheet1->mergeCells('A2:L2');
            $sheet1->getStyle('A2')->getFont()->setSize(11)->setItalic(true)->getColor()->setRGB('475569');
            $sheet1->getStyle('A2')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

            $headers = [
                'A4' => 'Nombre del Producto *',
                'B4' => 'Categoría *',
                'C4' => 'Talla / Variante',
                'D4' => 'Precio de Compra / Costo',
                'E4' => 'Precio de Venta (Al Detal) *',
                'F4' => 'Precio al por Mayor',
                'G4' => 'Cant. Mínima Mayorista',
                'H4' => 'Tarifa IVA (%)',
                'I4' => 'Stock Inicial *',
                'J4' => 'Stock Mínimo',
                'K4' => 'Código / SKU',
                'L4' => 'Descripción / Notas',
            ];
            foreach ($headers as $cell => $val) {
                $sheet1->setCellValue($cell, $val);
            }

            // Fila 5: Producto simple sin tallas
            $sheet1->setCellValue('A5', 'Proteína Whey Gold 2lb');
            $sheet1->setCellValue('B5', 'Suplementos');
            $sheet1->setCellValue('C5', null);
            $sheet1->setCellValue('D5', 85000);
            $sheet1->setCellValue('E5', 130000);
            $sheet1->setCellValue('F5', 115000);
            $sheet1->setCellValue('G5', 6);
            $sheet1->setCellValue('H5', '19% (General)');
            $sheet1->setCellValue('I5', 15);
            $sheet1->setCellValue('J5', 3);
            $sheet1->setCellValue('K5', 'SUP-001');
            $sheet1->setCellValue('L5', 'Sabor Vainilla presentación tarro');

            // Fila 6: Producto de ropa con carga compacta en 1 sola fila y SKU compartido (referencia DIAN)
            $sheet1->setCellValue('A6', 'Camisa Oxford Manga Larga');
            $sheet1->setCellValue('B6', 'Camisas');
            $sheet1->setCellValue('C6', 'M:10, L:8, XL:5');
            $sheet1->setCellValue('D6', 42000);
            $sheet1->setCellValue('E6', 89000);
            $sheet1->setCellValue('F6', 75000);
            $sheet1->setCellValue('G6', 6);
            $sheet1->setCellValue('H6', '19% (General)');
            $sheet1->setCellValue('I6', null);
            $sheet1->setCellValue('J6', 3);
            $sheet1->setCellValue('K6', 'CAM-OXF-001');
            $sheet1->setCellValue('L6', 'Algodón peinado manga larga');

            // Fila 7: Calzado con tallas numéricas en carga compacta y SKU compartido
            $sheet1->setCellValue('A7', 'Tenis Urbanos Classic');
            $sheet1->setCellValue('B7', 'Calzado');
            $sheet1->setCellValue('C7', '38:10, 39:15, 40:12, 41:8');
            $sheet1->setCellValue('D7', 65000);
            $sheet1->setCellValue('E7', 125000);
            $sheet1->setCellValue('F7', 105000);
            $sheet1->setCellValue('G7', 6);
            $sheet1->setCellValue('H7', '19% (General)');
            $sheet1->setCellValue('I7', null);
            $sheet1->setCellValue('J7', 2);
            $sheet1->setCellValue('K7', 'TEN-URB-001');
            $sheet1->setCellValue('L7', 'Suela antideslizante');

            $ivaVal = new DataValidation();
            $ivaVal->setType(DataValidation::TYPE_LIST);
            $ivaVal->setErrorStyle(DataValidation::STYLE_INFORMATION);
            $ivaVal->setAllowBlank(true);
            $ivaVal->setShowDropDown(true);
            $ivaVal->setShowErrorMessage(true);
            $ivaVal->setShowInputMessage(true);
            $ivaVal->setErrorTitle('Tarifa IVA no válida');
            $ivaVal->setError('Seleccione: Heredar del negocio, 19% (General), 5% (Reducido) o 0% (Exento)');
            $ivaVal->setPromptTitle('Tarifa de IVA (%)');
            $ivaVal->setPrompt('Opcional: elija 19%, 5%, 0% o deje vacío para heredar la tarifa configurada en Mi Negocio.');
            $ivaVal->setFormula1('"Heredar del negocio,19% (General),5% (Reducido),0% (Exento)"');
            $sheet1->setDataValidation('H5:H500', $ivaVal);

            $sheet1->getStyle('A4:L4')->applyFromArray($headerStyleNavy);
            $sheet1->getStyle('A4:L7')->applyFromArray($borderStyle);
            $sheet1->getStyle('C5:C1000')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $sheet1->getStyle('D5:F500')->getNumberFormat()->setFormatCode('#,##0');
            $sheet1->getStyle('G5:G500')->getNumberFormat()->setFormatCode('#,##0');
            $sheet1->getStyle('I5:J500')->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet1->getStyle('K5:K1000')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $sheet1->getRowDimension(1)->setRowHeight(26.0);
            $sheet1->getRowDimension(2)->setRowHeight(22.0);
            $sheet1->getRowDimension(4)->setRowHeight(36.0);
            $sheet1->freezePane('A5');

            $retailWidths = [
                'A' => 41.7,
                'B' => 18.0,
                'C' => 30.0,
                'D' => 26.0,
                'E' => 28.0,
                'F' => 22.0,
                'G' => 24.5,
                'H' => 22.0,
                'I' => 18.7,
                'J' => 16.0,
                'K' => 18.0,
                'L' => 40.0,
            ];
            foreach ($retailWidths as $col => $w) {
                $sheet1->getColumnDimension($col)->setWidth($w);
            }

            // ==========================================
            // HOJA 2: Instrucciones_Retail
            // ==========================================
            $sheet2 = $spreadsheet->createSheet();
            $sheet2->setTitle('Instrucciones_Retail');

            $sheet2->setCellValue('A1', 'INSTRUCCIONES DE LLENADO — COMERCIO RETAIL');
            $sheet2->getStyle('A1')->getFont()->setSize(16)->setBold(true)->getColor()->setRGB('0F172A');

            $sheet2->setCellValue('A3', '1. Campos base: Nombre (Columna A), Categoría (Columna B) y Precio de Venta Al Detal (Columna E) son obligatorios. Para productos simples sin tallas, indique Stock Inicial en la Columna I y deje la Columna C vacía.');
            $sheet2->setCellValue('A4', '2. Modo rápido — Tallas en 1 sola fila (Columna C): Escriba pares Talla:Cantidad separados por coma o punto y coma (ej. "M:10, L:8, XL:5" o "38:10, 39:15, 40:12") y deje Stock Inicial (Columna I) vacío. La Columna C ya viene en formato Texto (@) para que Excel no convierta "39:20" en hora; si usas una hoja antigua y Excel lo formatea como hora ("39:20:00"), PuntoStock lo recuperará automáticamente.');
            $sheet2->setCellValue('A5', '3. Modo fila individual (Columna C): También puedes cargar 1 fila por cada talla escribiendo solo la talla en Columna C (ej. "M") y su stock en Columna I, repitiendo Nombre y Categoría. En ambos modos todas las tallas comparten automáticamente el mismo Código / SKU del producto padre (ideal para trazabilidad DIAN).');
            $sheet2->setCellValue('A6', '4. Nota de precios (Columnas D, E, F, G): Ingrese Precio de Compra / Costo (D), Precio de Venta Al Detal (E) y opcionalmente Precio al por Mayor (F, menor o igual a E) con Cant. Mínima Mayorista (G, mínimo 2 unidades). Estos precios aplican al producto padre para todas sus tallas.');
            $sheet2->setCellValue('A7', '5. IVA, Stock Mínimo y SKU (Columnas H, J, K): Columna H selecciona tarifa de IVA (19%, 5%, 0% o Heredar del negocio). Columna J indica el stock mínimo de alerta por talla. Si deja Código / SKU (K) vacío, PuntoStock generará un único código compartido para el producto y sus tallas.');
            $sheet2->setCellValue('A8', '6. Columna L (Descripción / Notas - Opcional) y formato: Todos los precios y existencias deben ser números enteros o decimales limpios sin símbolos especiales.');

            $sheet2->getRowDimension(1)->setRowHeight(24.6);
            $sheet2->freezePane('A4');
            $sheet2->getColumnDimension('A')->setWidth(45.0);
            $sheet2->getColumnDimension('B')->setWidth(80.0);
            $spreadsheet->setActiveSheetIndex(0);
        }

        $writer = new XlsxWriter($spreadsheet);
        $writer->save($destPath);
    }

    /**
     * Traduce una excepción de BD inesperada en una advertencia legible a nivel de fila sin arrojar 500.
     */
    protected function formatImportRowExceptionMessage(int $visualRowNumber, string $productName, \Throwable $exception): string
    {
        if ($exception instanceof QueryException && (
            str_contains($exception->getMessage(), '1062')
            || str_contains((string) $exception->getCode(), '23000')
        )) {
            return "Fila {$visualRowNumber}: El SKU o la talla de '{$productName}' entra en conflicto con otro registro existente del catálogo.";
        }

        return "Fila {$visualRowNumber}: No se pudo procesar el producto '{$productName}' por un valor o restricción no válida.";
    }
}

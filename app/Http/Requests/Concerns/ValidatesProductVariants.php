<?php

namespace App\Http\Requests\Concerns;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Validation\Validator;

trait ValidatesProductVariants
{
    /**
     * Normaliza el arreglo de variantes enviadas desde formulario o API.
     *
     * @param  array<int, mixed>  $rawVariants
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeVariantsInput(array $rawVariants): array
    {
        $normalized = [];

        foreach (array_values($rawVariants) as $variant) {
            if (! is_array($variant)) {
                continue;
            }

            $sizeLabel = trim((string) ($variant['size_label'] ?? ''));
            $sku = isset($variant['sku']) ? trim((string) $variant['sku']) : null;
            if ($sku === '') {
                $sku = null;
            }

            $rawStock = $variant['stock'] ?? '0';
            if (is_string($rawStock)) {
                $rawStock = trim(str_replace(',', '.', $rawStock));
            }
            if ($rawStock === '' || $rawStock === null) {
                $rawStock = '0';
            }

            $rawMinStock = $variant['min_stock'] ?? '0';
            if (is_string($rawMinStock)) {
                $rawMinStock = trim(str_replace(',', '.', $rawMinStock));
            }
            if ($rawMinStock === '' || $rawMinStock === null) {
                $rawMinStock = '0';
            }

            $normalized[] = [
                'id' => ! empty($variant['id']) ? (int) $variant['id'] : null,
                'size_label' => $sizeLabel,
                'sku' => $sku,
                'stock' => $rawStock,
                'min_stock' => $rawMinStock,
                'is_active' => array_key_exists('is_active', $variant)
                    ? filter_var($variant['is_active'], FILTER_VALIDATE_BOOLEAN)
                    : true,
            ];
        }

        return $normalized;
    }

    /**
     * Valida unicidad cruzada de SKUs (products <-> product_variants), tallas sin duplicados
     * y consistencia histórica al editar variantes.
     */
    protected function validateProductVariantsAndCrossSkus(
        Validator $validator,
        int $tenantId,
        bool $hasVariants,
        ?Product $currentProduct = null
    ): void {
        $parentSku = trim((string) ($this->input('sku') ?? ''));

        if ($parentSku !== '') {
            $parentCollidesWithVariant = ProductVariant::withoutGlobalScopes()
                ->where('business_id', $tenantId)
                ->where('sku', $parentSku)
                ->exists();

            if ($parentCollidesWithVariant) {
                $validator->errors()->add('sku', "El código SKU '{$parentSku}' ya está asignado a una talla/variante en este negocio.");
            }
        }

        if ($currentProduct && $currentProduct->has_variants && ! $hasVariants && $currentProduct->hasVariantHistory()) {
            $validator->errors()->add(
                'has_variants',
                'No es posible desactivar el manejo de tallas porque este producto ya tiene ventas, compras, cotizaciones o movimientos registrados en sus variantes.'
            );
        }

        if (! $hasVariants) {
            return;
        }

        $variants = $this->input('variants', []);
        if (! is_array($variants) || count($variants) === 0) {
            $validator->errors()->add('variants', 'Debe agregar al menos una talla/variante activa.');
            return;
        }

        $activeCount = 0;
        $seenSizes = [];
        $seenSkus = [];

        foreach ($variants as $index => $variant) {
            $variantId = ! empty($variant['id']) ? (int) $variant['id'] : null;
            $sizeLabel = trim((string) ($variant['size_label'] ?? ''));
            $variantSku = trim((string) ($variant['sku'] ?? ''));
            $isActive = array_key_exists('is_active', $variant)
                ? filter_var($variant['is_active'], FILTER_VALIDATE_BOOLEAN)
                : true;

            if ($isActive) {
                $activeCount++;
            }

            if ($currentProduct && $variantId !== null) {
                $belongs = ProductVariant::withoutGlobalScopes()
                    ->where('business_id', $tenantId)
                    ->where('product_id', $currentProduct->id)
                    ->where('id', $variantId)
                    ->exists();

                if (! $belongs) {
                    $validator->errors()->add("variants.{$index}.id", 'La variante seleccionada no pertenece a este producto.');
                }
            }

            if ($sizeLabel !== '') {
                $sizeKey = mb_strtolower($sizeLabel);
                if (isset($seenSizes[$sizeKey])) {
                    $validator->errors()->add("variants.{$index}.size_label", "La talla '{$sizeLabel}' está repetida dentro del producto.");
                }
                $seenSizes[$sizeKey] = true;
            }

            if ($variantSku !== '') {
                $skuKey = mb_strtoupper($variantSku);

                if ($parentSku !== '' && $skuKey === mb_strtoupper($parentSku)) {
                    $validator->errors()->add("variants.{$index}.sku", "El SKU de la talla '{$variantSku}' no puede coincidir con el SKU del producto padre.");
                }

                if (isset($seenSkus[$skuKey])) {
                    $validator->errors()->add("variants.{$index}.sku", "El código SKU '{$variantSku}' está repetido entre las tallas.");
                }
                $seenSkus[$skuKey] = true;

                $existsInProducts = Product::withoutGlobalScopes()
                    ->where('business_id', $tenantId)
                    ->where('sku', $variantSku)
                    ->exists();

                if ($existsInProducts) {
                    $validator->errors()->add("variants.{$index}.sku", "El SKU '{$variantSku}' ya pertenece a otro producto del catálogo.");
                }

                $variantQuery = ProductVariant::withoutGlobalScopes()
                    ->where('business_id', $tenantId)
                    ->where('sku', $variantSku);

                if ($variantId !== null) {
                    $variantQuery->where('id', '!=', $variantId);
                } elseif ($currentProduct && $sizeLabel !== '') {
                    // Si reactiva o reemplaza la misma talla sin enviar id, ignorar esa misma fila de talla
                    $matchingExisting = ProductVariant::withoutGlobalScopes()
                        ->where('business_id', $tenantId)
                        ->where('product_id', $currentProduct->id)
                        ->whereRaw('LOWER(size_label) = ?', [mb_strtolower($sizeLabel)])
                        ->value('id');
                    if ($matchingExisting) {
                        $variantQuery->where('id', '!=', $matchingExisting);
                    }
                }

                if ($variantQuery->exists()) {
                    $validator->errors()->add("variants.{$index}.sku", "El código SKU '{$variantSku}' ya está asignado a otra talla/variante.");
                }
            }
        }

        if ($activeCount === 0) {
            $validator->errors()->add('variants', 'Debe mantener al menos una talla/variante activa.');
        }
    }

    /**
     * Normaliza un product_variant_id recibido en ítems de venta, cotización, devolución o compra.
     */
    protected function normalizeLineItemVariantId(mixed $raw): mixed
    {
        if ($raw === '' || $raw === null || $raw === 'null') {
            return null;
        }

        return is_numeric($raw) ? (int) $raw : $raw;
    }

    /**
     * Carga en memoria las variantes referenciadas en un arreglo de ítems, acotadas al negocio.
     *
     * @param  array<int, mixed>  $items
     * @return \Illuminate\Support\Collection<int, ProductVariant>
     */
    protected function loadLineItemVariantsMap(array $items, int $businessId): \Illuminate\Support\Collection
    {
        $variantIds = collect($items)
            ->pluck('product_variant_id')
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($variantIds->isEmpty()) {
            return collect();
        }

        return ProductVariant::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->whereIn('id', $variantIds)
            ->get()
            ->keyBy('id');
    }

    /**
     * Valida la presencia, pertenencia y vigencia de una variante según has_variants del producto padre.
     */
    protected function validateLineItemVariant(
        Validator $validator,
        string $errorKey,
        ?Product $product,
        mixed $variantId,
        \Illuminate\Support\Collection $variantsMap,
        int $businessId,
        bool $isRestaurant
    ): void {
        if (! $product) {
            return;
        }

        $hasVariantId = $variantId !== null && $variantId !== '';

        if ($product->has_variants) {
            if ($isRestaurant || ! $product->isStandard()) {
                $validator->errors()->add($errorKey, "El producto '{$product->name}' no admite tallas o variantes en este negocio.");
                return;
            }

            if (! $hasVariantId || ! is_numeric($variantId) || (int) $variantId <= 0) {
                $validator->errors()->add($errorKey, "Debes seleccionar una talla o variante para '{$product->name}'.");
                return;
            }

            $variant = $variantsMap->get((int) $variantId);
            if (
                ! $variant
                || (int) $variant->product_id !== (int) $product->id
                || (int) $variant->business_id !== $businessId
                || ! $variant->is_active
            ) {
                $validator->errors()->add($errorKey, "La talla o variante seleccionada para '{$product->name}' no es válida o está inactiva.");
            }

            return;
        }

        if ($hasVariantId) {
            $validator->errors()->add($errorKey, "El producto '{$product->name}' no maneja tallas ni variantes.");
        }
    }
}

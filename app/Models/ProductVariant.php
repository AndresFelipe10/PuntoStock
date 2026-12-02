<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class ProductVariant extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'product_variants';

    protected $fillable = [
        'business_id',
        'product_id',
        'size_label',
        'sku',
        'stock',
        'min_stock',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'stock' => 'decimal:3',
            'min_stock' => 'decimal:3',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'product_variant_id');
    }

    public function saleDetails(): HasMany
    {
        return $this->hasMany(SaleDetail::class, 'product_variant_id');
    }

    public function quotationItems(): HasMany
    {
        return $this->hasMany(QuotationItem::class, 'product_variant_id');
    }

    public function saleReturnItems(): HasMany
    {
        return $this->hasMany(SaleReturnItem::class, 'product_variant_id');
    }

    public function saleReturnExchangeItems(): HasMany
    {
        return $this->hasMany(SaleReturnExchangeItem::class, 'product_variant_id');
    }

    public function purchaseItems(): HasMany
    {
        return $this->hasMany(PurchaseItem::class, 'product_variant_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function getFormattedStockAttribute(): string
    {
        return Product::formatQuantityValue($this->stock);
    }

    public function hasTransactionalHistory(): bool
    {
        return $this->inventoryMovements()->exists()
            || $this->saleDetails()->exists()
            || $this->quotationItems()->exists()
            || $this->saleReturnItems()->exists()
            || $this->saleReturnExchangeItems()->exists()
            || $this->purchaseItems()->exists();
    }

    /**
     * Resuelve el SKU efectivo de una talla: respeta un código personalizado si fue digitado,
     * o hereda exactamente el mismo SKU del producto padre (talla sin código propio).
     */
    public static function resolveSkuForVariant(?string $requestedSku, string $parentSku): string
    {
        $cleanVariantSku = trim((string) ($requestedSku ?? ''));
        if ($cleanVariantSku !== '') {
            return $cleanVariantSku;
        }

        return trim($parentSku);
    }

    /**
     * Genera un SKU único en mayúsculas {PARENT_SKU}-{SLUG_SIZE} para la variante,
     * validando unicidad cruzada frente a products.sku, product_variants.sku y $reservedSkus.
     *
     * @param  array<int, string>  $reservedSkus
     */
    public static function generateUniqueSku(
        int $businessId,
        string $parentSku,
        string $sizeLabel,
        array $reservedSkus = []
    ): string {
        $parentClean = strtr(trim($parentSku), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N',
        ]);
        $parentClean = preg_replace('/[^A-Z0-9-]+/', '', strtoupper($parentClean)) ?? '';
        $parentClean = trim($parentClean, '-');
        if ($parentClean === '') {
            $parentClean = 'ART';
        }

        $sizeClean = strtr(trim($sizeLabel), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N',
        ]);
        $sizeClean = preg_replace('/[^A-Z0-9-]+/', '-', strtoupper($sizeClean)) ?? '';
        $sizeClean = preg_replace('/-+/', '-', trim($sizeClean, '-')) ?? '';
        if ($sizeClean === '') {
            $sizeClean = 'U';
        }
        if (strlen($sizeClean) > 16) {
            $sizeClean = substr($sizeClean, 0, 16);
        }

        $maxBaseParentLen = max(4, 52 - strlen($sizeClean));
        if (strlen($parentClean) > $maxBaseParentLen) {
            $parentClean = substr($parentClean, 0, $maxBaseParentLen);
        }

        $baseCandidate = "{$parentClean}-{$sizeClean}";
        $reservedUpper = array_map(fn ($s) => mb_strtoupper(trim((string) $s)), $reservedSkus);

        $suffix = 0;
        do {
            $candidate = $suffix === 0 ? $baseCandidate : "{$baseCandidate}-{$suffix}";
            if (strlen($candidate) > 60) {
                $candidate = substr($candidate, 0, 60);
            }

            $inReserved = in_array(mb_strtoupper($candidate), $reservedUpper, true);

            $inProducts = false;
            $inVariants = false;

            if (! $inReserved) {
                $prodQuery = Product::withoutGlobalScopes()
                    ->where('business_id', $businessId)
                    ->where('sku', $candidate);
                $varQuery = static::withoutGlobalScopes()
                    ->where('business_id', $businessId)
                    ->where('sku', $candidate);

                if (DB::transactionLevel() > 0 && DB::getDriverName() !== 'sqlite') {
                    $prodQuery->lockForUpdate();
                    $varQuery->lockForUpdate();
                }

                $inProducts = $prodQuery->exists();
                $inVariants = $varQuery->exists();
            }

            if (! $inReserved && ! $inProducts && ! $inVariants) {
                return $candidate;
            }

            $suffix = $suffix === 0 ? 2 : $suffix + 1;
        } while ($suffix < 5000);

        return substr($baseCandidate, 0, 48) . '-' . strtoupper(substr(uniqid(), -6));
    }

    /**
     * Carga productos y variantes de un lote de ítems en orden determinista (ID ascendente)
     * para prevenir deadlocks: siempre products antes de product_variants.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array{0: \Illuminate\Support\Collection<int, Product>, 1: \Illuminate\Support\Collection<int, ProductVariant>}
     */
    public static function loadTransactionMaps(array $lines, int $businessId, bool $lockForUpdate = true): array
    {
        $productIds = collect($lines)
            ->pluck('product_id')
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();

        $productsMap = collect();
        if ($productIds->isNotEmpty()) {
            $productsQuery = Product::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->whereIn('id', $productIds)
                ->orderBy('id');

            if ($lockForUpdate) {
                $productsQuery->lockForUpdate();
            }

            $productsMap = $productsQuery->get()->keyBy('id');
        }

        $variantIds = collect($lines)
            ->pluck('product_variant_id')
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();

        $variantsMap = collect();
        if ($variantIds->isNotEmpty()) {
            $variantsQuery = static::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->whereIn('id', $variantIds)
                ->orderBy('id');

            if ($lockForUpdate) {
                $variantsQuery->lockForUpdate();
            }

            $variantsMap = $variantsQuery->get()->keyBy('id');
        }

        return [$productsMap, $variantsMap];
    }

    /**
     * Resuelve y valida una variante activa para una línea de operación comercial.
     *
     * @throws \InvalidArgumentException
     */
    public static function resolveActiveForLineItem(
        Product $product,
        mixed $rawVariantId,
        int $businessId,
        bool $allowVariants,
        \Illuminate\Support\Collection $variantsMap
    ): ?self {
        $hasVariantId = $rawVariantId !== null && $rawVariantId !== '';

        if ($product->has_variants) {
            if (! $allowVariants || ! $product->isStandard()) {
                throw new \InvalidArgumentException("El producto '{$product->name}' no admite tallas o variantes en este negocio.");
            }

            if (! $hasVariantId || ! is_numeric($rawVariantId) || (int) $rawVariantId <= 0) {
                throw new \InvalidArgumentException("Debes seleccionar una talla/variante para '{$product->name}'.");
            }

            $variant = $variantsMap->get((int) $rawVariantId);
            if (
                ! $variant
                || (int) $variant->product_id !== (int) $product->id
                || (int) $variant->business_id !== $businessId
                || ! $variant->is_active
            ) {
                throw new \InvalidArgumentException("La talla o variante seleccionada para '{$product->name}' no es válida o está inactiva.");
            }

            return $variant;
        }

        if ($hasVariantId) {
            throw new \InvalidArgumentException("El producto '{$product->name}' no maneja tallas ni variantes.");
        }

        return null;
    }
}

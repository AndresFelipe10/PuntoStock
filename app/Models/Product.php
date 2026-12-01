<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\RestaurantOrderItem;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'products';

    protected $fillable = [
        'category_id',
        'product_type',
        'base_unit',
        'name',
        'description',
        'sku',
        'cost',
        'cost_price',
        'cost_per_unit',
        'cost_reference_qty',
        'cost_reference_label',
        'purchase_price',
        'price',
        'sale_price',
        'wholesale_price',
        'wholesale_min_qty',
        'tax_rate',
        'stock',
        'initial_stock',
        'min_stock',
        'is_active',
        'has_variants',
    ];

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'cost_per_unit' => 'float',
            'cost_reference_qty' => 'float',
            'sale_price' => 'decimal:2',
            'wholesale_price' => 'decimal:2',
            'wholesale_min_qty' => 'decimal:3',
            'tax_rate' => 'float',
            'stock' => 'float',
            'initial_stock' => 'float',
            'min_stock' => 'float',
            'is_active' => 'boolean',
            'has_variants' => 'boolean',
        ];
    }

    public function getPurchasePriceAttribute(): ?float
    {
        return $this->cost_price !== null ? (float) $this->cost_price : null;
    }

    public function setPurchasePriceAttribute($value): void
    {
        $this->attributes['cost_price'] = $value;
    }

    public function getCostAttribute(): ?float
    {
        return $this->cost_price !== null ? (float) $this->cost_price : null;
    }

    public function setCostAttribute($value): void
    {
        $this->attributes['cost_price'] = $value;
    }

    public function getPriceAttribute(): ?float
    {
        return $this->sale_price !== null ? (float) $this->sale_price : null;
    }

    public function setPriceAttribute($value): void
    {
        $this->attributes['sale_price'] = $value;
    }

    public function isDish(): bool
    {
        return $this->product_type === 'dish';
    }

    public function isRawMaterial(): bool
    {
        return $this->product_type === 'raw_material';
    }

    public function isStandard(): bool
    {
        return $this->product_type === 'standard' || empty($this->product_type);
    }

    public function hasWholesalePrice(): bool
    {
        return $this->wholesale_price !== null && (float) $this->wholesale_price > 0;
    }

    /**
     * Resuelve autoritativamente el precio unitario según la tarifa solicitada ('retail' | 'wholesale').
     *
     * @throws \InvalidArgumentException
     */
    public function resolveUnitPrice(string $priceType = 'retail'): float
    {
        $normalized = strtolower(trim($priceType)) ?: 'retail';

        if ($normalized === 'wholesale') {
            if (! $this->isStandard() || ! $this->hasWholesalePrice()) {
                throw new \InvalidArgumentException("El producto {$this->name} no tiene configurado un precio al por mayor.");
            }

            return (float) $this->wholesale_price;
        }

        if ($normalized === 'retail') {
            return (float) $this->sale_price;
        }

        throw new \InvalidArgumentException("La tarifa '{$priceType}' no es válida.");
    }

    /**
     * Resuelve la tarifa efectiva de IVA (0, 5 o 19) según la configuración fiscal del negocio.
     */
    public function effectiveTaxRate(?Business $business = null): float
    {
        if ($business === null) {
            $business = $this->relationLoaded('business') ? $this->business : null;
            if ($business === null) {
                $tenant = app(\App\Services\Tenant\TenantManager::class)->get();
                if ($tenant && (int) $tenant->id === (int) $this->business_id) {
                    $business = $tenant;
                } elseif ($this->business_id) {
                    $business = Business::find($this->business_id);
                }
            }
        }

        if (! $business || ! $business->isVatResponsible()) {
            return 0.0;
        }

        return (float) ($this->tax_rate ?? $business->default_tax_rate ?? 19.0);
    }

    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            if ($product->isRawMaterial()) {
                if (in_array($product->base_unit, ['gram', 'milliliter'])) {
                    if (($product->cost_reference_qty === null || (float) $product->cost_reference_qty <= 1) && (float) ($product->initial_stock ?? 0) > 1) {
                        $product->cost_reference_qty = (float) $product->initial_stock;
                    }
                }
                if ($product->cost_per_unit === null || (float) $product->cost_per_unit <= 0) {
                    $refQty = (float) ($product->cost_reference_qty ?? 1);
                    $cost = (float) ($product->cost_price ?? 0);
                    if ($refQty > 0 && $cost > 0) {
                        $product->cost_per_unit = round($cost / $refQty, 6);
                    }
                }
            }
        });
    }

    /**
     * Calcula el costo real por unidad base (ej. por gramo, mililitro o unidad).
     * Si cuenta con cost_per_unit o presentación de referencia (cost_reference_qty),
     * devuelve el costo inmutable por unidad base, desacoplado del stock actual.
     */
    public function getBaseUnitCost(): float
    {
        if ($this->cost_per_unit !== null && (float) $this->cost_per_unit > 0) {
            return (float) $this->cost_per_unit;
        }

        $cost = (float) ($this->cost_price ?? 0);
        if ($cost <= 0) {
            return 0.0;
        }

        if (in_array($this->base_unit, ['gram', 'milliliter'])) {
            if ($this->cost_reference_qty !== null && (float) $this->cost_reference_qty > 1) {
                return round($cost / (float) $this->cost_reference_qty, 6);
            }
            $baseStock = (float) ($this->initial_stock ?? 0);
            if ($baseStock > 0) {
                return round($cost / $baseStock, 6);
            }
            if ($this->cost_reference_qty !== null && (float) $this->cost_reference_qty > 0) {
                return round($cost / (float) $this->cost_reference_qty, 6);
            }
        } elseif ($this->cost_reference_qty !== null && (float) $this->cost_reference_qty > 0) {
            return round($cost / (float) $this->cost_reference_qty, 6);
        }

        return $cost;
    }

    public function getUnitCostForRecipeAttribute(): float
    {
        return $this->getBaseUnitCost();
    }

    /**
     * Stock neto disponible considerando órdenes de restaurante abiertas en curso.
     */
    public function getAvailableStockAttribute(): float
    {
        if (array_key_exists('available_stock', $this->attributes)) {
            return (float) $this->attributes['available_stock'];
        }

        if (! $this->isStandard()) {
            return (float) ($this->stock ?? 0);
        }

        $businessId = $this->business_id ?? session('current_business_id') ?? auth()->user()?->business_id;
        if (! $businessId) {
            return (float) ($this->stock ?? 0);
        }

        $committed = (float) RestaurantOrderItem::where('product_id', $this->id)
            ->where('status', '!=', 'cancelled')
            ->where('payment_status', 'pending')
            ->where('stock_deducted', false)
            ->whereHas('order', function ($q) use ($businessId) {
                $q->where('business_id', $businessId)
                    ->whereNotIn('status', ['billed', 'closed', 'cancelled'])
                    ->whereNull('sale_id');
            })
            ->sum('quantity');

        $net = max(0, round((float) $this->stock - $committed, 3));
        $this->attributes['available_stock'] = $net;

        return $net;
    }

    public function getFormattedAvailableStockAttribute(): string
    {
        $avail = $this->available_stock;
        return (float) $avail == (int) $avail
            ? (string) (int) $avail
            : rtrim(rtrim(number_format((float) $avail, 3, '.', ''), '0'), '.');
    }

    /**
     * Calcula y adjunta el stock disponible neto (descontando unidades comprometidas
     * en órdenes de restaurante abiertas) en una colección de productos en 1 sola consulta agregada (Sin N+1).
     *
     * @param \Illuminate\Support\Collection|\Illuminate\Database\Eloquent\Collection|array $products
     * @param int|null $businessId
     * @return \Illuminate\Support\Collection
     */
    public static function attachAvailableStock($products, ?int $businessId = null)
    {
        $collection = collect($products);
        if ($collection->isEmpty()) {
            return $collection;
        }

        $businessId = $businessId 
            ?? session('current_business_id') 
            ?? auth()->user()?->business_id 
            ?? $collection->first()?->business_id;

        $standardProducts = $collection->filter(function ($p) {
            return $p instanceof self 
                ? $p->isStandard() 
                : (($p->product_type ?? 'standard') === 'standard' || empty($p->product_type));
        });

        if ($standardProducts->isEmpty() || ! $businessId) {
            foreach ($collection as $p) {
                $stockVal = (float) ($p->stock ?? 0);
                if ($p instanceof self) {
                    $p->attributes['available_stock'] = $stockVal;
                }
                $p->available_stock = $stockVal;
            }
            return $collection;
        }

        $standardIds = $standardProducts->pluck('id')->filter()->unique()->all();

        $committedMap = [];
        if (! empty($standardIds)) {
            $committedMap = RestaurantOrderItem::whereIn('product_id', $standardIds)
                ->where('status', '!=', 'cancelled')
                ->where('payment_status', 'pending')
                ->where('stock_deducted', false)
                ->whereHas('order', function ($q) use ($businessId) {
                    $q->where('business_id', $businessId)
                        ->whereNotIn('status', ['billed', 'closed', 'cancelled'])
                        ->whereNull('sale_id');
                })
                ->selectRaw('product_id, SUM(quantity) as committed_qty')
                ->groupBy('product_id')
                ->pluck('committed_qty', 'product_id')
                ->all();
        }

        foreach ($collection as $p) {
            $isStd = $p instanceof self 
                ? $p->isStandard() 
                : (($p->product_type ?? 'standard') === 'standard' || empty($p->product_type));

            if ($isStd) {
                $committed = (float) ($committedMap[$p->id] ?? 0);
                $net = max(0, round((float) $p->stock - $committed, 3));
                if ($p instanceof self) {
                    $p->attributes['available_stock'] = $net;
                }
                $p->available_stock = $net;
            } else {
                $stockVal = (float) ($p->stock ?? 0);
                if ($p instanceof self) {
                    $p->attributes['available_stock'] = $stockVal;
                }
                $p->available_stock = $stockVal;
            }
        }

        return $collection;
    }

    public function getFormattedStockAttribute(): string
    {
        return static::formatQuantityValue($this->stock);
    }

    /**
     * Retorna la abreviatura canónica de la unidad de medida del producto (g, ml, und.).
     */
    public function unitAbbreviation(): string
    {
        $unit = mb_strtolower(trim((string) ($this->base_unit ?? '')));

        return match ($unit) {
            'gram', 'g', 'gramos', 'gramo' => 'g',
            'milliliter', 'ml', 'mililitros', 'mililitro' => 'ml',
            default => 'und.',
        };
    }

    /**
     * Accessor para abreviatura de unidad.
     */
    public function getUnitAbbreviationAttribute(): string
    {
        return $this->unitAbbreviation();
    }

    /**
     * Formatea una cantidad numérica eliminando decimales .00 sobrantes cuando es entero
     * pero preservando decimales cuando son fraccionarios.
     */
    public static function formatQuantityValue(float|int|string|null $qty): string
    {
        if ($qty === null || $qty === '') {
            return '0';
        }

        $num = (float) $qty;

        if (floor($num) == $num) {
            return (string) (int) $num;
        }

        return rtrim(rtrim(number_format($num, 3, '.', ''), '0'), '.');
    }

    /**
     * Helper de instancia para formatear cantidades.
     */
    public function formatQuantity(float|int|string|null $qty): string
    {
        return static::formatQuantityValue($qty);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function saleDetails(): HasMany
    {
        return $this->hasMany(SaleDetail::class);
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function activeVariants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function quotationItems(): HasMany
    {
        return $this->hasMany(QuotationItem::class, 'product_id');
    }

    public function saleReturnItems(): HasMany
    {
        return $this->hasMany(SaleReturnItem::class, 'product_id');
    }

    public function saleReturnExchangeItems(): HasMany
    {
        return $this->hasMany(SaleReturnExchangeItem::class, 'product_id');
    }

    public function purchaseItems(): HasMany
    {
        return $this->hasMany(PurchaseItem::class, 'product_id');
    }

    public function syncStockFromVariants(): float
    {
        $total = round((float) $this->variants()->sum('stock'), 3);
        $this->update(['stock' => $total]);
        $this->stock = $total;

        return $total;
    }

    public function hasVariantHistory(): bool
    {
        $variantIds = $this->variants()->pluck('id');
        if ($variantIds->isEmpty()) {
            return false;
        }

        return InventoryMovement::withoutGlobalScopes()->whereIn('product_variant_id', $variantIds)->exists()
            || SaleDetail::whereIn('product_variant_id', $variantIds)->exists()
            || QuotationItem::whereIn('product_variant_id', $variantIds)->exists()
            || SaleReturnItem::whereIn('product_variant_id', $variantIds)->exists()
            || SaleReturnExchangeItem::whereIn('product_variant_id', $variantIds)->exists()
            || PurchaseItem::whereIn('product_variant_id', $variantIds)->exists();
    }

    public function recipeItems(): HasMany
    {
        return $this->hasMany(ProductRecipe::class, 'product_id');
    }

    public function ingredients(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_recipes', 'product_id', 'ingredient_id')
            ->withPivot('id', 'quantity', 'unit')
            ->withTimestamps();
    }

    public function hasRecipe(): bool
    {
        return $this->recipeItems()->exists();
    }

    public function calculateRecipeCost(): float
    {
        $items = $this->relationLoaded('recipeItems')
            ? $this->recipeItems
            : $this->recipeItems()->with('ingredient')->get();

        $total = 0.0;
        foreach ($items as $item) {
            $total += $item->calculateSubtotalCost();
        }

        return round($total, 2);
    }

    /**
     * Retorna lista de insumos de receta con stock insuficiente para elaborar la porción base o dada.
     *
     * @return array<int, array{name: string, stock: float, required: float, unit: string}>
     */
    public function getInsufficientRecipeIngredients(float $quantity = 1): array
    {
        if (! $this->hasRecipe()) {
            return [];
        }

        $insufficient = [];
        $recipeItems = $this->relationLoaded('recipeItems')
            ? $this->recipeItems
            : $this->recipeItems()->with('ingredient')->get();

        foreach ($recipeItems as $item) {
            $ingredient = $item->relationLoaded('ingredient') ? $item->ingredient : $item->ingredient()->first();
            if (! $ingredient) {
                continue;
            }

            $needed = round((float) $item->quantity * $quantity, 3);
            $currentStock = (float) ($ingredient->stock ?? 0);

            if ($currentStock < $needed) {
                $unitLabel = match($ingredient->base_unit) {
                    'gram' => 'g',
                    'milliliter' => 'ml',
                    default => 'und',
                };
                $insufficient[] = [
                    'name' => $ingredient->name,
                    'stock' => $currentStock,
                    'required' => $needed,
                    'unit' => $unitLabel,
                ];
            }
        }

        return $insufficient;
    }

    public function syncRecipeItems(array $items): void
    {
        $this->recipeItems()->delete();

        foreach ($items as $item) {
            $ingredientId = (int) ($item['ingredient_id'] ?? 0);
            $quantity = (float) ($item['quantity'] ?? 0);
            $unit = !empty($item['unit']) ? trim((string) $item['unit']) : null;

            if ($ingredientId > 0 && $quantity > 0) {
                // Validación estricta multi-tenant e integridad: solo insumos/mercancías del mismo negocio
                $ingredient = Product::where('id', $ingredientId)
                    ->where('business_id', $this->business_id)
                    ->whereIn('product_type', ['standard', 'raw_material'])
                    ->where('id', '!=', $this->id)
                    ->first();

                if ($ingredient) {
                    ProductRecipe::create([
                        'business_id' => $this->business_id,
                        'product_id' => $this->id,
                        'ingredient_id' => $ingredientId,
                        'quantity' => $quantity,
                        'unit' => $unit ?: ($ingredient->base_unit ?? 'und'),
                    ]);
                }
            }
        }
    }

    /**
     * Genera un SKU único, legible y secuencial aislado por negocio.
     */
    public static function generateUniqueSku(int $businessId, ?string $productType = 'standard'): string
    {
        $prefix = match ($productType) {
            'dish' => 'MNU-',
            'raw_material' => 'INS-',
            default => 'ART-',
        };

        $query = static::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('sku', 'like', "{$prefix}%");

        if (\Illuminate\Support\Facades\DB::transactionLevel() > 0 && \Illuminate\Support\Facades\DB::getDriverName() !== 'sqlite') {
            $query->lockForUpdate();
        }

        $lastSku = $query->orderByRaw('LENGTH(sku) DESC, sku DESC')->value('sku');

        if ($lastSku && preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', $lastSku, $matches)) {
            $candidateNumber = ((int) $matches[1]) + 1;
        } else {
            $count = static::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('sku', 'like', "{$prefix}%")
                ->count();
            $candidateNumber = $count + 1;
        }

        do {
            $candidateSku = sprintf('%s%03d', $prefix, $candidateNumber);
            $existsInProducts = static::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('sku', $candidateSku)
                ->exists();
            $existsInVariants = ProductVariant::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('sku', $candidateSku)
                ->exists();
            $exists = $existsInProducts || $existsInVariants;
            $candidateNumber++;
        } while ($exists);

        return $candidateSku;
    }
}

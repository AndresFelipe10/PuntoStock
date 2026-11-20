<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductRecipe extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'product_recipes';

    protected $fillable = [
        'business_id',
        'product_id',
        'ingredient_id',
        'quantity',
        'unit',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'ingredient_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * Calcula el costo teórico del insumo en la receta multiplicando su porción por el costo unitario base.
     */
    public function calculateSubtotalCost(): float
    {
        $ingredient = $this->relationLoaded('ingredient')
            ? $this->ingredient
            : $this->ingredient()->first();

        if (! $ingredient) {
            return 0.0;
        }

        $unitCost = $ingredient->getBaseUnitCost();

        return round($this->quantity * $unitCost, 2);
    }
}

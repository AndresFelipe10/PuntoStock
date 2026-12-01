<?php

namespace App\Models;

use App\Models\Concerns\HasProductVariant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseItem extends Model
{
    use HasFactory, HasProductVariant;

    protected $table = 'purchase_items';

    protected $fillable = [
        'purchase_id',
        'product_id',
        'product_variant_id',
        'variant_label',
        'product_name',
        'product_sku',
        'base_unit',
        'quantity',
        'unit_cost',
        'tax_rate',
        'base_amount',
        'tax_amount',
        'total_amount',
        'previous_cost_price',
        'new_cost_price',
        'updated_sale_price',
        'updated_wholesale_price',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_cost' => 'float',
            'tax_rate' => 'float',
            'base_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'previous_cost_price' => 'decimal:2',
            'new_cost_price' => 'decimal:2',
            'updated_sale_price' => 'decimal:2',
            'updated_wholesale_price' => 'decimal:2',
        ];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

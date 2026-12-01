<?php

namespace App\Models;

use App\Models\Concerns\HasPriceType;
use App\Models\Concerns\HasProductVariant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleReturnItem extends Model
{
    use HasFactory, HasPriceType, HasProductVariant;

    protected $table = 'sale_return_items';

    protected $fillable = [
        'sale_return_id',
        'sale_detail_id',
        'product_id',
        'product_variant_id',
        'variant_label',
        'quantity',
        'unit_price',
        'price_type',
        'tax_rate',
        'base_amount',
        'tax_amount',
        'total_amount',
        'restock_inventory',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_price' => 'decimal:2',
            'tax_rate' => 'float',
            'base_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'restock_inventory' => 'boolean',
        ];
    }

    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class);
    }

    public function saleDetail(): BelongsTo
    {
        return $this->belongsTo(SaleDetail::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

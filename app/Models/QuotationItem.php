<?php

namespace App\Models;

use App\Models\Concerns\HasPriceType;
use App\Models\Concerns\HasProductVariant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuotationItem extends Model
{
    use HasFactory, HasPriceType, HasProductVariant;

    protected $table = 'quotation_items';

    protected $fillable = [
        'quotation_id',
        'product_id',
        'product_variant_id',
        'variant_label',
        'product_name',
        'product_sku',
        'quantity',
        'unit_price',
        'price_type',
        'subtotal',
        'tax_rate',
        'base_amount',
        'tax_amount',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'tax_rate' => 'float',
            'base_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

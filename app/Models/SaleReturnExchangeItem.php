<?php

namespace App\Models;

use App\Models\Concerns\HasPriceType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleReturnExchangeItem extends Model
{
    use HasFactory, HasPriceType;

    protected $table = 'sale_return_exchange_items';

    protected $fillable = [
        'sale_return_id',
        'product_id',
        'quantity',
        'unit_price',
        'price_type',
        'subtotal',
        'tax_rate',
        'base_amount',
        'tax_amount',
        'total_amount',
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
            'total_amount' => 'decimal:2',
        ];
    }

    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

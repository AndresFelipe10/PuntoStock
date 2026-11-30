<?php

namespace App\Models\Concerns;

trait HasPriceType
{
    public function isWholesale(): bool
    {
        return ($this->price_type ?? 'retail') === 'wholesale';
    }

    public function getPriceTypeLabelAttribute(): string
    {
        return $this->isWholesale() ? 'Por Mayor' : 'Al Detal';
    }
}

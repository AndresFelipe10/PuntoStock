<?php

namespace App\Models\Concerns;

use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasProductVariant
{
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function getDisplayVariantLabelAttribute(): ?string
    {
        $label = $this->variant_label ?? null;
        if ($label !== null && trim((string) $label) !== '') {
            return trim((string) $label);
        }

        return $this->variant?->size_label;
    }
}

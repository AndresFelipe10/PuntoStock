<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quotation extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'quotations';

    protected $fillable = [
        'user_id',
        'customer_id',
        'customer_name',
        'customer_document',
        'customer_phone',
        'quotation_number',
        'quotation_date',
        'valid_until',
        'status',
        'converted_sale_id',
        'subtotal',
        'discount',
        'discount_percentage',
        'tax_base',
        'tax_iva',
        'tax_included',
        'total',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quotation_date' => 'datetime',
            'valid_until' => 'date',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'discount_percentage' => 'decimal:2',
            'tax_base' => 'decimal:2',
            'tax_iva' => 'decimal:2',
            'tax_included' => 'boolean',
            'total' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function convertedSale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'converted_sale_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuotationItem::class);
    }

    public function isExpired(): bool
    {
        if ($this->status !== 'pending' || $this->valid_until === null) {
            return false;
        }

        $today = now('America/Bogota')->startOfDay();
        $validUntil = $this->valid_until->copy()->startOfDay();

        return $validUntil->lt($today);
    }

    public function displayStatus(): string
    {
        if ($this->status === 'converted') {
            return 'converted';
        }

        if ($this->status === 'cancelled') {
            return 'cancelled';
        }

        return $this->isExpired() ? 'expired' : 'pending';
    }

    public function getDisplayCustomerNameAttribute(): string
    {
        if ($this->customer_id) {
            $rel = $this->relationLoaded('customer') ? $this->customer : $this->customer;
            $doc = $rel ? ($rel->document ?? $rel->identification_number) : null;
            if ($rel && $doc !== '222222222222') {
                return filled($this->customer_name) && strtoupper(trim((string) $this->customer_name)) !== 'CONSUMIDOR FINAL'
                    ? $this->customer_name
                    : $rel->name;
            }
        }

        $raw = trim((string) ($this->customer_name ?? ''));

        return $raw !== '' ? $raw : config('sales.default_customer_name', 'CONSUMIDOR FINAL');
    }

    public function getDisplayCustomerDocumentAttribute(): ?string
    {
        if ($this->customer_id) {
            if (filled($this->customer_document) && $this->customer_document !== '222222222222') {
                return $this->customer_document;
            }
            $rel = $this->relationLoaded('customer') ? $this->customer : $this->customer;
            $doc = $rel ? ($rel->document ?? $rel->identification_number) : null;

            return filled($doc) && $doc !== '222222222222' ? $doc : null;
        }

        if (blank($this->customer_document) || $this->customer_document === '222222222222') {
            return $this->customer_document === '222222222222'
                ? config('sales.default_customer_document', '222222222222')
                : null;
        }

        return $this->customer_document;
    }

    public function whatsappPhone(): ?string
    {
        $rawPhone = $this->customer_phone ?: $this->customer?->phone;
        $digits = preg_replace('/\D+/', '', (string) ($rawPhone ?? ''));

        if ($digits === '' || strlen($digits) < 10) {
            return null;
        }

        if (strlen($digits) === 10) {
            return '57' . $digits;
        }

        return $digits;
    }

    public function whatsappShareUrl(string $message): ?string
    {
        $wa = $this->whatsappPhone();

        return $wa !== null ? 'https://wa.me/' . $wa . '?text=' . rawurlencode($message) : null;
    }

    /**
     * Agrupa los ítems de la cotización por tarifa de IVA (19%, 5%, 0%).
     *
     * @return array<int, array{rate: float, label: string, base_amount: float, tax_amount: float, total_amount: float}>
     */
    public function ivaBreakdownByRate(): array
    {
        $items = $this->relationLoaded('items')
            ? $this->items
            : $this->items()->get();

        $grouped = [];

        foreach ($items as $item) {
            $rate = (float) ($item->tax_rate ?? 0);
            $rateKey = (string) (int) round($rate);

            if (! isset($grouped[$rateKey])) {
                $grouped[$rateKey] = [
                    'rate' => $rate,
                    'label' => $rateKey . '%',
                    'base_amount' => 0.00,
                    'tax_amount' => 0.00,
                    'total_amount' => 0.00,
                ];
            }

            $base = (float) ($item->base_amount ?? 0);
            $tax = (float) ($item->tax_amount ?? 0);

            $grouped[$rateKey]['base_amount'] = round($grouped[$rateKey]['base_amount'] + $base, 2);
            $grouped[$rateKey]['tax_amount'] = round($grouped[$rateKey]['tax_amount'] + $tax, 2);
            $grouped[$rateKey]['total_amount'] = round($grouped[$rateKey]['base_amount'] + $grouped[$rateKey]['tax_amount'], 2);
        }

        uksort($grouped, fn ($a, $b) => (float) $b <=> (float) $a);

        return array_values($grouped);
    }
}

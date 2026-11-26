<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sale extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'sales';

    protected $fillable = [
        'user_id',
        'customer_id',
        'customer_name',
        'customer_document',
        'restaurant_order_id',
        'order_type',
        'invoice_number',
        'sale_date',
        'subtotal',
        'discount',
        'discount_percentage',
        'delivery_fee',
        'service_fee',
        'tax_inc',
        'tax_base',
        'tax_iva',
        'tax_included',
        'total',
        'payment_method',
        'is_credit',
        'payment_status',
        'due_date',
        'paid_amount',
        'balance',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'sale_date' => 'datetime',
            'due_date' => 'date',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'discount_percentage' => 'decimal:2',
            'delivery_fee' => 'float',
            'service_fee' => 'decimal:2',
            'tax_inc' => 'decimal:2',
            'tax_base' => 'decimal:2',
            'tax_iva' => 'decimal:2',
            'tax_included' => 'boolean',
            'is_credit' => 'boolean',
            'paid_amount' => 'decimal:2',
            'balance' => 'decimal:2',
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

    public function restaurantOrder(): BelongsTo
    {
        return $this->belongsTo(RestaurantOrder::class, 'restaurant_order_id');
    }

    public function details(): HasMany
    {
        return $this->hasMany(SaleDetail::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    public function creditPayments(): HasMany
    {
        return $this->hasMany(CreditPayment::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    protected static function booted(): void
    {
        static::saving(function (Sale $sale) {
            $defaultName = config('sales.default_customer_name', 'CONSUMIDOR FINAL');
            $defaultDoc = config('sales.default_customer_document', '222222222222');

            // Detect if seller's name was erroneously passed as customer_name
            $sellerName = null;
            if ($sale->user_id) {
                $seller = $sale->relationLoaded('user') ? $sale->user : User::find($sale->user_id);
                $sellerName = $seller?->name;
            }

            $isSellerName = false;
            if ($sellerName && filled($sale->customer_name)) {
                $normCust = trim(mb_strtolower($sale->customer_name));
                $normSeller = trim(mb_strtolower($sellerName));
                $firstSeller = trim(mb_strtolower(explode(' ', $sellerName)[0] ?? ''));
                if ($normCust === $normSeller || ($firstSeller !== '' && $normCust === $firstSeller)) {
                    $isSellerName = true;
                }
            }

            // Si pertenece a un cliente nominal real, jamás sobrescribir con CONSUMIDOR FINAL / 222222222222
            if (! blank($sale->customer_id)) {
                $nominalCustomer = $sale->relationLoaded('customer')
                    ? $sale->customer
                    : Customer::withoutGlobalScopes()->find($sale->customer_id);

                $custDoc = $nominalCustomer ? ($nominalCustomer->document ?? $nominalCustomer->identification_number) : null;
                $custName = $nominalCustomer ? trim((string) ($nominalCustomer->attributes['name'] ?? $nominalCustomer->name ?? '')) : '';
                $isCfRecord = $nominalCustomer && $custDoc === '222222222222' && ($custName === '' || strtoupper($custName) === 'CONSUMIDOR FINAL');

                if ($nominalCustomer && ! $isCfRecord) {
                    if (blank($sale->customer_name) || strtoupper(trim((string) $sale->customer_name)) === 'CONSUMIDOR FINAL' || $isSellerName) {
                        $sale->customer_name = $nominalCustomer->name;
                    }

                    if ($sale->customer_document === '222222222222' || blank($sale->customer_document)) {
                        $sale->customer_document = filled($custDoc) ? $custDoc : null;
                    }

                    return;
                }
            }

            // Fallback a Consumidor Final únicamente cuando NO existe cliente nominal real
            if (
                $sale->customer_document === '222222222222' ||
                blank($sale->customer_name) ||
                $isSellerName ||
                strtoupper(trim((string) $sale->customer_name)) === 'CONSUMIDOR FINAL'
            ) {
                $sale->customer_id = null;
                $sale->customer_name = $defaultName;
                $sale->customer_document = $defaultDoc;
            }
        });
    }

    public function getDisplayCustomerNameAttribute(): string
    {
        $defaultName = config('sales.default_customer_name', 'CONSUMIDOR FINAL');
        $customerName = trim((string) ($this->customer_name ?? ''));

        $sellerName = $this->relationLoaded('user') && $this->user ? $this->user->name : ($this->user?->name ?? '');
        $isSeller = false;
        if (filled($sellerName) && filled($customerName)) {
            $normCust = trim(mb_strtolower($customerName));
            $normSeller = trim(mb_strtolower($sellerName));
            $firstSeller = trim(mb_strtolower(explode(' ', $sellerName)[0] ?? ''));
            if ($normCust === $normSeller || ($firstSeller !== '' && $normCust === $firstSeller)) {
                $isSeller = true;
            }
        }

        $isCorruptedOrEmpty = $isSeller || blank($customerName) || strtoupper($customerName) === 'CONSUMIDOR FINAL';

        if (! blank($this->customer_id)) {
            if (! $isCorruptedOrEmpty) {
                return $customerName;
            }

            $relCustomer = $this->relationLoaded('customer') ? $this->customer : $this->customer;
            $relDoc = $relCustomer ? ($relCustomer->document ?? $relCustomer->identification_number) : null;
            if ($relCustomer && $relDoc !== '222222222222') {
                return $relCustomer->name;
            }
        }

        if ($isCorruptedOrEmpty || $this->customer_document === '222222222222') {
            return $defaultName;
        }

        return $customerName;
    }

    public function getDisplayCustomerDocumentAttribute(): ?string
    {
        if (! blank($this->customer_id)) {
            if (filled($this->customer_document) && $this->customer_document !== '222222222222') {
                return $this->customer_document;
            }

            $relCustomer = $this->relationLoaded('customer') ? $this->customer : $this->customer;
            $relDoc = $relCustomer ? ($relCustomer->document ?? $relCustomer->identification_number) : null;

            return filled($relDoc) && $relDoc !== '222222222222' ? $relDoc : null;
        }

        if ($this->customer_document === '222222222222' || blank($this->customer_document)) {
            return config('sales.default_customer_document', '222222222222');
        }

        return $this->customer_document;
    }

    /**
     * Get human-readable label for the sale's payment method in Spanish.
     */
    public function getPaymentMethodLabelAttribute(): string
    {
        if ($this->payment_method === 'mixed') {
            return 'Pago mixto';
        }
        if ($this->payment_method === 'credit') {
            return 'Crédito';
        }

        return \App\Enums\PaymentMethod::tryFrom((string) $this->payment_method)?->label() ?? (string) $this->payment_method;
    }

    public function getFormattedPaymentMethodAttribute(): string
    {
        return $this->payment_method_label;
    }

    public function getTipAmountAttribute(): float
    {
        return (float) ($this->service_fee ?? 0);
    }

    public function getTaxAmountAttribute(): float
    {
        return (float) ($this->tax_inc ?? 0);
    }

    /**
     * Get clean notes for sales tickets without internal [AUDITORÍA] strings.
     */
    public function getCleanNotesAttribute(): ?string
    {
        if (empty($this->notes)) {
            return null;
        }

        $pos = false;
        $variants = ['[auditoría]', '[auditoria]'];
        $lowerNotes = mb_strtolower($this->notes, 'UTF-8');
        foreach ($variants as $var) {
            $p = mb_strpos($lowerNotes, $var, 0, 'UTF-8');
            if ($p !== false && ($pos === false || $p < $pos)) {
                $pos = $p;
            }
        }

        if ($pos !== false) {
            $clean = mb_substr($this->notes, 0, $pos, 'UTF-8');
        } else {
            $clean = preg_replace('/\[auditor[ií]a\].*$/isu', '', $this->notes);
        }

        $clean = trim($clean ?? '');

        return $clean !== '' ? $clean : null;
    }

    /**
     * Agrupa los detalles de la venta por tarifa de IVA (19%, 5%, 0%),
     * sumando base gravable e IVA y ordenando de mayor a menor tarifa.
     *
     * @return array<int, array{rate: float, label: string, base_amount: float, tax_amount: float, total_amount: float}>
     */
    public function ivaBreakdownByRate(): array
    {
        $details = $this->relationLoaded('details')
            ? $this->details
            : $this->details()->get();

        $grouped = [];

        foreach ($details as $detail) {
            $rate = (float) ($detail->tax_rate ?? 0);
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

            $base = (float) ($detail->base_amount ?? 0);
            $tax = (float) ($detail->tax_amount ?? 0);

            $grouped[$rateKey]['base_amount'] = round($grouped[$rateKey]['base_amount'] + $base, 2);
            $grouped[$rateKey]['tax_amount'] = round($grouped[$rateKey]['tax_amount'] + $tax, 2);
            $grouped[$rateKey]['total_amount'] = round($grouped[$rateKey]['base_amount'] + $grouped[$rateKey]['tax_amount'], 2);
        }

        uksort($grouped, fn ($a, $b) => (float) $b <=> (float) $a);

        return array_values($grouped);
    }

    /**
     * Indica si la factura a crédito está vencida (fecha de vencimiento estrictamente anterior a hoy en Colombia).
     */
    public function isOverdue(): bool
    {
        if ($this->status !== 'completed' || !$this->is_credit || (float) ($this->balance ?? 0) <= 0 || $this->due_date === null) {
            return false;
        }

        $today = now('America/Bogota')->startOfDay();
        $due = $this->due_date->copy()->startOfDay();

        return $due->lt($today);
    }

    /**
     * Indica si la factura a crédito vence hoy o dentro de los próximos $days días.
     */
    public function isDueSoon(int $days = 7): bool
    {
        if ($this->status !== 'completed' || !$this->is_credit || (float) ($this->balance ?? 0) <= 0 || $this->due_date === null) {
            return false;
        }

        $today = now('America/Bogota')->startOfDay();
        $due = $this->due_date->copy()->startOfDay();

        return $due->gte($today) && $due->lte($today->copy()->addDays($days));
    }

    /**
     * Estado visual semántico de la factura a crédito.
     */
    public function creditBadgeStatus(): string
    {
        if ((float) ($this->balance ?? 0) <= 0 || $this->payment_status === 'paid') {
            return 'paid';
        }

        if ($this->isOverdue()) {
            return 'overdue';
        }

        if ($this->isDueSoon()) {
            return 'due_soon';
        }

        return 'current';
    }
}

<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SaleReturn extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'sale_returns';

    protected $fillable = [
        'sale_id',
        'customer_id',
        'user_id',
        'return_number',
        'type',
        'return_date',
        'reason',
        'notes',
        'returned_base',
        'returned_tax_iva',
        'returned_total',
        'exchange_base',
        'exchange_tax_iva',
        'exchange_total',
        'credit_offset_amount',
        'refund_amount',
        'refund_method',
        'additional_payment_amount',
        'additional_payment_method',
        'additional_cash_received',
        'additional_change_given',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'return_date' => 'datetime',
            'returned_base' => 'decimal:2',
            'returned_tax_iva' => 'decimal:2',
            'returned_total' => 'decimal:2',
            'exchange_base' => 'decimal:2',
            'exchange_tax_iva' => 'decimal:2',
            'exchange_total' => 'decimal:2',
            'credit_offset_amount' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'additional_payment_amount' => 'decimal:2',
            'additional_cash_received' => 'decimal:2',
            'additional_change_given' => 'decimal:2',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleReturnItem::class);
    }

    public function exchangeItems(): HasMany
    {
        return $this->hasMany(SaleReturnExchangeItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SaleReturnPayment::class);
    }

    public function getRefundMethodLabelAttribute(): ?string
    {
        if (! $this->refund_method) {
            return null;
        }

        return PaymentMethod::tryFrom((string) $this->refund_method)?->label() ?? ucfirst((string) $this->refund_method);
    }

    public function getAdditionalPaymentMethodLabelAttribute(): ?string
    {
        if (! $this->additional_payment_method) {
            return null;
        }

        if ($this->additional_payment_method === 'mixed') {
            return 'Mixto';
        }

        return PaymentMethod::tryFrom((string) $this->additional_payment_method)?->label() ?? ucfirst((string) $this->additional_payment_method);
    }

    /**
     * Etiqueta consolidada de los medios de pago usados en el excedente de un cambio.
     */
    public function additionalPaymentSummaryLabel(): string
    {
        $payments = $this->relationLoaded('payments') ? $this->payments : $this->payments()->get();

        if ($payments->isNotEmpty()) {
            if ($payments->count() === 1) {
                $p = $payments->first();

                return $p->method_label . ($p->reference ? " ({$p->reference})" : '');
            }

            $parts = $payments->map(function (SaleReturnPayment $p) {
                $ref = $p->reference ? " {$p->reference}" : '';

                return $p->method_label . $ref . ' $' . number_format((float) $p->amount, 0, ',', '.');
            })->implode(' · ');

            return "Mixto ({$parts})";
        }

        return $this->additional_payment_method_label ?? 'N/A';
    }
}

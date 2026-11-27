<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreditPayment extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'credit_payments';

    protected $fillable = [
        'business_id',
        'sale_id',
        'customer_id',
        'user_id',
        'receipt_number',
        'method',
        'amount',
        'cash_received',
        'change_given',
        'reference',
        'payment_date',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'cash_received' => 'decimal:2',
            'change_given' => 'decimal:2',
            'payment_date' => 'datetime',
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

    public function lines(): HasMany
    {
        return $this->hasMany(CreditPaymentLine::class);
    }

    /**
     * Etiqueta legible en español del método de pago del abono.
     */
    public function getMethodLabelAttribute(): string
    {
        $raw = is_object($this->method) && property_exists($this->method, 'value')
            ? (string) $this->method->value
            : (string) $this->method;

        return match (strtolower(trim($raw))) {
            'cash', 'efectivo' => 'Efectivo',
            'transfer', 'transferencia' => 'Transferencia',
            'card', 'tarjeta', 'debit', 'credit_card' => 'Tarjeta',
            'nequi' => 'Nequi',
            'daviplata' => 'Daviplata',
            'mixed', 'multiple', 'split' => 'Mixto',
            default => filled($raw) ? ucfirst($raw) : 'Otro',
        };
    }

    /**
     * Resumen legible del desglose de pago del abono (compatible con registros históricos sin líneas).
     */
    public function paymentSummaryLabel(): string
    {
        if ($this->relationLoaded('lines') && $this->lines->isNotEmpty()) {
            $lines = $this->lines;
        } elseif ($this->lines()->exists()) {
            $lines = $this->lines()->get();
        } else {
            $lines = collect();
        }

        if ($lines->count() > 1) {
            $parts = $lines->map(function (CreditPaymentLine $line) {
                $ref = filled($line->reference) ? " ({$line->reference})" : '';
                $amt = '$' . number_format((float) $line->amount, 0, ',', '.');

                return "{$line->method_label}{$ref} {$amt}";
            });

            return 'Mixto (' . $parts->implode(' · ') . ')';
        }

        if ($lines->count() === 1) {
            /** @var CreditPaymentLine $single */
            $single = $lines->first();

            return $single->method_label . (filled($single->reference) ? " ({$single->reference})" : '');
        }

        return $this->method_label . (filled($this->reference) ? " ({$this->reference})" : '');
    }
}

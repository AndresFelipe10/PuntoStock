<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditPaymentLine extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'credit_payment_lines';

    protected $fillable = [
        'business_id',
        'credit_payment_id',
        'method',
        'amount',
        'reference',
        'cash_received',
        'change_given',
    ];

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'amount' => 'decimal:2',
            'cash_received' => 'decimal:2',
            'change_given' => 'decimal:2',
        ];
    }

    public function creditPayment(): BelongsTo
    {
        return $this->belongsTo(CreditPayment::class);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * Etiqueta legible en español del método de pago de la línea.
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
            default => filled($raw) ? ucfirst($raw) : 'Otro',
        };
    }
}

<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
            'method' => PaymentMethod::class,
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
            default => filled($raw) ? ucfirst($raw) : 'Otro',
        };
    }
}

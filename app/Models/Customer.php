<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'customers';

    protected $fillable = [
        'name',
        'document',
        'identification_number',
        'email',
        'phone',
        'address',
        'is_active',
        'credit_limit',
    ];

    protected static function booted(): void
    {
        static::saving(function (Customer $customer) {
            $doc = $customer->document ?? $customer->identification_number;
            if ($doc === '222222222222') {
                $customer->attributes['name'] = config('sales.default_customer_name', 'CONSUMIDOR FINAL');
            }
        });
    }

    public function getNameAttribute($value): string
    {
        $doc = $this->attributes['document'] ?? $this->attributes['identification_number'] ?? null;
        if ($doc === '222222222222') {
            return config('sales.default_customer_name', 'CONSUMIDOR FINAL');
        }

        return $value ?? config('sales.default_customer_name', 'CONSUMIDOR FINAL');
    }

    public function setDocumentAttribute($value): void
    {
        $val = is_string($value) ? trim($value) : $value;
        $val = ($val === '' || $val === null) ? null : $val;
        $this->attributes['document'] = $val;
        $this->attributes['identification_number'] = $val;
    }

    public function setIdentificationNumberAttribute($value): void
    {
        $val = is_string($value) ? trim($value) : $value;
        $val = ($val === '' || $val === null) ? null : $val;
        $this->attributes['document'] = $val;
        $this->attributes['identification_number'] = $val;
    }

    public function getDocumentAttribute($value): ?string
    {
        return $value ?? $this->attributes['identification_number'] ?? null;
    }

    public function getIdentificationNumberAttribute($value): ?string
    {
        return $value ?? $this->attributes['document'] ?? null;
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'credit_limit' => 'decimal:2',
        ];
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function creditPayments(): HasMany
    {
        return $this->hasMany(CreditPayment::class);
    }

    /**
     * Deuda activa total del cliente por facturas a crédito vigentes.
     */
    public function activeDebt(): float
    {
        return round((float) $this->sales()
            ->where('status', 'completed')
            ->where('is_credit', true)
            ->where('balance', '>', 0)
            ->sum('balance'), 2);
    }

    /**
     * Normaliza el teléfono al formato internacional WhatsApp (57 + 10 dígitos para Colombia).
     */
    public function whatsappPhone(): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) ($this->phone ?? ''));

        if ($digits === '' || strlen($digits) < 10) {
            return null;
        }

        if (strlen($digits) === 10) {
            return '57' . $digits;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '57')) {
            return $digits;
        }

        return $digits;
    }

    /**
     * Construye el enlace seguro wa.me con el mensaje codificado.
     */
    public function whatsappReminderUrl(string $message): ?string
    {
        $wa = $this->whatsappPhone();

        if ($wa === null) {
            return null;
        }

        return 'https://wa.me/' . $wa . '?text=' . rawurlencode($message);
    }
}

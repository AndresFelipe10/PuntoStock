<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Purchase extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'purchases';

    protected $fillable = [
        'business_id',
        'supplier_id',
        'user_id',
        'purchase_number',
        'supplier_invoice_number',
        'purchase_date',
        'due_date',
        'is_credit',
        'cost_update_mode',
        'subtotal',
        'tax_iva',
        'total',
        'paid_amount',
        'balance',
        'payment_status',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'datetime',
            'due_date' => 'date',
            'is_credit' => 'boolean',
            'subtotal' => 'decimal:2',
            'tax_iva' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'balance' => 'decimal:2',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PurchasePayment::class);
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function isOverdue(): bool
    {
        if ($this->status !== 'completed' || (float) $this->balance <= 0 || $this->due_date === null) {
            return false;
        }

        $todayStr = Carbon::now('America/Bogota')->toDateString();

        return $this->due_date->toDateString() < $todayStr;
    }

    public function isDueSoon(int $days = 7): bool
    {
        if ($this->status !== 'completed' || (float) $this->balance <= 0 || $this->due_date === null) {
            return false;
        }

        $today = Carbon::now('America/Bogota')->startOfDay();
        $due = $this->due_date->copy()->startOfDay();

        return $due->gte($today) && $due->lte($today->copy()->addDays($days));
    }

    public function payableBadgeStatus(): string
    {
        if ($this->status === 'cancelled') {
            return 'cancelled';
        }

        if ((float) $this->balance <= 0) {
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

    public function getPaymentStatusLabelAttribute(): string
    {
        if ($this->status === 'cancelled') {
            return 'Anulada';
        }

        return match ($this->payment_status) {
            'paid' => 'Pagada',
            'partial' => 'Abono Parcial',
            'pending' => $this->isOverdue() ? 'Vencida' : 'Pendiente',
            default => ucfirst((string) $this->payment_status),
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'completed' => 'Completada',
            'cancelled' => 'Anulada',
            default => ucfirst((string) $this->status),
        };
    }

    public function getCostUpdateModeLabelAttribute(): string
    {
        return match ($this->cost_update_mode) {
            'weighted_average' => 'Costo Promedio Ponderado',
            'last_cost' => 'Último Costo',
            'keep_current' => 'Mantener Costo Actual',
            default => ucfirst((string) $this->cost_update_mode),
        };
    }
}

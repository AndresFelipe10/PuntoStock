<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RestaurantOrder extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'restaurant_orders';

    protected $fillable = [
        'table_id',
        'guest_count',
        'user_id',
        'sale_id',
        'order_number',
        'order_type',
        'status',
        'customer_id',
        'customer_name',
        'delivery_phone',
        'delivery_address',
        'delivery_notes',
        'delivery_fee',
        'subtotal',
        'total',
        'notes',
        'closed_at',
        'precount_printed_at',
        'delivered_at',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected $appends = [
        'pending_balance',
        'paid_amount',
        'total_amount',
        'has_partial_payments',
        'items_subtotal',
        'delivery_fee_amount',
        'pending_items_subtotal',
        'pending_delivery_fee',
        'client_display_name',
        'waiter_name',
        'clean_notes',
        'audit_notes',
    ];

    protected function casts(): array
    {
        return [
            'guest_count' => 'integer',
            'delivery_fee' => 'float',
            'subtotal' => 'float',
            'total' => 'float',
            'closed_at' => 'datetime',
            'precount_printed_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'table_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RestaurantOrderItem::class, 'order_id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'restaurant_order_id');
    }

    public function pendingKitchenItems(): HasMany
    {
        return $this->hasMany(RestaurantOrderItem::class, 'order_id')
            ->where('printed_to_kitchen', false)
            ->where('status', '!=', 'cancelled');
    }

    /**
     * Colección de ítems con payment_status === 'pending'.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, RestaurantOrderItem>
     */
    public function unpaidItems(): \Illuminate\Database\Eloquent\Collection
    {
        if ($this->relationLoaded('items')) {
            return $this->items
                ->where('payment_status', 'pending')
                ->where('status', '!=', 'cancelled')
                ->values();
        }

        return $this->items()
            ->where('payment_status', 'pending')
            ->where('status', '!=', 'cancelled')
            ->get();
    }

    public function getUnpaidItemsAttribute(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->unpaidItems();
    }

    /**
     * Suma únicamente el subtotal de los ítems activos (no cancelados) de la comanda.
     * Jamás suma delivery_fee aquí.
     */
    public function itemsSubtotal(): float
    {
        $sum = $this->relationLoaded('items')
            ? (float) $this->items->where('status', '!=', 'cancelled')->sum('subtotal')
            : (float) $this->items()->where('status', '!=', 'cancelled')->sum('subtotal');

        return round($sum, 2);
    }

    public function getItemsSubtotalAttribute(): float
    {
        return $this->itemsSubtotal();
    }

    /**
     * Retorna el monto del flete de domicilio registrado en la comanda.
     */
    public function deliveryFeeAmount(): float
    {
        return round((float) ($this->delivery_fee ?? 0), 2);
    }

    public function getDeliveryFeeAmountAttribute(): float
    {
        return $this->deliveryFeeAmount();
    }

    /**
     * Suma del consumo de platos más el flete de domicilio de la comanda.
     */
    public function totalAmount(): float
    {
        return round($this->itemsSubtotal() + $this->deliveryFeeAmount(), 2);
    }

    public function getTotalAmountAttribute(): float
    {
        return $this->totalAmount();
    }

    /**
     * Suma únicamente el subtotal de los consumos ya abonados o pagados (no cancelados).
     */
    public function paidAmount(): float
    {
        $salesSubtotal = $this->relationLoaded('sales')
            ? (float) $this->sales->where('status', 'completed')->sum('subtotal')
            : (float) $this->sales()->where('status', 'completed')->sum('subtotal');

        $itemsPaid = $this->relationLoaded('items')
            ? (float) $this->items->where('payment_status', 'paid')->where('status', '!=', 'cancelled')->sum('subtotal')
            : (float) $this->items()->where('payment_status', 'paid')->where('status', '!=', 'cancelled')->sum('subtotal');

        return round(max($salesSubtotal, $itemsPaid), 2);
    }

    public function getPaidAmountAttribute(): float
    {
        return $this->paidAmount();
    }

    /**
     * Suma únicamente el subtotal de los ítems activos pendientes de pago (payment_status === 'pending').
     */
    public function pendingItemsSubtotal(): float
    {
        $pendingCount = $this->relationLoaded('items')
            ? $this->items->where('payment_status', 'pending')->where('status', '!=', 'cancelled')->count()
            : $this->items()->where('payment_status', 'pending')->where('status', '!=', 'cancelled')->count();

        if ($pendingCount === 0) {
            return 0.00;
        }

        $totalItems = $this->relationLoaded('items')
            ? (float) $this->items->where('status', '!=', 'cancelled')->sum('subtotal')
            : (float) $this->items()->where('status', '!=', 'cancelled')->sum('subtotal');

        $paid = $this->paidAmount();

        if ($paid > 0) {
            return round(max(0.00, $totalItems - $paid), 2);
        }

        $sum = $this->relationLoaded('items')
            ? (float) $this->items->where('payment_status', 'pending')->where('status', '!=', 'cancelled')->sum('subtotal')
            : (float) $this->items()->where('payment_status', 'pending')->where('status', '!=', 'cancelled')->sum('subtotal');

        return round(max(0.00, $sum), 2);
    }

    public function getPendingItemsSubtotalAttribute(): float
    {
        return $this->pendingItemsSubtotal();
    }

    /**
     * Retorna el flete de domicilio pendiente de cobro si la comanda no está cerrada o ya facturada.
     */
    public function pendingDeliveryFee(): float
    {
        $fee = $this->deliveryFeeAmount();
        if ($fee <= 0) {
            return 0.00;
        }

        $alreadyChargedFee = $this->relationLoaded('sales')
            ? (float) $this->sales->sum(fn ($s) => (float) ($s->delivery_fee ?? 0))
            : (float) $this->sales()->sum('delivery_fee');

        return round(max(0.00, $fee - $alreadyChargedFee), 2);
    }

    public function getPendingDeliveryFeeAttribute(): float
    {
        return $this->pendingDeliveryFee();
    }

    /**
     * Saldo total pendiente de cubrir en la comanda (consumo pendiente de platos + flete de domicilio pendiente).
     */
    public function pendingBalance(): float
    {
        return round($this->pendingItemsSubtotal() + $this->pendingDeliveryFee(), 2);
    }

    public function getPendingBalanceAttribute(): float
    {
        return $this->pendingBalance();
    }

    /**
     * Retorna true si la comanda tiene pagos parciales y aún tiene saldo pendiente.
     */
    public function hasPartialPayments(): bool
    {
        return $this->paidAmount() > 0 && $this->pendingBalance() > 0;
    }

    public function getHasPartialPaymentsAttribute(): bool
    {
        return $this->hasPartialPayments();
    }

    /**
     * Retorna true si no quedan ítems pendientes.
     */
    public function isFullyPaid(): bool
    {
        if ($this->pendingBalance() <= 0.05) {
            return true;
        }

        $pendingCount = $this->relationLoaded('items')
            ? $this->items->where('payment_status', 'pending')->where('status', '!=', 'cancelled')->count()
            : $this->items()->where('payment_status', 'pending')->where('status', '!=', 'cancelled')->count();

        return $pendingCount === 0;
    }

    public function recalculateTotals(): void
    {
        $activeItems = $this->items()->where('status', '!=', 'cancelled')->get();
        $subtotal = 0.0;

        foreach ($activeItems as $item) {
            $subtotal += round((float) $item->quantity * (float) $item->unit_price, 2);
        }

        $this->subtotal = round($subtotal, 2);
        $this->total = round($this->subtotal + (float) $this->delivery_fee, 2);
        $this->save();
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'in_kitchen', 'dispatched', 'delivered']);
    }

    public function isClosedOrBilled(): bool
    {
        return in_array($this->status, ['billed', 'closed', 'paid'], true);
    }

    public function isClosed(): bool
    {
        return $this->isClosedOrBilled();
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function canBeModified(): bool
    {
        return ! $this->isClosedOrBilled() && ! $this->isCancelled();
    }

    /**
     * Suma de propinas registradas en todas las ventas asociadas a la comanda.
     */
    public function totalTips(): float
    {
        if ($this->relationLoaded('sales')) {
            return (float) round($this->sales->sum(fn ($s) => (float) ($s->service_fee ?? 0)), 2);
        }

        return (float) round((float) $this->sales()->sum('service_fee'), 2);
    }

    public function getTotalTipsAttribute(): float
    {
        return $this->totalTips();
    }

    /**
     * Suma de impuestos registrados en todas las ventas asociadas a la comanda.
     */
    public function totalTaxes(): float
    {
        if ($this->relationLoaded('sales')) {
            return (float) round($this->sales->sum(fn ($s) => (float) ($s->tax_inc ?? 0)), 2);
        }

        return (float) round((float) $this->sales()->sum('tax_inc'), 2);
    }

    public function getTotalTaxesAttribute(): float
    {
        return $this->totalTaxes();
    }

    /**
     * Total recaudado = Consumo neto + Propinas + Impuestos (suma del total de todas las ventas asociadas).
     */
    public function totalCollected(): float
    {
        if ($this->relationLoaded('sales')) {
            return (float) round($this->sales->sum(fn ($s) => (float) ($s->total ?? 0)), 2);
        }

        return (float) round((float) $this->sales()->sum('total'), 2);
    }

    public function getTotalCollectedAttribute(): float
    {
        return $this->totalCollected();
    }

    public function getStatusLabelAttribute(): string
    {
        if ($this->isCancelled()) {
            return 'Anulada';
        }

        if ($this->isClosedOrBilled()) {
            return 'Cerrada / Pagada';
        }

        if (in_array($this->status, ['open', 'in_kitchen', 'precount', 'in_payment'], true) && (! empty($this->precount_printed_at) || $this->hasPartialPayments() || in_array($this->status, ['precount', 'in_payment'], true))) {
            return 'En Cobro / Pre-cuenta emitida';
        }

        return match ($this->status) {
            'in_kitchen' => 'En Cocina',
            'dispatched' => 'En Camino / Despachada',
            'delivered' => 'Entregada',
            default => 'Abierta / En preparación',
        };
    }

    public function getStatusBadgeClassAttribute(): string
    {
        if ($this->isCancelled()) {
            return 'bg-danger text-white';
        }

        if ($this->isClosedOrBilled()) {
            return 'bg-success text-white';
        }

        if (in_array($this->status, ['open', 'in_kitchen', 'precount', 'in_payment'], true) && (! empty($this->precount_printed_at) || $this->hasPartialPayments() || in_array($this->status, ['precount', 'in_payment'], true))) {
            return 'bg-warning text-dark';
        }

        if ($this->status === 'in_kitchen') {
            return 'bg-warning text-dark';
        }

        if ($this->status === 'dispatched') {
            return 'bg-info text-dark';
        }

        return 'bg-primary text-white';
    }

    public function getStatusBadgeAttribute(): string
    {
        $label = $this->status_label;
        $class = $this->status_badge_class;

        return "<span class=\"badge {$class} px-2 py-1\">{$label}</span>";
    }

    public function getOrderTypeLabelAttribute(): string
    {
        return match ($this->order_type) {
            'table' => 'Mesa / Salón',
            'delivery' => 'Domicilio',
            'takeout' => 'Para Llevar / Recoger',
            default => ucfirst($this->order_type),
        };
    }

    /**
     * Nombre del mesero o usuario que atendió la orden.
     */
    public function getWaiterNameAttribute(): string
    {
        if ($this->relationLoaded('user') && $this->user) {
            return $this->user->name;
        }

        return $this->user?->name ?? 'Usuario';
    }

    /**
     * Nombre de presentación del cliente garantizando 'Consumidor Final' cuando no haya cliente asociado.
     */
    public function getClientDisplayNameAttribute(): string
    {
        if ($this->relationLoaded('customer') && $this->customer && filled($this->customer->name)) {
            $doc = $this->customer->document ?? $this->customer->identification_number;
            if ($doc === '222222222222') {
                return 'Consumidor Final';
            }
            return $this->customer->name;
        }

        $userName = $this->relationLoaded('user') && $this->user ? $this->user->name : ($this->user?->name ?? '');
        $userFirst = explode(' ', trim($userName))[0] ?? '';

        if (filled($this->customer_name)) {
            $cName = trim(mb_strtolower($this->customer_name));
            $uName = trim(mb_strtolower($userName));
            $uFirst = trim(mb_strtolower($userFirst));

            if (
                $cName !== '' &&
                $cName !== 'consumidor final' &&
                $cName !== $uName &&
                ($uFirst === '' || $cName !== $uFirst)
            ) {
                return $this->customer_name;
            }
        }

        return 'Consumidor Final';
    }

    /**
     * Get clean operational notes without [AUDITORÍA] suffixes.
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
     * Extrae cada línea de auditoría registrada en las notas de la comanda.
     *
     * @return array<int, string>
     */
    public function getAuditNotesAttribute(): array
    {
        if (empty($this->notes)) {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $this->notes);
        $audits = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (preg_match('/^\[AUDITOR[IÍ]A\]\s*(.*)$/iu', $trimmed, $m)) {
                $audits[] = $m[1];
            }
        }

        return $audits;
    }

    /**
     * Retorna true si la comanda registra cobros parciales bajo división en partes iguales.
     */
    public function hasEqualSplitPayments(): bool
    {
        $sales = $this->relationLoaded('sales')
            ? $this->sales->where('status', 'completed')
            : $this->sales()->where('status', 'completed')->get();

        foreach ($sales as $sale) {
            if (preg_match('/Parte\s+(\d+)\s*\/\s*(\d+)/iu', $sale->notes ?? '')) {
                return true;
            }
        }

        if (! empty($this->notes) && preg_match('/Parte\s+(\d+)\s*\/\s*(\d+)/iu', $this->notes)) {
            return true;
        }

        return false;
    }

    /**
     * Detecta y calcula el plan de división en partes iguales activo sobre la comanda.
     *
     * @return array{total_parts: int, paid_parts: int, remaining_parts: int, original_total: float, quota_amount: float, pending_balance: float, paid_amount: float}|null
     */
    public function equalSplitPlan(): ?array
    {
        if ($this->isFullyPaid()) {
            return null;
        }

        $sales = $this->relationLoaded('sales')
            ? $this->sales->where('status', 'completed')
            : $this->sales()->where('status', 'completed')->get();

        $totalParts = null;

        foreach ($sales as $sale) {
            if (preg_match('/Parte[s]?\s+(?:(\d+)\s*-\s*)?(\d+)\s*\/\s*(\d+)/iu', $sale->notes ?? '', $matches)) {
                $totalParts = (int) $matches[3];
                break;
            }
        }

        // Si no se detectó en las notas de ventas, buscar en las notas de auditoría de la comanda
        if (! $totalParts && ! empty($this->notes)) {
            if (preg_match('/Parte[s]?\s+(?:(\d+)\s*-\s*)?(\d+)\s*\/\s*(\d+)/iu', $this->notes, $matches)) {
                $totalParts = (int) $matches[3];
            }
        }

        if (! $totalParts || $totalParts < 2) {
            return null;
        }

        $pendingBalance = (float) $this->pendingBalance();
        if ($pendingBalance <= 0.05) {
            return null;
        }

        $paidAmount = (float) $this->paidAmount();
        $originalTotal = round($paidAmount + $pendingBalance, 2);
        $quotaAmount = round($originalTotal / $totalParts, 2);

        if ($quotaAmount <= 0) {
            return null;
        }

        $paidParts = min($totalParts - 1, max(1, (int) round($paidAmount / $quotaAmount)));
        $remainingParts = max(1, $totalParts - $paidParts);

        return [
            'total_parts' => $totalParts,
            'paid_parts' => $paidParts,
            'remaining_parts' => $remainingParts,
            'original_total' => $originalTotal,
            'quota_amount' => $quotaAmount,
            'pending_balance' => $pendingBalance,
            'paid_amount' => $paidAmount,
        ];
    }

    /**
     * Scope para filtrar por estado simétrico al badge de la columna Estado en la vista.
     */
    public function scopeByStatus($query, string $status)
    {
        return match ($status) {
            'open' => $query->whereNotIn('status', ['billed', 'closed', 'paid', 'cancelled'])
                            ->whereNull('precount_printed_at')
                            ->where('status', '!=', 'precount')
                            ->where('status', '!=', 'in_kitchen'),
            'in_kitchen' => $query->whereNotIn('status', ['billed', 'closed', 'paid', 'cancelled'])
                                  ->whereNull('precount_printed_at')
                                  ->where('status', '!=', 'precount')
                                  ->where('status', 'in_kitchen'),
            'precount' => $query->whereNotIn('status', ['billed', 'closed', 'paid', 'cancelled'])
                                ->where(function ($q) {
                                    $q->whereNotNull('precount_printed_at')
                                      ->orWhere('status', 'precount');
                                }),
            'billed', 'closed', 'paid' => $query->whereIn('status', ['billed', 'closed', 'paid']),
            'cancelled' => $query->where('status', 'cancelled'),
            default => $query->where('status', $status),
        };
    }

    /**
     * Scope para filtrar por tipo de pedido mapeando valores canónicos y alias.
     */
    public function scopeByOrderType($query, string $orderType)
    {
        $canonical = match (strtolower(trim($orderType))) {
            'dine_in', 'table', 'salon', 'mesa' => 'table',
            'delivery', 'domicilio', 'despacho' => 'delivery',
            'takeaway', 'takeout', 'pickup', 'to_go', 'llevar', 'recoger' => 'takeout',
            default => $orderType,
        };

        return $query->where('order_type', $canonical);
    }

    /**
     * Scope para búsqueda textual amplia de comandas (número, cliente, mesa o tipo de comanda en español).
     */
    public function scopeSearchOrders($query, string $search)
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);

        // Normalización sin acentos y en minúsculas
        $normalized = mb_strtolower(trim($search), 'UTF-8');
        $unaccented = strtr($normalized, [
            'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u',
            'Á'=>'a', 'É'=>'e', 'Í'=>'i', 'Ó'=>'o', 'Ú'=>'u',
            'ñ'=>'n', 'Ñ'=>'n', 'ü'=>'u', 'Ü'=>'u',
        ]);

        $matchedTypes = [];

        if (str_contains($unaccented, 'domicilio') || str_contains($unaccented, 'despacho') || str_contains($unaccented, 'delivery')) {
            $matchedTypes[] = 'delivery';
        }

        if (str_contains($unaccented, 'para llevar') || str_contains($unaccented, 'llevar') || str_contains($unaccented, 'recoger') || str_contains($unaccented, 'takeout') || str_contains($unaccented, 'takeaway') || str_contains($unaccented, 'pickup') || str_contains($unaccented, 'to_go')) {
            $matchedTypes[] = 'takeout';
        }

        if (str_contains($unaccented, 'salon') || str_contains($unaccented, 'mesa') || str_contains($unaccented, 'table') || str_contains($unaccented, 'dine_in')) {
            $matchedTypes[] = 'table';
        }

        return $query->where(function ($q) use ($escaped, $matchedTypes) {
            $q->whereRaw("order_number LIKE ? ESCAPE '!'", ["%{$escaped}%"])
              ->orWhereRaw("customer_name LIKE ? ESCAPE '!'", ["%{$escaped}%"])
              ->orWhereHas('customer', function ($cq) use ($escaped) {
                  $cq->whereRaw("name LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
              })
              ->orWhereHas('table', function ($tq) use ($escaped) {
                  $tq->whereRaw("name LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
              });

            if (! empty($matchedTypes)) {
                $q->orWhereIn('order_type', array_unique($matchedTypes));
            }
        });
    }
}

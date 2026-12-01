@extends('layouts.app')

@section('title', 'Compra ' . $purchase->purchase_number)

@section('content')
@php
    $badgeStatus = $purchase->payableBadgeStatus();
    $fmtCop = fn ($val) => number_format((float) $val, fmod((float) $val, 1.0) != 0.0 ? 2 : 0, ',', '.');
    $hasActivePayments = $purchase->payments->where('status', 'completed')->isNotEmpty();
@endphp
<div class="container-fluid px-3 px-md-4 py-3">
    {{-- Encabezado --}}
    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3 mb-4">
        <div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <a href="{{ route('purchases.index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-left me-1"></i> Volver
                </a>
                <h3 class="fw-bold mb-0 font-monospace">{{ $purchase->purchase_number }}</h3>
                @if($badgeStatus === 'cancelled')
                    <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle rounded-pill px-3">Anulada</span>
                @elseif($badgeStatus === 'paid')
                    <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3">Pagada</span>
                @elseif($badgeStatus === 'overdue')
                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-3">Vencida</span>
                @elseif($badgeStatus === 'due_soon')
                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-3">Por Vencer</span>
                @elseif($badgeStatus === 'partial')
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill px-3">Abono Parcial</span>
                @else
                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-3">Pendiente</span>
                @endif
            </div>
            <p class="text-muted small mb-0 mt-1">
                Registrada el {{ $purchase->purchase_date->format('d/m/Y H:i') }} por <strong>{{ $purchase->user?->name ?? 'Admin' }}</strong>
            </p>
        </div>

        <div class="d-flex flex-wrap gap-2">
            @if($purchase->status === 'completed' && (float) $purchase->balance > 0)
                <button type="button"
                        class="btn btn-primary rounded-pill px-4 fw-semibold shadow-sm"
                        data-bs-toggle="modal"
                        data-bs-target="#registerPurchasePaymentModal"
                        data-action="{{ route('purchases.payments.store', $purchase) }}"
                        data-purchase-number="{{ $purchase->purchase_number }}"
                        data-supplier-invoice="{{ $purchase->supplier_invoice_number ?: 'S/N' }}"
                        data-supplier-name="{{ $purchase->supplier?->name ?? 'Proveedor' }}"
                        data-balance="{{ (float) $purchase->balance }}">
                    <i class="bi bi-cash-coin me-1"></i> Registrar Pago / Abono
                </button>
            @endif
            <a href="{{ route('purchases.print', $purchase) }}" target="_blank" rel="noopener" class="btn btn-outline-dark rounded-pill px-3">
                <i class="bi bi-printer me-1"></i> Imprimir Carta
            </a>
            @if($purchase->status === 'completed')
                <button type="button" class="btn btn-outline-danger rounded-pill px-3" data-bs-toggle="modal" data-bs-target="#cancelPurchaseModal">
                    <i class="bi bi-x-circle me-1"></i> Anular Compra
                </button>
            @endif
        </div>
    </div>

    {{-- Tarjetas financieras --}}
    <div class="row g-3 mb-4">
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm rounded-4 h-100">
                <div class="card-body p-3">
                    <span class="text-muted small text-uppercase fw-semibold">Total Factura</span>
                    <h4 class="fw-bold font-monospace mt-2 mb-1">${{ $fmtCop($purchase->total) }}</h4>
                    <small class="text-muted">Subtotal ${{ $fmtCop($purchase->subtotal) }} · IVA ${{ $fmtCop($purchase->tax_iva) }}</small>
                </div>
            </div>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm rounded-4 h-100 border-start border-success border-4">
                <div class="card-body p-3">
                    <span class="text-muted small text-uppercase fw-semibold">Total Pagado</span>
                    <h4 class="fw-bold text-success font-monospace mt-2 mb-1">${{ $fmtCop($purchase->paid_amount) }}</h4>
                    <small class="text-muted">{{ $purchase->payments->where('status', 'completed')->count() }} comprobante(s) válido(s)</small>
                </div>
            </div>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm rounded-4 h-100 border-start {{ (float) $purchase->balance > 0 ? 'border-danger' : 'border-secondary' }} border-4">
                <div class="card-body p-3">
                    <span class="text-muted small text-uppercase fw-semibold">Saldo Pendiente</span>
                    <h4 class="fw-bold {{ (float) $purchase->balance > 0 ? 'text-danger' : 'text-muted' }} font-monospace mt-2 mb-1">
                        ${{ $fmtCop($purchase->balance) }}
                    </h4>
                    <small class="text-muted">
                        {{ $purchase->is_credit ? ($purchase->due_date ? 'Vence: ' . $purchase->due_date->format('d/m/Y') : 'Crédito sin fecha fija') : 'Modalidad Contado' }}
                    </small>
                </div>
            </div>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm rounded-4 h-100">
                <div class="card-body p-3">
                    <span class="text-muted small text-uppercase fw-semibold">Proveedor y Costos</span>
                    <div class="fw-bold mt-2 text-truncate">
                        @if($purchase->supplier)
                            <a href="{{ route('suppliers.show', $purchase->supplier) }}" class="text-decoration-none text-dark">
                                {{ $purchase->supplier->name }}
                            </a>
                        @else
                            Proveedor
                        @endif
                    </div>
                    <div class="small text-muted mt-1">
                        Fact Prov: <span class="font-monospace fw-semibold">{{ $purchase->supplier_invoice_number ?: 'S/N' }}</span><br>
                        Política: <strong>{{ $purchase->cost_update_mode_label }}</strong>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if(filled($purchase->notes))
        <div class="alert alert-light border rounded-4 py-2 px-3 small mb-4">
            <strong><i class="bi bi-sticky me-1"></i>Notas de la compra:</strong> {{ $purchase->notes }}
        </div>
    @endif

    {{-- Ítems comprados --}}
    <div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-4">
        <div class="card-header bg-white py-3 px-4 border-bottom">
            <h5 class="fw-bold mb-0"><i class="bi bi-box-seam text-primary me-2"></i>Productos / Insumos Recibidos</h5>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light text-secondary text-uppercase">
                    <tr>
                        <th class="ps-4">Producto / Insumo</th>
                        <th class="text-end">Cantidad</th>
                        <th class="text-end">Costo Unit. Neto</th>
                        <th class="text-center">IVA</th>
                        <th class="text-end">Total Línea</th>
                        <th class="text-end pe-4">Impacto Costo / Venta</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($purchase->items as $item)
                        @php
                            $unitAbbr = match ($item->base_unit) {
                                'gram' => 'g',
                                'milliliter' => 'ml',
                                default => 'und.',
                            };
                        @endphp
                        <tr>
                            <td class="ps-4">
                                <div class="fw-bold">
                                    {{ $item->product_name }}
                                    @if ($item->display_variant_label)
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size: 0.7rem;">Talla: {{ $item->display_variant_label }}</span>
                                    @endif
                                </div>
                                @if($item->product_sku)
                                    <span class="font-monospace text-muted" style="font-size: 0.78rem;">SKU: {{ $item->product_sku }}</span>
                                @endif
                            </td>
                            <td class="text-end font-monospace fw-semibold">
                                {{ \App\Models\Product::formatQuantityValue($item->quantity) }} {{ $unitAbbr }}
                            </td>
                            <td class="text-end font-monospace">${{ $fmtCop($item->unit_cost) }}</td>
                            <td class="text-center">{{ (int) round((float) $item->tax_rate) }}%</td>
                            <td class="text-end font-monospace fw-bold">${{ $fmtCop($item->total_amount) }}</td>
                            <td class="text-end pe-4">
                                @if($item->previous_cost_price !== null && $item->new_cost_price !== null)
                                    <span class="text-muted font-monospace">${{ $fmtCop($item->previous_cost_price) }}</span>
                                    <i class="bi bi-arrow-right mx-1 text-primary"></i>
                                    <strong class="font-monospace">${{ $fmtCop($item->new_cost_price) }}</strong>
                                @endif
                                @if($item->updated_sale_price !== null)
                                    <div class="text-success" style="font-size: 0.78rem;">
                                        Nuevo PVP: <strong>${{ $fmtCop($item->updated_sale_price) }}</strong>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    {{-- Historial de pagos al proveedor --}}
    <div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-4">
        <div class="card-header bg-white py-3 px-4 border-bottom d-flex justify-content-between align-items-center">
            <h5 class="fw-bold mb-0"><i class="bi bi-receipt text-primary me-2"></i>Historial de Pagos y Abonos al Proveedor</h5>
            <span class="badge bg-light text-dark border">{{ $purchase->payments->count() }} registro(s)</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light text-secondary text-uppercase">
                    <tr>
                        <th class="ps-4">Comprobante</th>
                        <th>Fecha</th>
                        <th>Detalle de Pago</th>
                        <th>Registrado Por</th>
                        <th class="text-end">Monto</th>
                        <th class="text-center">Estado</th>
                        <th class="text-end pe-4">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($purchase->payments as $payment)
                        <tr class="{{ $payment->status === 'cancelled' ? 'table-light text-muted' : '' }}">
                            <td class="ps-4 font-monospace fw-bold">
                                {{ $payment->receipt_number }}
                                @if($payment->is_initial_payment)
                                    <span class="badge bg-light text-secondary border ms-1">Inicial</span>
                                @endif
                            </td>
                            <td>{{ $payment->payment_date->format('d/m/Y H:i') }}</td>
                            <td>
                                <div>{{ $payment->paymentSummaryLabel() }}</div>
                                @if($payment->notes)
                                    <small class="text-muted">{{ $payment->notes }}</small>
                                @endif
                            </td>
                            <td>{{ $payment->user?->name ?? 'Admin' }}</td>
                            <td class="text-end font-monospace fw-bold">${{ $fmtCop($payment->amount) }}</td>
                            <td class="text-center">
                                @if($payment->status === 'completed')
                                    <span class="badge bg-success-subtle text-success">Válido</span>
                                @else
                                    <span class="badge bg-secondary-subtle text-secondary">Anulado</span>
                                @endif
                            </td>
                            <td class="text-end pe-4">
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('purchases.payments.receipt', [$purchase, $payment]) }}"
                                       target="_blank" rel="noopener"
                                       class="btn btn-outline-dark btn-sm py-1 px-2" title="Imprimir Recibo 80 mm">
                                        <i class="bi bi-printer"></i>
                                    </a>
                                    @if($payment->status === 'completed' && $purchase->status === 'completed')
                                        <button type="button"
                                                class="btn btn-outline-danger btn-sm py-1 px-2"
                                                title="Anular pago"
                                                data-bs-toggle="modal"
                                                data-bs-target="#cancelPurchasePaymentModal"
                                                data-action="{{ route('purchases.payments.destroy', [$purchase, $payment]) }}"
                                                data-receipt="{{ $payment->receipt_number }}"
                                                data-amount="${{ $fmtCop($payment->amount) }}">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-4 text-muted">
                                No se han registrado pagos para esta factura aún.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Movimientos de Kardex --}}
    <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
        <div class="card-header bg-white py-3 px-4 border-bottom">
            <h5 class="fw-bold mb-0"><i class="bi bi-arrow-left-right text-primary me-2"></i>Trazabilidad Kardex Generada</h5>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 small">
                <thead class="table-light text-secondary">
                    <tr>
                        <th class="ps-4">Fecha</th>
                        <th>Producto</th>
                        <th>Tipo</th>
                        <th class="text-end">Cantidad</th>
                        <th class="ps-3 pe-4">Motivo</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($purchase->inventoryMovements as $mov)
                        <tr>
                            <td class="ps-4">{{ $mov->created_at?->format('d/m/Y H:i') }}</td>
                            <td class="fw-semibold">
                                {{ $mov->product?->name ?? 'Producto' }}
                                @if ($mov->display_variant_label)
                                    <span class="badge bg-light text-dark border ms-1" style="font-size: 0.7rem;">Talla: {{ $mov->display_variant_label }}</span>
                                @endif
                            </td>
                            <td>
                                @if($mov->type === \App\Models\InventoryMovement::TYPE_ENTRY)
                                    <span class="badge bg-success-subtle text-success">Entrada</span>
                                @else
                                    <span class="badge bg-danger-subtle text-danger">Salida (Reverso)</span>
                                @endif
                            </td>
                            <td class="text-end font-monospace">{{ \App\Models\Product::formatQuantityValue($mov->quantity) }}</td>
                            <td class="ps-3 pe-4 text-muted">{{ $mov->reason }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center py-3 text-muted">Sin movimientos en Kardex vinculados.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

{{-- Modal de Confirmación de Anulación --}}
@if($purchase->status === 'completed')
<div class="modal fade" id="cancelPurchaseModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="{{ route('purchases.destroy', $purchase) }}" class="modal-content rounded-4 border-0 shadow">
            @csrf
            @method('DELETE')
            <div class="modal-header border-bottom">
                <h5 class="modal-title fw-bold text-danger">
                    <i class="bi bi-exclamation-triangle me-2"></i>Anular Compra {{ $purchase->purchase_number }}
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                @if($hasActivePayments)
                    <div class="alert alert-warning small mb-0">
                        <i class="bi bi-info-circle-fill me-1"></i>
                        <strong>Acción requerida:</strong> Esta compra tiene pagos o abonos activos. Primero debes anular los comprobantes desde la tabla <strong>Historial de Pagos y Abonos</strong> y luego anular la factura.
                    </div>
                @else
                    <p class="small mb-0">
                        Al anular esta compra se generará automáticamente una salida de reversión en el <strong>Kardex</strong> por todas las cantidades ingresadas (requiere stock suficiente). Esta acción no puede deshacerse.
                    </p>
                @endif
            </div>
            <div class="modal-footer border-top">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cerrar</button>
                <button type="submit" class="btn btn-danger fw-semibold" @disabled($hasActivePayments)>
                    Confirmar Anulación
                </button>
            </div>
        </form>
    </div>
</div>
@endif

@include('purchases.partials.payment-modal')

@if($purchase->status === 'completed')
<div class="modal fade" id="cancelPurchasePaymentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="" id="cancelPurchasePaymentForm" class="modal-content rounded-4 border-0 shadow">
            @csrf
            @method('DELETE')
            <div class="modal-header border-bottom">
                <h5 class="modal-title fw-bold text-danger">
                    <i class="bi bi-exclamation-triangle me-2"></i>Anular Comprobante de Pago
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body small">
                <p class="mb-2">
                    ¿Confirmas la anulación del comprobante <strong class="font-monospace" id="cppModalReceipt">—</strong> por valor de <strong class="font-monospace text-danger" id="cppModalAmount">$0</strong>?
                </p>
                <p class="text-muted mb-0">
                    El monto será descontado del total pagado y volverá al saldo pendiente de la factura de compra.
                </p>
            </div>
            <div class="modal-footer border-top">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cerrar</button>
                <button type="submit" class="btn btn-danger fw-semibold">Confirmar Anulación</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const cancelPayModal = document.getElementById('cancelPurchasePaymentModal');
    if (!cancelPayModal) return;

    const formEl = document.getElementById('cancelPurchasePaymentForm');
    const receiptEl = document.getElementById('cppModalReceipt');
    const amountEl = document.getElementById('cppModalAmount');

    cancelPayModal.addEventListener('show.bs.modal', function (event) {
        const trigger = event.relatedTarget;
        if (!trigger) return;
        formEl.action = trigger.getAttribute('data-action') || '';
        receiptEl.textContent = trigger.getAttribute('data-receipt') || '—';
        amountEl.textContent = trigger.getAttribute('data-amount') || '$0';
    });
});
</script>
@endif
@endsection

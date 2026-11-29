@extends('layouts.app')

@section('title', 'Compras a Proveedores y Cuentas por Pagar')

@section('content')
<div class="container-fluid px-3 px-md-4 py-3">
    {{-- Encabezado --}}
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
        <div>
            <h3 class="fw-bold mb-1">
                <i class="bi bi-bag-check text-primary me-2"></i>Compras a Proveedores y Cuentas por Pagar
            </h3>
            <p class="text-muted small mb-0">
                Ingreso de facturas de mercancía o insumos al Kardex, actualización de costos y control de cartera con proveedores.
            </p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('suppliers.index') }}" class="btn btn-outline-secondary rounded-pill px-3">
                <i class="bi bi-truck me-1"></i> Proveedores
            </a>
            <a href="{{ route('purchases.create') }}" class="btn btn-primary rounded-pill px-4 shadow-sm fw-semibold">
                <i class="bi bi-plus-lg me-1"></i> Nueva Compra
            </a>
        </div>
    </div>

    {{-- Tarjetas KPI de Cuentas por Pagar (CxP) --}}
    <div class="row g-3 mb-4">
        <div class="col-12 col-sm-6 col-xl-3">
            <a href="{{ route('purchases.index', ['payment_status' => 'unpaid']) }}" class="text-decoration-none">
                <div class="card border-0 shadow-sm rounded-4 h-100 border-start border-warning border-4">
                    <div class="card-body p-3">
                        <span class="text-muted small text-uppercase fw-semibold">Saldo Total por Pagar (CxP)</span>
                        <h4 class="fw-bold text-dark mt-2 mb-1 font-monospace">${{ number_format($payablesSummary['total_balance'], 0, ',', '.') }}</h4>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">
                            {{ $payablesSummary['pending_invoices_count'] }} factura(s) · {{ $payablesSummary['suppliers_with_debt_count'] }} proveedor(es)
                        </span>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <a href="{{ route('purchases.index', ['payment_status' => 'overdue']) }}" class="text-decoration-none">
                <div class="card border-0 shadow-sm rounded-4 h-100 border-start border-danger border-4">
                    <div class="card-body p-3">
                        <span class="text-muted small text-uppercase fw-semibold">Facturas Vencidas</span>
                        <h4 class="fw-bold text-danger mt-2 mb-1 font-monospace">${{ number_format($payablesSummary['overdue_balance'], 0, ',', '.') }}</h4>
                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle">
                            {{ $payablesSummary['overdue_count'] }} factura(s) vencida(s)
                        </span>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <a href="{{ route('purchases.index', ['payment_status' => 'due_soon']) }}" class="text-decoration-none">
                <div class="card border-0 shadow-sm rounded-4 h-100 border-start border-info border-4">
                    <div class="card-body p-3">
                        <span class="text-muted small text-uppercase fw-semibold">Por Vencer (Próx. 7 Días)</span>
                        <h4 class="fw-bold text-info-emphasis mt-2 mb-1 font-monospace">${{ number_format($payablesSummary['due_soon_balance'], 0, ',', '.') }}</h4>
                        <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">
                            {{ $payablesSummary['due_soon_count'] }} por vencer
                        </span>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm rounded-4 h-100">
                <div class="card-body p-3 d-flex flex-column justify-content-between">
                    <span class="text-muted small text-uppercase fw-semibold mb-2">Vistas Rápidas</span>
                    <div class="d-flex flex-wrap gap-1">
                        <a href="{{ route('purchases.index') }}" class="btn btn-sm {{ $paymentStatus === 'all' ? 'btn-primary' : 'btn-outline-secondary' }} rounded-pill py-1 px-2">Todas</a>
                        <a href="{{ route('purchases.index', ['payment_status' => 'unpaid']) }}" class="btn btn-sm {{ $paymentStatus === 'unpaid' ? 'btn-warning' : 'btn-outline-secondary' }} rounded-pill py-1 px-2">Por Pagar</a>
                        <a href="{{ route('purchases.index', ['payment_status' => 'overdue']) }}" class="btn btn-sm {{ $paymentStatus === 'overdue' ? 'btn-danger' : 'btn-outline-secondary' }} rounded-pill py-1 px-2">Vencidas</a>
                        <a href="{{ route('purchases.index', ['payment_status' => 'paid']) }}" class="btn btn-sm {{ $paymentStatus === 'paid' ? 'btn-success' : 'btn-outline-secondary' }} rounded-pill py-1 px-2">Pagadas</a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Filtros de búsqueda --}}
    <div class="card border-0 shadow-sm rounded-4 mb-4">
        <div class="card-body p-3">
            <form method="GET" action="{{ route('purchases.index') }}" class="row g-2 align-items-end">
                <div class="col-12 col-md-3">
                    <label class="form-label small fw-semibold mb-1">Buscar</label>
                    <input type="text" name="q" class="form-control form-control-sm" value="{{ $search }}" placeholder="COM-..., Factura proveedor o NIT...">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">Proveedor</label>
                    <select name="supplier_id" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        @foreach($suppliers as $sup)
                            <option value="{{ $sup->id }}" @selected($supplierId == $sup->id)>{{ $sup->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">Estado Pago</label>
                    <select name="payment_status" class="form-select form-select-sm">
                        <option value="all" @selected($paymentStatus === 'all')>Todos</option>
                        <option value="unpaid" @selected($paymentStatus === 'unpaid')>Con Saldo Pendiente</option>
                        <option value="overdue" @selected($paymentStatus === 'overdue')>Vencidas</option>
                        <option value="due_soon" @selected($paymentStatus === 'due_soon')>Por Vencer (7 días)</option>
                        <option value="partial" @selected($paymentStatus === 'partial')>Abono Parcial</option>
                        <option value="pending" @selected($paymentStatus === 'pending')>Pendiente ($0 pagado)</option>
                        <option value="paid" @selected($paymentStatus === 'paid')>Pagadas</option>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">Estado Doc.</label>
                    <select name="status" class="form-select form-select-sm">
                        <option value="all" @selected($status === 'all')>Todos</option>
                        <option value="completed" @selected($status === 'completed')>Activas</option>
                        <option value="cancelled" @selected($status === 'cancelled')>Anuladas</option>
                    </select>
                </div>
                <div class="col-6 col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm flex-grow-1 fw-semibold">
                        <i class="bi bi-funnel me-1"></i>Filtrar
                    </button>
                    <a href="{{ route('purchases.index') }}" class="btn btn-outline-secondary btn-sm" title="Limpiar filtros">
                        <i class="bi bi-arrow-counterclockwise"></i>
                    </a>
                </div>
            </form>
        </div>
    </div>

    {{-- Tarjetas móviles (Table-to-Card < 768px) --}}
    <div class="d-md-none d-flex flex-column gap-3">
        @forelse($purchases as $purchase)
            @php $badgeStatus = $purchase->payableBadgeStatus(); @endphp
            <div class="card card-custom p-3 {{ $purchase->status === 'cancelled' ? 'bg-light text-muted' : 'bg-white' }}">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                    <div>
                        <a href="{{ route('purchases.show', $purchase) }}" class="fw-bold font-monospace text-decoration-none fs-6">
                            {{ $purchase->purchase_number }}
                        </a>
                        <div class="small text-muted">{{ $purchase->purchase_date->format('d/m/Y H:i') }}</div>
                    </div>
                    @if($badgeStatus === 'cancelled')
                        <span class="badge bg-secondary-subtle text-secondary">Anulada</span>
                    @elseif($badgeStatus === 'paid')
                        <span class="badge bg-success-subtle text-success">Pagada</span>
                    @elseif($badgeStatus === 'overdue')
                        <span class="badge bg-danger-subtle text-danger">Vencida</span>
                    @elseif($badgeStatus === 'due_soon')
                        <span class="badge bg-warning-subtle text-warning-emphasis">Por Vencer</span>
                    @elseif($badgeStatus === 'partial')
                        <span class="badge bg-primary-subtle text-primary">Abono Parcial</span>
                    @else
                        <span class="badge bg-warning-subtle text-warning-emphasis">Pendiente</span>
                    @endif
                </div>

                <div class="mb-2 small">
                    <div class="fw-semibold text-dark">{{ $purchase->supplier?->name ?? 'Proveedor' }}</div>
                    <div class="text-muted">
                        Fact. Prov.: <span class="font-monospace">{{ $purchase->supplier_invoice_number ?: 'S/N' }}</span>
                        · {{ $purchase->is_credit ? 'Crédito' : 'Contado' }}
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center bg-light rounded-3 p-2 border mb-2 small">
                    <div>
                        <span class="text-muted d-block">Total</span>
                        <strong class="font-monospace">${{ number_format((float) $purchase->total, 0, ',', '.') }}</strong>
                    </div>
                    <div class="text-end">
                        <span class="text-muted d-block">Saldo Pendiente</span>
                        <strong class="font-monospace {{ (float) $purchase->balance > 0 ? 'text-danger' : 'text-success' }}">
                            ${{ number_format((float) $purchase->balance, 0, ',', '.') }}
                        </strong>
                    </div>
                </div>

                <div class="d-flex gap-2">
                    <a href="{{ route('purchases.show', $purchase) }}" class="btn btn-outline-secondary btn-sm flex-grow-1 py-2 fw-semibold">
                        <i class="bi bi-eye me-1"></i>Ver Detalle
                    </a>
                    @if($purchase->status === 'completed' && (float) $purchase->balance > 0)
                        <button type="button"
                                class="btn btn-primary btn-sm py-2 px-3 fw-semibold"
                                data-bs-toggle="modal"
                                data-bs-target="#registerPurchasePaymentModal"
                                data-action="{{ route('purchases.payments.store', $purchase) }}"
                                data-purchase-number="{{ $purchase->purchase_number }}"
                                data-supplier-invoice="{{ $purchase->supplier_invoice_number ?: 'S/N' }}"
                                data-supplier-name="{{ $purchase->supplier?->name ?? 'Proveedor' }}"
                                data-balance="{{ (float) $purchase->balance }}">
                            <i class="bi bi-cash-coin me-1"></i>Pagar
                        </button>
                    @endif
                </div>
            </div>
        @empty
            <div class="card card-custom p-4 text-center text-muted small">
                No se encontraron compras registradas con los filtros actuales.
            </div>
        @endforelse
        @if($purchases->hasPages())
            <div class="mt-1">{{ $purchases->links() }}</div>
        @endif
    </div>

    {{-- Tabla Principal (Desktop >= 768px) --}}
    <div class="card border-0 shadow-sm rounded-4 overflow-hidden d-none d-md-block">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light text-secondary small text-uppercase">
                    <tr>
                        <th class="ps-4">N° Compra</th>
                        <th>Fecha / Venc.</th>
                        <th>Proveedor / Factura</th>
                        <th>Modalidad</th>
                        <th class="text-end">Total</th>
                        <th class="text-end">Pagado</th>
                        <th class="text-end">Saldo</th>
                        <th class="text-center">Estado</th>
                        <th class="text-end pe-4">Acciones</th>
                    </tr>
                </thead>
                <tbody class="small">
                    @forelse($purchases as $purchase)
                        @php
                            $badgeStatus = $purchase->payableBadgeStatus();
                        @endphp
                        <tr class="{{ $purchase->status === 'cancelled' ? 'table-light text-muted' : '' }}">
                            <td class="ps-4">
                                <a href="{{ route('purchases.show', $purchase) }}" class="fw-bold font-monospace text-decoration-none">
                                    {{ $purchase->purchase_number }}
                                </a>
                            </td>
                            <td>
                                <div class="fw-semibold">{{ $purchase->purchase_date->format('d/m/Y H:i') }}</div>
                                @if($purchase->is_credit && $purchase->due_date)
                                    <div class="text-muted" style="font-size: 0.78rem;">
                                        Vence: <strong class="{{ $purchase->isOverdue() ? 'text-danger' : '' }}">{{ $purchase->due_date->format('d/m/Y') }}</strong>
                                    </div>
                                @endif
                            </td>
                            <td>
                                @if($purchase->supplier)
                                    <a href="{{ route('suppliers.show', $purchase->supplier) }}" class="fw-semibold text-dark text-decoration-none">
                                        {{ $purchase->supplier->name }}
                                    </a>
                                @else
                                    <span class="text-muted">Proveedor</span>
                                @endif
                                <div class="text-muted" style="font-size: 0.78rem;">
                                    Fact: <span class="font-monospace">{{ $purchase->supplier_invoice_number ?: 'S/N' }}</span>
                                </div>
                            </td>
                            <td>
                                @if($purchase->is_credit)
                                    <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Crédito</span>
                                @else
                                    <span class="badge bg-light text-dark border">Contado</span>
                                @endif
                            </td>
                            <td class="text-end fw-bold font-monospace">${{ number_format((float) $purchase->total, 0, ',', '.') }}</td>
                            <td class="text-end font-monospace text-success">${{ number_format((float) $purchase->paid_amount, 0, ',', '.') }}</td>
                            <td class="text-end fw-bold font-monospace {{ (float) $purchase->balance > 0 ? 'text-danger' : 'text-muted' }}">
                                ${{ number_format((float) $purchase->balance, 0, ',', '.') }}
                            </td>
                            <td class="text-center">
                                @if($badgeStatus === 'cancelled')
                                    <span class="badge bg-secondary-subtle text-secondary">Anulada</span>
                                @elseif($badgeStatus === 'paid')
                                    <span class="badge bg-success-subtle text-success">Pagada</span>
                                @elseif($badgeStatus === 'overdue')
                                    <span class="badge bg-danger-subtle text-danger">Vencida</span>
                                @elseif($badgeStatus === 'due_soon')
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Por Vencer</span>
                                @elseif($badgeStatus === 'partial')
                                    <span class="badge bg-primary-subtle text-primary">Abono Parcial</span>
                                @else
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Pendiente</span>
                                @endif
                            </td>
                            <td class="text-end pe-4">
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('purchases.show', $purchase) }}" class="btn btn-outline-secondary btn-sm py-1 px-2" title="Ver detalle">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                    @if($purchase->status === 'completed' && (float) $purchase->balance > 0)
                                        <button type="button"
                                                class="btn btn-outline-primary btn-sm py-1 px-2"
                                                title="Registrar pago / abono"
                                                data-bs-toggle="modal"
                                                data-bs-target="#registerPurchasePaymentModal"
                                                data-action="{{ route('purchases.payments.store', $purchase) }}"
                                                data-purchase-number="{{ $purchase->purchase_number }}"
                                                data-supplier-invoice="{{ $purchase->supplier_invoice_number ?: 'S/N' }}"
                                                data-supplier-name="{{ $purchase->supplier?->name ?? 'Proveedor' }}"
                                                data-balance="{{ (float) $purchase->balance }}">
                                            <i class="bi bi-cash-coin"></i>
                                        </button>
                                    @endif
                                    <a href="{{ route('purchases.print', $purchase) }}" target="_blank" rel="noopener" class="btn btn-outline-dark btn-sm py-1 px-2" title="Imprimir comprobante Carta">
                                        <i class="bi bi-printer"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="text-center py-5 text-muted">
                                <i class="bi bi-bag-x fs-2 d-block mb-2 opacity-50"></i>
                                No se encontraron compras registradas con los filtros actuales.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($purchases->hasPages())
            <div class="card-footer bg-white border-top py-3 px-4">
                {{ $purchases->links() }}
            </div>
        @endif
    </div>
</div>

@include('purchases.partials.payment-modal')
@endsection

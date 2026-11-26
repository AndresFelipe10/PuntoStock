@extends('layouts.app')

@section('title', 'Reporte de Ventas')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-3">
    <div>
        <h3 class="fw-bold mb-1">Reporte de Ventas</h3>
        <p class="text-muted small mb-0">Desempeño comercial y análisis de transacciones en <strong>{{ $currentBusiness->name }}</strong>.</p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('reports.sales', array_merge(request()->all(), ['export' => 'csv'])) }}" class="btn btn-outline-success rounded-pill px-4 fw-semibold shadow-sm">
            <i class="bi bi-file-earmark-excel me-1"></i> Exportar a CSV
        </a>
    </div>
</div>

{{-- Pestañas de Reportes --}}
<ul class="nav nav-pills mb-4 gap-2">
    <li class="nav-item">
        <a class="nav-link rounded-pill px-4 {{ request()->routeIs('reports.index') ? 'active' : 'bg-white text-secondary shadow-sm' }}" href="{{ route('reports.index') }}">
            <i class="bi bi-grid me-1"></i> Centro
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link rounded-pill px-4 {{ request()->routeIs('reports.sales') ? 'active' : 'bg-white text-secondary shadow-sm' }}" href="{{ route('reports.sales') }}">
            <i class="bi bi-graph-up-arrow me-1"></i> Ventas
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link rounded-pill px-4 {{ request()->routeIs('reports.inventory') ? 'active' : 'bg-white text-secondary shadow-sm' }}" href="{{ route('reports.inventory') }}">
            <i class="bi bi-boxes me-1"></i> Valoración Inventario
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link rounded-pill px-4 {{ request()->routeIs('reports.top-products') ? 'active' : 'bg-white text-secondary shadow-sm' }}" href="{{ route('reports.top-products') }}">
            <i class="bi bi-trophy me-1"></i> Top Productos
        </a>
    </li>
</ul>

{{-- Tarjetas KPI --}}
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm">
            <span class="text-muted small fw-semibold text-uppercase">{{ ($returns_count ?? 0) > 0 ? 'Ingresos Netos (Post-NC)' : 'Ingresos Totales' }}</span>
            <h3 class="fw-bold mb-0 mt-1 text-success">${{ number_format($total_revenue, 0, ',', '.') }}</h3>
            <small class="text-muted">
                {{ $sales_count }} {{ $sales_count === 1 ? 'venta' : 'ventas' }}
                @if (($returns_count ?? 0) > 0)
                    · {{ $returns_count }} NC (-${{ number_format($net_returns_impact ?? 0, 0, ',', '.') }})
                @else
                    en el período
                @endif
            </small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm">
            <span class="text-muted small fw-semibold text-uppercase">Ticket Promedio</span>
            <h3 class="fw-bold mb-0 mt-1 text-primary">${{ number_format($average_ticket, 0, ',', '.') }}</h3>
            <small class="text-muted">Monto promedio por factura</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm">
            <span class="text-muted small fw-semibold text-uppercase">Descuentos Otorgados</span>
            <h3 class="fw-bold mb-0 mt-1 text-dark">${{ number_format($total_discounts, 0, ',', '.') }}</h3>
            <small class="text-muted">Total rebajas aplicadas</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm">
            <span class="text-muted small fw-semibold text-uppercase">Transacciones</span>
            <h3 class="fw-bold mb-0 mt-1 text-info">{{ $sales_count }}</h3>
            <small class="text-muted">Ventas completadas</small>
        </div>
    </div>
</div>

@if($currentBusiness->isRestaurant() || ($total_tips ?? 0) > 0 || ($total_taxes ?? 0) > 0)
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-6">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-success">
            <span class="text-muted small fw-semibold text-uppercase">Propinas del Período</span>
            <h3 class="fw-bold mb-0 mt-1 text-success">${{ number_format($total_tips ?? 0, 0, ',', '.') }}</h3>
            <small class="text-muted">Fondo de servicio voluntario recaudado</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-6">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-primary">
            <span class="text-muted small fw-semibold text-uppercase">Impuesto al Consumo (INC)</span>
            <h3 class="fw-bold mb-0 mt-1 text-primary">${{ number_format($total_taxes ?? 0, 0, ',', '.') }}</h3>
            <small class="text-muted">Impuesto al consumo liquidado</small>
        </div>
    </div>
</div>
@endif

@if(!empty($is_vat_responsible) || ($total_tax_iva ?? 0) > 0)
@php
    $fmtCop = fn($val) => number_format((float) $val, fmod((float) $val, 1.0) != 0.0 ? 2 : 0, ',', '.');
@endphp
<div class="row g-3 mb-4">
    <div class="col-lg-4">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-primary">
            <span class="text-muted small fw-semibold text-uppercase">IVA Generado</span>
            <h3 class="fw-bold mb-0 mt-1 text-primary">${{ $fmtCop($total_tax_iva ?? 0) }}</h3>
            <small class="text-muted">Base Gravable: <strong>${{ $fmtCop($total_tax_base ?? 0) }}</strong></small>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-receipt-cutoff text-primary me-1"></i> Resumen de IVA por Tarifa (Contador / DIAN)</h6>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">Responsable de IVA</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light small">
                        <tr>
                            <th>Tarifa</th>
                            <th class="text-end">Base Gravable</th>
                            <th class="text-end">IVA Generado</th>
                            <th class="text-end">Total</th>
                        </tr>
                    </thead>
                    <tbody class="small">
                        @forelse(($iva_breakdown ?? []) as $row)
                            <tr>
                                <td class="fw-semibold">{{ $row['label'] }}</td>
                                <td class="text-end font-monospace">${{ $fmtCop($row['base_amount']) }}</td>
                                <td class="text-end font-monospace text-primary fw-semibold">${{ $fmtCop($row['tax_amount']) }}</td>
                                <td class="text-end font-monospace fw-bold">${{ $fmtCop($row['gross_total']) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="text-center text-muted py-2">Sin movimientos discriminados de IVA en el período.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endif

{{-- Filtros --}}
<div class="card card-custom p-3 bg-white mb-4 border-0 shadow-sm">
    <form method="GET" action="{{ route('reports.sales') }}" class="row g-2 align-items-center">
        <div class="col-md-3">
            <label for="date_from" class="form-label small text-muted mb-1">Desde</label>
            <input type="date" id="date_from" name="date_from" class="form-control" value="{{ $date_from }}">
        </div>
        <div class="col-md-3">
            <label for="date_to" class="form-label small text-muted mb-1">Hasta</label>
            <input type="date" id="date_to" name="date_to" class="form-control" value="{{ $date_to }}">
        </div>
        <div class="col-md-2">
            <label for="sale_mode" class="form-label small text-muted mb-1">Modalidad</label>
            <select id="sale_mode" name="sale_mode" class="form-select">
                <option value="">Todas</option>
                <option value="cash_sale" {{ ($selected_sale_mode ?? '') === 'cash_sale' ? 'selected' : '' }}>Contado</option>
                <option value="credit" {{ ($selected_sale_mode ?? '') === 'credit' ? 'selected' : '' }}>Crédito</option>
            </select>
        </div>
        <div class="col-md-2">
            <label for="payment_method" class="form-label small text-muted mb-1">Método</label>
            <select id="payment_method" name="payment_method" class="form-select">
                <option value="">Todos</option>
                <option value="cash" {{ $selected_payment_method === 'cash' ? 'selected' : '' }}>Efectivo</option>
                <option value="transfer" {{ $selected_payment_method === 'transfer' ? 'selected' : '' }}>Transferencia</option>
                <option value="card" {{ $selected_payment_method === 'card' ? 'selected' : '' }}>Tarjeta</option>
                <option value="other" {{ $selected_payment_method === 'other' ? 'selected' : '' }}>Otro</option>
                <option value="mixed" {{ $selected_payment_method === 'mixed' ? 'selected' : '' }}>Mixto</option>
                <option value="credit" {{ $selected_payment_method === 'credit' ? 'selected' : '' }}>Crédito</option>
            </select>
        </div>
        <div class="col-md-2">
            <label for="customer_id" class="form-label small text-muted mb-1">Cliente</label>
            <select id="customer_id" name="customer_id" class="form-select">
                <option value="">Todos</option>
                @foreach($customers as $c)
                    <option value="{{ $c->id }}" {{ (string)$selected_customer_id === (string)$c->id ? 'selected' : '' }}>
                        {{ $c->name }}
                    </option>
                @endforeach
            </select>
        </div>
        <div class="col-md-12 col-lg-2 d-flex align-items-end gap-2 pt-3">
            <button type="submit" class="btn btn-primary rounded-pill flex-grow-1 fw-semibold">
                <i class="bi bi-funnel me-1"></i> Filtrar
            </button>
            @if(request()->has('date_from') || request()->has('payment_method') || request()->has('customer_id') || request()->has('sale_mode'))
                <a href="{{ route('reports.sales') }}" class="btn btn-light rounded-pill text-secondary" title="Limpiar"><i class="bi bi-x-lg"></i></a>
            @endif
        </div>
    </form>
</div>

{{-- Tabla de Ventas --}}
<div class="card card-custom p-0 bg-white border-0 shadow-sm overflow-hidden">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th class="ps-4">Factura</th>
                    <th>Fecha</th>
                    <th>Cliente</th>
                    <th>Vendedor</th>
                    <th class="text-center">Método</th>
                    <th class="text-end">Subtotal</th>
                    <th class="text-end">Descuento</th>
                    <th class="text-end">Saldo Pend.</th>
                    <th class="text-end pe-4">Total</th>
                </tr>
            </thead>
            <tbody>
                @forelse($sales as $sale)
                    <tr>
                        <td class="ps-4 fw-bold">
                            <a href="{{ route('sales.show', $sale) }}" class="text-decoration-none text-primary">
                                {{ $sale->invoice_number }}
                            </a>
                            @if($sale->is_credit)
                                @php $cBadge = $sale->creditBadgeStatus(); @endphp
                                <div class="mt-1">
                                    <span class="badge {{ $cBadge === 'paid' ? 'bg-success-subtle text-success' : ($cBadge === 'overdue' ? 'bg-danger-subtle text-danger' : 'bg-warning-subtle text-warning-emphasis') }} border" style="font-size: 0.7rem;">
                                        Crédito · {{ $cBadge === 'paid' ? 'Saldada' : ($cBadge === 'overdue' ? 'Vencida' : ($sale->payment_status === 'partial' ? 'Parcial' : 'Pendiente')) }}
                                    </span>
                                </div>
                            @endif
                        </td>
                        <td class="text-muted small">
                            {{ $sale->sale_date->format('d/m/Y H:i') }}
                        </td>
                        <td>
                            @if($sale->customer)
                                <span class="fw-semibold text-dark">{{ $sale->customer->name }}</span>
                            @else
                                <span class="text-muted fst-italic">Consumidor Final</span>
                            @endif
                        </td>
                        <td class="text-muted small">{{ $sale->user ? $sale->user->name : 'N/A' }}</td>
                        <td class="text-center">
                            @php
                                $methods = ['cash' => 'Efectivo', 'transfer' => 'Transf.', 'card' => 'Tarjeta', 'other' => 'Otro', 'mixed' => 'Mixto', 'credit' => 'Crédito'];
                            @endphp
                            <span class="badge bg-light text-dark border">
                                {{ $methods[$sale->payment_method] ?? $sale->payment_method }}
                            </span>
                        </td>
                        <td class="text-end text-muted">${{ number_format($sale->subtotal, 0, ',', '.') }}</td>
                        <td class="text-end text-muted">
                            @if($sale->discount > 0)
                                {{ number_format($sale->discount_percentage, 1) }}% (${{ number_format($sale->discount, 0, ',', '.') }})
                            @else
                                $0
                            @endif
                        </td>
                        <td class="text-end font-monospace {{ ($sale->is_credit && (float) ($sale->balance ?? 0) > 0) ? 'text-danger fw-semibold' : 'text-muted' }}">
                            ${{ number_format($sale->is_credit ? ($sale->balance ?? 0) : 0, 0, ',', '.') }}
                        </td>
                        <td class="text-end pe-4 fw-bold text-dark">${{ number_format($sale->total, 0, ',', '.') }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="text-center py-5 text-muted">
                            <i class="bi bi-cart-x fs-1 d-block mb-2 text-secondary opacity-50"></i>
                            No se encontraron ventas para el período o filtros seleccionados.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection

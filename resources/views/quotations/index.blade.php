@extends('layouts.app')

@section('title', 'Cotizaciones')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h3 class="fw-bold mb-1"><i class="bi bi-file-earmark-text text-primary me-2"></i>Cotizaciones y Proformas</h3>
        <p class="text-muted small mb-0">Presupuestos comerciales convertibles a venta en 1 clic para <strong>{{ $currentBusiness->name }}</strong>.</p>
    </div>
    <a href="{{ route('quotations.create') }}" class="btn btn-primary rounded-pill px-4 fw-semibold shadow-sm" style="min-height: 44px; display: inline-flex; align-items: center;">
        <i class="bi bi-plus-circle me-2"></i> Nueva Cotización
    </a>
</div>

{{-- Tarjetas KPI --}}
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-primary">
            <span class="text-muted small fw-semibold text-uppercase">Cotizaciones Vigentes</span>
            <h3 class="fw-bold mb-0 mt-1 text-primary">{{ $kpis['active_count'] }}</h3>
            <small class="text-muted">Pendientes dentro de vigencia</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-info">
            <span class="text-muted small fw-semibold text-uppercase">Monto Cotizado Vigente</span>
            <h3 class="fw-bold mb-0 mt-1 text-info">${{ number_format($kpis['active_total'], 0, ',', '.') }}</h3>
            <small class="text-muted">Potencial de cierre comercial</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-success">
            <span class="text-muted small fw-semibold text-uppercase">Convertidas este Mes</span>
            <h3 class="fw-bold mb-0 mt-1 text-success">{{ $kpis['converted_month_count'] }}</h3>
            <small class="text-muted">Pasadas a factura de venta</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-warning">
            <span class="text-muted small fw-semibold text-uppercase">Cotizaciones Vencidas</span>
            <h3 class="fw-bold mb-0 mt-1 text-warning-emphasis">{{ $kpis['expired_count'] }}</h3>
            <small class="text-muted">Sin convertir tras fecha límite</small>
        </div>
    </div>
</div>

{{-- Filtros --}}
<div class="card card-custom p-3 bg-white mb-4">
    <form method="GET" action="{{ route('quotations.index') }}" class="row g-2 align-items-center">
        <div class="col-md-5">
            <div class="input-group">
                <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-search"></i></span>
                <input type="text" name="search" class="form-control border-start-0 ps-0"
                       placeholder="Buscar por número COT, cliente o documento..." value="{{ $search }}">
            </div>
        </div>
        <div class="col-md-4">
            <select name="status" class="form-select">
                <option value="">Todos los estados</option>
                <option value="pending" {{ $selectedStatus === 'pending' ? 'selected' : '' }}>Vigentes</option>
                <option value="converted" {{ $selectedStatus === 'converted' ? 'selected' : '' }}>Convertidas a Venta</option>
                <option value="expired" {{ $selectedStatus === 'expired' ? 'selected' : '' }}>Vencidas</option>
                <option value="cancelled" {{ $selectedStatus === 'cancelled' ? 'selected' : '' }}>Anuladas</option>
            </select>
        </div>
        <div class="col-md-3 d-flex gap-2">
            <button type="submit" class="btn btn-outline-primary rounded-pill flex-grow-1 fw-semibold">Filtrar</button>
            @if ($search || $selectedStatus)
                <a href="{{ route('quotations.index') }}" class="btn btn-light rounded-pill px-3" title="Limpiar"><i class="bi bi-x-lg"></i></a>
            @endif
        </div>
    </form>
</div>

{{-- Tabla Escritorio --}}
<div class="card card-custom p-0 bg-white overflow-hidden d-none d-md-block">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light small text-uppercase text-muted">
                <tr>
                    <th class="ps-4">Cotización</th>
                    <th>Fecha</th>
                    <th>Vigencia</th>
                    <th>Cliente</th>
                    <th>Vendedor</th>
                    <th class="text-center">Estado</th>
                    <th class="text-end">Total</th>
                    <th class="text-end pe-4">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($quotations as $q)
                    @php $dStatus = $q->displayStatus(); @endphp
                    <tr>
                        <td class="ps-4">
                            <a href="{{ route('quotations.show', $q) }}" class="fw-bold text-primary text-decoration-none font-monospace">
                                {{ $q->quotation_number }}
                            </a>
                            @if ($q->convertedSale)
                                <div class="small text-muted font-monospace">&rarr; {{ $q->convertedSale->invoice_number }}</div>
                            @endif
                        </td>
                        <td class="small text-muted">{{ $q->quotation_date->format('d/m/Y H:i') }}</td>
                        <td class="small">{{ $q->valid_until->format('d/m/Y') }}</td>
                        <td class="fw-semibold text-dark">{{ $q->display_customer_name }}</td>
                        <td class="small text-muted">{{ $q->user?->name ?? 'N/A' }}</td>
                        <td class="text-center">
                            @if ($dStatus === 'converted')
                                <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill">Convertida</span>
                            @elseif ($dStatus === 'cancelled')
                                <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill">Anulada</span>
                            @elseif ($dStatus === 'expired')
                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill">Vencida</span>
                            @else
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill">Vigente</span>
                            @endif
                        </td>
                        <td class="text-end font-monospace fw-bold">${{ number_format($q->total, 0, ',', '.') }}</td>
                        <td class="text-end pe-4">
                            <div class="d-inline-flex gap-1">
                                <a href="{{ route('quotations.show', $q) }}" class="btn btn-sm btn-outline-primary rounded-pill px-3" title="Ver y convertir">
                                    <i class="bi bi-eye me-1"></i> Ver
                                </a>
                                <a href="{{ route('quotations.print', $q) }}" target="_blank" class="btn btn-sm btn-outline-secondary rounded-pill px-2.5" title="Imprimir Carta">
                                    <i class="bi bi-printer"></i>
                                </a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center py-5 text-muted">
                            <i class="bi bi-file-earmark-text display-4 d-block mb-2 opacity-50"></i>
                            No hay cotizaciones registradas con los filtros actuales.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($quotations->hasPages())
        <div class="p-3 border-top">{{ $quotations->links() }}</div>
    @endif
</div>

{{-- Lista Móvil --}}
<div class="d-md-none d-flex flex-column gap-3">
    @forelse ($quotations as $q)
        @php $dStatus = $q->displayStatus(); @endphp
        <div class="card card-custom p-3 bg-white">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="font-monospace fw-bold text-primary">{{ $q->quotation_number }}</span>
                <span class="badge rounded-pill {{ $dStatus === 'converted' ? 'bg-success-subtle text-success' : ($dStatus === 'cancelled' ? 'bg-danger-subtle text-danger' : ($dStatus === 'expired' ? 'bg-warning-subtle text-warning-emphasis' : 'bg-primary-subtle text-primary')) }}">
                    {{ $dStatus === 'converted' ? 'Convertida' : ($dStatus === 'cancelled' ? 'Anulada' : ($dStatus === 'expired' ? 'Vencida' : 'Vigente')) }}
                </span>
            </div>
            <div class="fw-semibold text-dark mb-1">{{ $q->display_customer_name }}</div>
            <div class="small text-muted mb-2">Vigencia: {{ $q->valid_until->format('d/m/Y') }}</div>
            <div class="d-flex justify-content-between align-items-center pt-2 border-top">
                <span class="fs-5 fw-bold font-monospace">${{ number_format($q->total, 0, ',', '.') }}</span>
                <a href="{{ route('quotations.show', $q) }}" class="btn btn-primary btn-sm rounded-pill px-3" style="min-height: 40px; display: inline-flex; align-items: center;">
                    Ver Proforma
                </a>
            </div>
        </div>
    @empty
        <div class="card card-custom p-4 text-center text-muted">No hay cotizaciones registradas.</div>
    @endforelse
    @if ($quotations->hasPages())
        <div class="mt-2">{{ $quotations->links() }}</div>
    @endif
</div>
@endsection

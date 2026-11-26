@extends('layouts.app')

@section('title', 'Cartera — Cuentas por Cobrar')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h3 class="fw-bold mb-1">
            <i class="bi bi-journal-text text-primary me-2"></i>Cartera (Cuentas por Cobrar)
        </h3>
        <p class="text-muted small mb-0">Seguimiento de ventas a crédito, abonos y cobranza de <strong>{{ $business->name }}</strong>.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('sales.create') }}" class="btn btn-primary rounded-pill px-4 fw-semibold shadow-sm">
            <i class="bi bi-cart-plus me-1"></i> Nueva Venta
        </a>
        <a href="{{ route('reports.cash-register') }}" class="btn btn-outline-secondary rounded-pill px-3">
            <i class="bi bi-cash-coin me-1"></i> Cuadre de Caja
        </a>
    </div>
</div>

@if (session('last_credit_payment_id'))
    <div class="alert alert-info border border-info-subtle d-flex justify-content-between align-items-center flex-wrap gap-2 rounded-3 mb-4">
        <div>
            <i class="bi bi-printer-fill me-2"></i>
            ¿Deseas imprimir el comprobante térmico del abono recién registrado?
        </div>
        <a href="{{ route('receivables.payments.print-receipt', session('last_credit_payment_id')) }}" target="_blank" class="btn btn-info btn-sm text-white fw-semibold rounded-pill px-3">
            <i class="bi bi-receipt me-1"></i> Imprimir Recibo (80 mm)
        </a>
    </div>
@endif

{{-- 4 KPIs de Cartera --}}
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-primary">
            <span class="text-muted small fw-semibold text-uppercase">Total Cartera Activa</span>
            <h3 class="fw-bold mb-0 mt-1 text-primary">${{ number_format($summary['total_active_balance'], 0, ',', '.') }}</h3>
            <small class="text-muted">{{ $summary['active_credit_sales_count'] }} {{ $summary['active_credit_sales_count'] === 1 ? 'factura pendiente' : 'facturas pendientes' }}</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-danger">
            <span class="text-muted small fw-semibold text-uppercase">Cartera Vencida</span>
            <h3 class="fw-bold mb-0 mt-1 text-danger">${{ number_format($summary['overdue_balance'], 0, ',', '.') }}</h3>
            <small class="text-muted">{{ $summary['overdue_count'] }} {{ $summary['overdue_count'] === 1 ? 'factura vencida' : 'facturas vencidas' }}</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-warning">
            <span class="text-muted small fw-semibold text-uppercase">Por Vencer (7 días)</span>
            <h3 class="fw-bold mb-0 mt-1 text-warning-emphasis">${{ number_format($summary['due_soon_balance'], 0, ',', '.') }}</h3>
            <small class="text-muted">{{ $summary['due_soon_count'] }} {{ $summary['due_soon_count'] === 1 ? 'factura próxima' : 'facturas próximas' }}</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-success">
            <span class="text-muted small fw-semibold text-uppercase">Recaudado este Mes</span>
            <h3 class="fw-bold mb-0 mt-1 text-success">${{ number_format($summary['collected_this_month'], 0, ',', '.') }}</h3>
            <small class="text-muted">En abonos de cartera</small>
        </div>
    </div>
</div>

{{-- Barra de filtros y vista --}}
<div class="card card-custom p-3 bg-white border-0 shadow-sm mb-4">
    <form method="GET" action="{{ route('receivables.index') }}" class="row g-2 align-items-end">
        <div class="col-md-4">
            <label for="search" class="form-label small fw-semibold text-muted mb-1">Buscar factura o cliente</label>
            <div class="input-group input-group-sm">
                <span class="input-group-text bg-light"><i class="bi bi-search text-muted"></i></span>
                <input type="text" id="search" name="search" class="form-control" value="{{ $search }}" placeholder="VTA-..., nombre, cédula o teléfono">
            </div>
        </div>
        <div class="col-md-3">
            <label for="status" class="form-label small fw-semibold text-muted mb-1">Estado de Cartera</label>
            <select id="status" name="status" class="form-select form-select-sm">
                <option value="pending_all" {{ $statusFilter === 'pending_all' ? 'selected' : '' }}>Todas pendientes</option>
                <option value="overdue" {{ $statusFilter === 'overdue' ? 'selected' : '' }}>Vencidas</option>
                <option value="due_soon" {{ $statusFilter === 'due_soon' ? 'selected' : '' }}>Por vencer (7 días)</option>
                <option value="current" {{ $statusFilter === 'current' ? 'selected' : '' }}>Al día</option>
                <option value="paid" {{ $statusFilter === 'paid' ? 'selected' : '' }}>Saldadas</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold text-muted mb-1 d-block">Vista</label>
            <div class="btn-group btn-group-sm w-100" role="group">
                <input type="radio" class="btn-check" name="view" id="viewInvoices" value="invoices" {{ $viewMode === 'invoices' ? 'checked' : '' }} onchange="this.form.submit()">
                <label class="btn btn-outline-primary" for="viewInvoices"><i class="bi bi-receipt me-1"></i>Por Facturas</label>
                <input type="radio" class="btn-check" name="view" id="viewCustomers" value="customers" {{ $viewMode === 'customers' ? 'checked' : '' }} onchange="this.form.submit()">
                <label class="btn btn-outline-primary" for="viewCustomers"><i class="bi bi-people me-1"></i>Por Cliente</label>
            </div>
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-primary btn-sm flex-grow-1 fw-semibold">Filtrar</button>
            @if ($search !== '' || $statusFilter !== 'pending_all')
                <a href="{{ route('receivables.index', ['view' => $viewMode]) }}" class="btn btn-light btn-sm border" title="Limpiar"><i class="bi bi-x-lg"></i></a>
            @endif
        </div>
    </form>
</div>

@if ($viewMode === 'customers')
    {{-- Resumen por Cliente --}}
    <div class="card card-custom p-0 bg-white overflow-hidden">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr class="small text-uppercase text-muted">
                        <th class="ps-4">Cliente</th>
                        <th class="text-center">Facturas</th>
                        <th class="text-center">Próx. Vencimiento</th>
                        <th class="text-end">Saldo Vencido</th>
                        <th class="text-end">Saldo Total</th>
                        <th class="text-end pe-4">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($customerSummaries as $row)
                        @php $c = $row['customer']; @endphp
                        <tr>
                            <td class="ps-4">
                                <a href="{{ route('receivables.customer', $c) }}" class="fw-semibold text-decoration-none text-dark">{{ $c->name }}</a>
                                <div class="small text-muted font-monospace">
                                    {{ $c->document ?? 'Sin documento' }}
                                    @if ($c->phone) · {{ $c->phone }} @endif
                                </div>
                            </td>
                            <td class="text-center">
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill">{{ $row['invoices_count'] }}</span>
                            </td>
                            <td class="text-center small">
                                {{ $row['oldest_due_date'] ? $row['oldest_due_date']->format('d/m/Y') : '—' }}
                            </td>
                            <td class="text-end font-monospace {{ $row['overdue_balance'] > 0 ? 'text-danger fw-bold' : 'text-muted' }}">
                                ${{ number_format($row['overdue_balance'], 0, ',', '.') }}
                            </td>
                            <td class="text-end font-monospace fw-bold text-primary">
                                ${{ number_format($row['total_balance'], 0, ',', '.') }}
                            </td>
                            <td class="text-end pe-4">
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('receivables.customer', $c) }}" class="btn btn-sm btn-outline-primary rounded-pill px-3">
                                        <i class="bi bi-wallet2 me-1"></i>Estado de Cuenta
                                    </a>
                                    @if ($row['whatsapp_url'])
                                        <a href="{{ $row['whatsapp_url'] }}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-success rounded-pill" title="Enviar recordatorio por WhatsApp">
                                            <i class="bi bi-whatsapp"></i>
                                        </a>
                                    @else
                                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill opacity-50" disabled title="Agrega un teléfono válido al cliente para enviar por WhatsApp">
                                            <i class="bi bi-whatsapp"></i>
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center py-5 text-muted">
                                <i class="bi bi-check2-all fs-2 d-block mb-2 opacity-50"></i>
                                No hay clientes con saldo pendiente en cartera.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@else
    {{-- Listado por Facturas --}}
    <div class="card card-custom p-0 bg-white overflow-hidden">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr class="small text-uppercase text-muted">
                        <th class="ps-4">Factura</th>
                        <th>Cliente</th>
                        <th>Vencimiento</th>
                        <th class="text-end">Total</th>
                        <th class="text-end">Abonado</th>
                        <th class="text-end">Saldo Pendiente</th>
                        <th class="text-center">Estado</th>
                        <th class="text-end pe-4">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($creditSales as $sale)
                        @php $badge = $sale->creditBadgeStatus(); @endphp
                        <tr>
                            <td class="ps-4">
                                <a href="{{ route('sales.show', $sale) }}" class="fw-bold font-monospace text-decoration-none">{{ $sale->invoice_number }}</a>
                                <div class="small text-muted">{{ $sale->sale_date->format('d/m/Y H:i') }}</div>
                            </td>
                            <td>
                                @php
                                    $rowCustomerName = $sale->display_customer_name;
                                    $rowCustomerDoc = $sale->display_customer_document;
                                @endphp
                                @if ($sale->customer)
                                    <a href="{{ route('receivables.customer', $sale->customer) }}" class="fw-semibold text-decoration-none text-dark">{{ $rowCustomerName }}</a>
                                @else
                                    <span class="fw-semibold">{{ $rowCustomerName }}</span>
                                @endif
                                <div class="small text-muted {{ $rowCustomerDoc ? 'font-monospace' : '' }}">{{ $rowCustomerDoc ?: 'Sin documento' }}</div>
                            </td>
                            <td class="small">
                                {{ $sale->due_date ? $sale->due_date->format('d/m/Y') : '—' }}
                            </td>
                            <td class="text-end font-monospace">${{ number_format($sale->total, 0, ',', '.') }}</td>
                            <td class="text-end font-monospace text-success">${{ number_format($sale->paid_amount, 0, ',', '.') }}</td>
                            <td class="text-end font-monospace fw-bold {{ (float) $sale->balance > 0 ? 'text-danger' : 'text-muted' }}">
                                ${{ number_format($sale->balance, 0, ',', '.') }}
                            </td>
                            <td class="text-center">
                                @switch($badge)
                                    @case('paid')
                                        <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill">Saldada</span>
                                        @break
                                    @case('overdue')
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill">Vencida</span>
                                        @break
                                    @case('due_soon')
                                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill">Por vencer</span>
                                        @break
                                    @default
                                        <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle rounded-pill">Al día</span>
                                @endswitch
                            </td>
                            <td class="text-end pe-4">
                                <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                    @if ((float) $sale->balance > 0)
                                        <button type="button"
                                                class="btn btn-sm btn-primary rounded-pill px-3 btn-open-abono"
                                                data-bs-toggle="modal"
                                                data-bs-target="#registerAbonoModal"
                                                data-action="{{ route('receivables.payments.store', $sale) }}"
                                                data-invoice="{{ $sale->invoice_number }}"
                                                data-customer="{{ $sale->display_customer_name }}"
                                                data-balance="{{ (float) $sale->balance }}">
                                            <i class="bi bi-cash-coin me-1"></i>Abonar
                                        </button>
                                        @if ($sale->whatsapp_url)
                                            <a href="{{ $sale->whatsapp_url }}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-success rounded-pill" title="Recordatorio por WhatsApp">
                                                <i class="bi bi-whatsapp"></i>
                                            </a>
                                        @else
                                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill opacity-50" disabled title="Agrega un teléfono válido al cliente para enviar por WhatsApp">
                                                <i class="bi bi-whatsapp"></i>
                                            </button>
                                        @endif
                                    @endif
                                    <a href="{{ route('sales.show', $sale) }}" class="btn btn-sm btn-outline-secondary rounded-pill" title="Ver factura">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center py-5 text-muted">
                                <i class="bi bi-journal-check fs-2 d-block mb-2 opacity-50"></i>
                                No se encontraron facturas a crédito con los filtros actuales.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($creditSales->hasPages())
            <div class="p-3 border-top">
                {{ $creditSales->links() }}
            </div>
        @endif
    </div>
@endif

@include('receivables.partials.abono-modal')
@endsection

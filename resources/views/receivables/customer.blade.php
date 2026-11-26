@extends('layouts.app')

@section('title', 'Cartera — ' . $customer->name)

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div class="d-flex align-items-center gap-3">
        <a href="{{ route('receivables.index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
            <i class="bi bi-arrow-left me-1"></i> Volver a Cartera
        </a>
        <div>
            <h3 class="fw-bold mb-0">{{ $customer->name }}</h3>
            <div class="small text-muted font-monospace">
                {{ $customer->document ?? 'Sin documento' }}
                @if ($customer->phone) · Tel: {{ $customer->phone }} @endif
            </div>
        </div>
    </div>

    <div class="d-flex gap-2 flex-wrap">
        @if ($consolidatedWhatsappUrl)
            <a href="{{ $consolidatedWhatsappUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-success rounded-pill px-3 fw-semibold">
                <i class="bi bi-whatsapp me-1"></i> Enviar estado de cuenta
            </a>
        @elseif ($totalBalance > 0)
            <button type="button" class="btn btn-outline-secondary rounded-pill px-3" disabled title="Agrega un teléfono válido al cliente para enviar por WhatsApp">
                <i class="bi bi-whatsapp me-1"></i> Sin WhatsApp válido
            </button>
        @endif
        <a href="{{ route('customers.show', $customer) }}" class="btn btn-outline-primary rounded-pill px-3">
            <i class="bi bi-person me-1"></i> Ficha del Cliente
        </a>
    </div>
</div>

@if (session('last_credit_payment_id'))
    <div class="alert alert-info border border-info-subtle d-flex justify-content-between align-items-center flex-wrap gap-2 rounded-3 mb-4">
        <div>
            <i class="bi bi-printer-fill me-2"></i>
            Abono registrado correctamente. Puedes imprimir el recibo térmico ahora:
        </div>
        <a href="{{ route('receivables.payments.print-receipt', session('last_credit_payment_id')) }}" target="_blank" class="btn btn-info btn-sm text-white fw-semibold rounded-pill px-3">
            <i class="bi bi-receipt me-1"></i> Imprimir Recibo (80 mm)
        </a>
    </div>
@endif

{{-- Resumen del Cliente --}}
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-primary">
            <span class="text-muted small fw-semibold text-uppercase">Saldo Pendiente Total</span>
            <h3 class="fw-bold mb-0 mt-1 text-primary">${{ number_format($totalBalance, 0, ',', '.') }}</h3>
            <small class="text-muted">{{ $pendingCount }} {{ $pendingCount === 1 ? 'factura activa' : 'facturas activas' }}</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-danger">
            <span class="text-muted small fw-semibold text-uppercase">Saldo Vencido</span>
            <h3 class="fw-bold mb-0 mt-1 text-danger">${{ number_format($overdueBalance, 0, ',', '.') }}</h3>
            <small class="text-muted">Requiere gestión de cobro</small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-info">
            <span class="text-muted small fw-semibold text-uppercase">Cupo de Crédito</span>
            <h3 class="fw-bold mb-0 mt-1 text-info">
                {{ $customer->credit_limit !== null ? '$' . number_format($customer->credit_limit, 0, ',', '.') : 'Sin límite' }}
            </h3>
            <small class="text-muted">
                @if ($customer->credit_limit !== null)
                    Disponible: ${{ number_format(max(0, (float) $customer->credit_limit - $totalBalance), 0, ',', '.') }}
                @else
                    Crédito abierto
                @endif
            </small>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card card-custom p-3 bg-white h-100 border-0 shadow-sm border-start border-4 border-success">
            <span class="text-muted small fw-semibold text-uppercase">Abonos Registrados</span>
            <h3 class="fw-bold mb-0 mt-1 text-success">{{ $creditPayments->where('status', 'completed')->count() }}</h3>
            <small class="text-muted">Total abonado: ${{ number_format($creditPayments->where('status', 'completed')->sum('amount'), 0, ',', '.') }}</small>
        </div>
    </div>
</div>

{{-- Facturas a Crédito del Cliente --}}
<div class="card card-custom p-0 bg-white overflow-hidden mb-4">
    <div class="p-3 px-4 border-bottom bg-light">
        <h6 class="fw-bold mb-0"><i class="bi bi-receipt me-2 text-primary"></i>Facturas a Crédito</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr class="small text-uppercase text-muted">
                    <th class="ps-4">Factura</th>
                    <th>Fecha</th>
                    <th>Vencimiento</th>
                    <th class="text-end">Total</th>
                    <th class="text-end">Abonado</th>
                    <th class="text-end">Saldo</th>
                    <th class="text-center">Estado</th>
                    <th class="text-end pe-4">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($creditSales as $sale)
                    @php $badge = $sale->creditBadgeStatus(); @endphp
                    <tr>
                        <td class="ps-4 font-monospace fw-semibold">
                            <a href="{{ route('sales.show', $sale) }}" class="text-decoration-none">{{ $sale->invoice_number }}</a>
                        </td>
                        <td class="small">{{ $sale->sale_date->format('d/m/Y') }}</td>
                        <td class="small">{{ $sale->due_date ? $sale->due_date->format('d/m/Y') : '—' }}</td>
                        <td class="text-end font-monospace">${{ number_format($sale->total, 0, ',', '.') }}</td>
                        <td class="text-end font-monospace text-success">${{ number_format($sale->paid_amount, 0, ',', '.') }}</td>
                        <td class="text-end font-monospace fw-bold {{ (float) $sale->balance > 0 ? 'text-danger' : 'text-muted' }}">${{ number_format($sale->balance, 0, ',', '.') }}</td>
                        <td class="text-center">
                            @switch($badge)
                                @case('paid') <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill">Saldada</span> @break
                                @case('overdue') <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill">Vencida</span> @break
                                @case('due_soon') <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill">Por vencer</span> @break
                                @default <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle rounded-pill">Al día</span>
                            @endswitch
                        </td>
                        <td class="text-end pe-4">
                            <div class="d-inline-flex gap-1">
                                @if ((float) $sale->balance > 0)
                                    <button type="button"
                                            class="btn btn-sm btn-primary rounded-pill px-3 btn-open-abono"
                                            data-bs-toggle="modal"
                                            data-bs-target="#registerAbonoModal"
                                            data-action="{{ route('receivables.payments.store', $sale) }}"
                                            data-invoice="{{ $sale->invoice_number }}"
                                            data-customer="{{ $customer->name }}"
                                            data-balance="{{ (float) $sale->balance }}">
                                        <i class="bi bi-cash-coin me-1"></i>Abonar
                                    </button>
                                    @if ($sale->whatsapp_url)
                                        <a href="{{ $sale->whatsapp_url }}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-success rounded-pill" title="Recordatorio WhatsApp">
                                            <i class="bi bi-whatsapp"></i>
                                        </a>
                                    @endif
                                @endif
                                <a href="{{ route('sales.show', $sale) }}" class="btn btn-sm btn-outline-secondary rounded-pill"><i class="bi bi-eye"></i></a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center py-4 text-muted">Este cliente no tiene facturas a crédito registradas.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Historial de Abonos (ABN-...) --}}
<div class="card card-custom p-0 bg-white overflow-hidden">
    <div class="p-3 px-4 border-bottom bg-light">
        <h6 class="fw-bold mb-0"><i class="bi bi-clock-history me-2 text-success"></i>Historial de Abonos Registrados</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr class="small text-uppercase text-muted">
                    <th class="ps-4">Recibo</th>
                    <th>Fecha</th>
                    <th>Factura</th>
                    <th>Método</th>
                    <th>Cajero</th>
                    <th class="text-end">Valor</th>
                    <th class="text-center">Estado</th>
                    <th class="text-end pe-4">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($creditPayments as $cp)
                    <tr>
                        <td class="ps-4 font-monospace fw-bold">{{ $cp->receipt_number }}</td>
                        <td class="small">{{ $cp->payment_date->format('d/m/Y H:i') }}</td>
                        <td class="font-monospace">
                            <a href="{{ route('sales.show', $cp->sale_id) }}" class="text-decoration-none">{{ $cp->sale?->invoice_number }}</a>
                        </td>
                        <td>
                            {{ $cp->method_label }}
                            @if ($cp->reference)
                                <small class="text-muted d-block">{{ $cp->reference }}</small>
                            @endif
                        </td>
                        <td class="small">{{ $cp->user?->name ?? 'N/A' }}</td>
                        <td class="text-end font-monospace fw-bold {{ $cp->status === 'cancelled' ? 'text-muted text-decoration-line-through' : 'text-success' }}">
                            ${{ number_format($cp->amount, 0, ',', '.') }}
                        </td>
                        <td class="text-center">
                            @if ($cp->status === 'completed')
                                <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill">Aplicado</span>
                            @else
                                <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill">Anulado</span>
                            @endif
                        </td>
                        <td class="text-end pe-4">
                            <div class="d-inline-flex gap-1">
                                <a href="{{ route('receivables.payments.print-receipt', $cp) }}" target="_blank" class="btn btn-sm btn-outline-secondary rounded-pill" title="Imprimir recibo 80 mm">
                                    <i class="bi bi-printer"></i>
                                </a>
                                @if ($cp->status === 'completed' && auth()->user()->isCurrentAdmin())
                                    <button type="button"
                                            class="btn btn-sm btn-outline-danger rounded-pill btn-open-cancel-abono"
                                            data-bs-toggle="modal"
                                            data-bs-target="#cancelAbonoModal"
                                            data-action="{{ route('receivables.payments.destroy', $cp) }}"
                                            data-receipt="{{ $cp->receipt_number }}"
                                            data-amount="${{ number_format($cp->amount, 0, ',', '.') }}"
                                            title="Anular abono">
                                        <i class="bi bi-x-circle"></i>
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center py-4 text-muted">Aún no se han registrado abonos para este cliente.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@include('receivables.partials.abono-modal')
@include('receivables.partials.cancel-abono-modal')
@endsection

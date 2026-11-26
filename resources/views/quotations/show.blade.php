@extends('layouts.app')

@section('title', 'Cotización ' . $quotation->quotation_number)

@section('content')
@php
    $dStatus = $quotation->displayStatus();
    $fmtCop = fn ($val) => number_format((float) $val, fmod((float) $val, 1.0) != 0.0 ? 2 : 0, ',', '.');
@endphp

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div class="d-flex align-items-center gap-3">
        <a href="{{ route('quotations.index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
            <i class="bi bi-arrow-left me-1"></i> Volver
        </a>
        <div>
            <h3 class="fw-bold mb-0">Cotización / Proforma</h3>
            <span class="font-monospace text-primary fw-bold">{{ $quotation->quotation_number }}</span>
            @if ($dStatus === 'converted')
                <span class="badge bg-success-subtle text-success border border-success-subtle ms-2">Convertida</span>
            @elseif ($dStatus === 'cancelled')
                <span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-2">Anulada</span>
            @elseif ($dStatus === 'expired')
                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-2">Vencida</span>
            @else
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-2">Vigente</span>
            @endif
        </div>
    </div>

    <div class="d-flex align-items-center gap-2 flex-wrap">
        <a href="{{ route('quotations.print', $quotation) }}" target="_blank" class="btn btn-outline-primary btn-sm rounded-pill px-3">
            <i class="bi bi-printer me-1"></i> Imprimir Proforma (Carta)
        </a>

        @if ($waUrl)
            <a href="{{ $waUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-outline-success btn-sm rounded-pill px-3">
                <i class="bi bi-whatsapp me-1"></i> Enviar por WhatsApp
            </a>
        @else
            <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3 opacity-50" disabled title="Agrega un teléfono válido para compartir por WhatsApp">
                <i class="bi bi-whatsapp me-1"></i> Enviar por WhatsApp
            </button>
        @endif

        @if ($quotation->status === 'pending')
            <button type="button" class="btn btn-success btn-sm rounded-pill px-4 fw-semibold shadow-sm"
                    data-bs-toggle="modal" data-bs-target="#convertQuotationModal" style="min-height: 38px;">
                <i class="bi bi-bag-check-fill me-1"></i> Convertir a Venta
            </button>

            @can('delete', $quotation)
                <button type="button" class="btn btn-outline-danger btn-sm rounded-pill px-3"
                        data-bs-toggle="modal" data-bs-target="#cancelQuotationModal">
                    <i class="bi bi-x-circle me-1"></i> Anular
                </button>
            @endcan
        @elseif ($quotation->convertedSale)
            <a href="{{ route('sales.show', $quotation->convertedSale) }}" class="btn btn-primary btn-sm rounded-pill px-3 fw-semibold">
                <i class="bi bi-receipt me-1"></i> Ver Factura {{ $quotation->convertedSale->invoice_number }}
            </a>
        @endif
    </div>
</div>

@if ($quotation->status === 'pending' && $dStatus === 'expired')
    <div class="alert alert-warning rounded-3 mb-4">
        <i class="bi bi-clock-history me-2"></i>
        Esta cotización superó su fecha de vigencia (<strong>{{ $quotation->valid_until->format('d/m/Y') }}</strong>). Puedes revisarla o convertirla igualmente verificando precios y stock actual.
    </div>
@endif

@if ($quotation->status === 'pending' && ! empty($stockAlerts))
    <div class="alert alert-warning rounded-3 mb-4">
        <strong><i class="bi bi-exclamation-triangle-fill me-1"></i> Alertas de disponibilidad antes de facturar:</strong>
        <ul class="mb-0 mt-1 small">
            @foreach ($stockAlerts as $alert)
                <li>{{ $alert }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="row justify-content-center">
    <div class="col-lg-9">
        <div class="card card-custom p-4 mb-4">
            <div class="row g-3">
                <div class="col-sm-6 col-md-3">
                    <span class="text-muted small d-block">Fecha de Emisión</span>
                    <span class="fw-semibold">{{ $quotation->quotation_date->format('d/m/Y H:i') }}</span>
                </div>
                <div class="col-sm-6 col-md-3">
                    <span class="text-muted small d-block">Válida Hasta</span>
                    <span class="fw-semibold">{{ $quotation->valid_until->format('d/m/Y') }}</span>
                </div>
                <div class="col-sm-6 col-md-3">
                    <span class="text-muted small d-block">Cliente</span>
                    <span class="fw-semibold">{{ $quotation->display_customer_name }}</span>
                    @if ($quotation->display_customer_document)
                        <span class="text-muted small d-block font-monospace">Doc: {{ $quotation->display_customer_document }}</span>
                    @endif
                </div>
                <div class="col-sm-6 col-md-3">
                    <span class="text-muted small d-block">Elaborada por</span>
                    <span class="fw-semibold">{{ $quotation->user?->name ?? 'N/A' }}</span>
                </div>
            </div>
            @if ($quotation->notes)
                <div class="mt-3 pt-3 border-top">
                    <span class="text-muted small d-block">Notas / Condiciones Comerciales</span>
                    <span>{{ $quotation->notes }}</span>
                </div>
            @endif
        </div>

        <div class="card card-custom mb-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light">
                        <tr>
                            <th class="ps-4">Producto</th>
                            <th class="text-center">Cantidad</th>
                            <th class="text-end">P. Unitario</th>
                            @if ((float) $quotation->tax_iva > 0 || ($quotation->business?->isVatResponsible() ?? false))
                                <th class="text-center">IVA</th>
                            @endif
                            <th class="text-end pe-4">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($quotation->items as $item)
                            <tr>
                                <td class="ps-4">
                                    <span class="fw-semibold">{{ $item->product_name }}</span>
                                    @if ($item->product_sku)
                                        <small class="text-muted font-monospace ms-2">{{ $item->product_sku }}</small>
                                    @endif
                                </td>
                                <td class="text-center">{{ $item->quantity }}</td>
                                <td class="text-end font-monospace">${{ number_format($item->unit_price, 0, ',', '.') }}</td>
                                @if ((float) $quotation->tax_iva > 0 || ($quotation->business?->isVatResponsible() ?? false))
                                    <td class="text-center">{{ (int) round((float) $item->tax_rate) }}%</td>
                                @endif
                                <td class="text-end pe-4 font-monospace fw-semibold">${{ number_format($item->subtotal, 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card card-custom p-4">
            <div class="row justify-content-end">
                <div class="col-md-5">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Subtotal</span>
                        <span class="fw-semibold font-monospace">${{ $fmtCop($quotation->subtotal) }}</span>
                    </div>
                    @if ((float) $quotation->discount > 0)
                        <div class="d-flex justify-content-between mb-2 text-danger">
                            <span>Descuento ({{ number_format($quotation->discount_percentage, 1) }}%)</span>
                            <span class="font-monospace">-${{ $fmtCop($quotation->discount) }}</span>
                        </div>
                    @endif
                    @if ((float) $quotation->tax_iva > 0 || ($quotation->business?->isVatResponsible() ?? false))
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">Base Gravable</span>
                            <span class="font-monospace">${{ $fmtCop($quotation->tax_base) }}</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">IVA</span>
                            <span class="font-monospace text-primary fw-semibold">${{ $fmtCop($quotation->tax_iva) }}</span>
                        </div>
                    @endif
                    <hr>
                    <div class="d-flex justify-content-between">
                        <span class="fw-bold fs-5">Total Cotizado</span>
                        <span class="fw-bold fs-5 text-primary font-monospace">${{ $fmtCop($quotation->total) }}</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

@if ($quotation->status === 'pending')
{{-- Modal Convertir a Venta --}}
<div class="modal fade" id="convertQuotationModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4 overflow-hidden">
            <div class="modal-header bg-success text-white py-3 px-4">
                <h5 class="modal-title fw-bold"><i class="bi bi-bag-check-fill me-2"></i>Convertir Cotización a Venta</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="{{ route('quotations.convert', $quotation) }}" id="convertQuotationForm">
                @csrf
                <div class="modal-body p-4">
                    <div class="alert alert-light border rounded-3 mb-3 d-flex justify-content-between align-items-center">
                        <span class="small text-muted">Total a Facturar:</span>
                        <strong class="fs-5 font-monospace text-primary">${{ $fmtCop($quotation->total) }}</strong>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Modalidad de Venta</label>
                        <input type="hidden" name="is_credit" id="conv_is_credit" value="0">
                        <div class="btn-group w-100">
                            <button type="button" class="btn btn-sm btn-primary fw-semibold" id="convBtnCash">Contado</button>
                            <button type="button" class="btn btn-sm btn-outline-warning text-dark fw-semibold" id="convBtnCredit">Crédito / Fiado</button>
                        </div>
                    </div>

                    <div id="convCreditFields" class="d-none mb-3 p-3 bg-warning-subtle bg-opacity-25 border rounded-3">
                        <div class="mb-2">
                            <label for="conv_customer_id" class="form-label small fw-semibold">Cliente Nominal <span class="text-danger">*</span></label>
                            <select id="conv_customer_id" name="customer_id" class="form-select form-select-sm">
                                <option value="">-- Selecciona cliente para fiado --</option>
                                @foreach ($customers as $cust)
                                    @if (($cust->document ?? $cust->identification_number) !== '222222222222')
                                        <option value="{{ $cust->id }}" {{ (int) $quotation->customer_id === (int) $cust->id ? 'selected' : '' }}>
                                            {{ $cust->name }} {{ $cust->document ? "({$cust->document})" : '' }}
                                        </option>
                                    @endif
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-2">
                            <label for="conv_due_date" class="form-label small fw-semibold">Fecha de Vencimiento <span class="text-danger">*</span></label>
                            <input type="date" id="conv_due_date" name="due_date" class="form-control form-control-sm"
                                   min="{{ now('America/Bogota')->format('Y-m-d') }}"
                                   value="{{ now('America/Bogota')->addDays(15)->format('Y-m-d') }}">
                        </div>
                        <div>
                            <label for="conv_initial_abono" class="form-label small fw-semibold">Abono Inicial (Opcional)</label>
                            <input type="number" id="conv_initial_abono" class="form-control form-control-sm font-monospace" min="0" step="100" value="0">
                        </div>
                    </div>

                    <div class="mb-3" id="convPaymentMethodGroup">
                        <label for="conv_payment_method" class="form-label small fw-semibold">Método de Pago</label>
                        <select id="conv_payment_method" name="payment_method" class="form-select">
                            <option value="cash">Efectivo</option>
                            <option value="transfer">Transferencia / Nequi / Daviplata</option>
                            <option value="card">Tarjeta / Datáfono</option>
                            <option value="other">Otro</option>
                        </select>
                    </div>

                    <input type="hidden" name="payments[0][method]" id="conv_p_method" value="cash">
                    <input type="hidden" name="payments[0][amount]" id="conv_p_amount" value="{{ (float) $quotation->total }}">
                </div>
                <div class="modal-footer bg-light border-0">
                    <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-success rounded-pill px-4 fw-bold">
                        <i class="bi bi-check-circle me-1"></i> Confirmar y Facturar
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

@can('delete', $quotation)
<div class="modal fade" id="cancelQuotationModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4 overflow-hidden">
            <div class="modal-header bg-danger text-white py-3 px-4">
                <h5 class="modal-title fw-bold"><i class="bi bi-x-circle me-2"></i>Anular Cotización</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4 text-center">
                <p class="mb-0">¿Confirmas anular la cotización <strong>{{ $quotation->quotation_number }}</strong>? Esta acción no afecta el inventario.</p>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">Cerrar</button>
                <form method="POST" action="{{ route('quotations.destroy', $quotation) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold">Sí, Anular</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endcan

<script>
document.addEventListener('DOMContentLoaded', function () {
    const total = @json((float) $quotation->total);
    const isCreditInput = document.getElementById('conv_is_credit');
    const btnCash = document.getElementById('convBtnCash');
    const btnCredit = document.getElementById('convBtnCredit');
    const creditBox = document.getElementById('convCreditFields');
    const pmSelect = document.getElementById('conv_payment_method');
    const pMethod = document.getElementById('conv_p_method');
    const pAmount = document.getElementById('conv_p_amount');
    const initAbono = document.getElementById('conv_initial_abono');

    function syncPayload() {
        pMethod.value = pmSelect.value;
        if (isCreditInput.value === '1') {
            const ab = Math.max(0, parseFloat(initAbono.value) || 0);
            pAmount.value = ab;
            pAmount.disabled = ab <= 0;
            pMethod.disabled = ab <= 0;
        } else {
            pAmount.disabled = false;
            pMethod.disabled = false;
            pAmount.value = total;
        }
    }

    btnCash.addEventListener('click', () => {
        isCreditInput.value = '0';
        btnCash.className = 'btn btn-sm btn-primary fw-semibold';
        btnCredit.className = 'btn btn-sm btn-outline-warning text-dark fw-semibold';
        creditBox.classList.add('d-none');
        syncPayload();
    });

    btnCredit.addEventListener('click', () => {
        isCreditInput.value = '1';
        btnCash.className = 'btn btn-sm btn-outline-primary fw-semibold';
        btnCredit.className = 'btn btn-sm btn-warning text-dark fw-semibold';
        creditBox.classList.remove('d-none');
        syncPayload();
    });

    pmSelect.addEventListener('change', syncPayload);
    if (initAbono) initAbono.addEventListener('input', syncPayload);
    syncPayload();
});
</script>
@endif
@endsection

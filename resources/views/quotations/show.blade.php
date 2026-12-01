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
                                    @if ($item->display_variant_label)
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size: 0.7rem;">Talla: {{ $item->display_variant_label }}</span>
                                    @endif
                                    @if ($item->isWholesale())
                                        <span class="badge bg-light text-dark border ms-1" style="font-size: 0.7rem;">Por Mayor</span>
                                    @endif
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
<style>
    #convertQuotationModal .modal-dialog {
        max-height: calc(100dvh - 1.5rem);
        height: auto;
        margin: 0.75rem auto;
    }
    #convertQuotationModal .modal-content {
        display: flex;
        flex-direction: column;
        max-height: calc(100dvh - 1.5rem);
        overflow: hidden;
    }
    @media (min-width: 576px) {
        #convertQuotationModal .modal-dialog {
            max-height: calc(100dvh - 2rem);
            margin: 1rem auto;
        }
        #convertQuotationModal .modal-content {
            max-height: calc(100dvh - 2rem);
        }
    }
    #convertQuotationModal .modal-header,
    #convertQuotationModal .modal-footer {
        flex-shrink: 0;
    }
    #convertQuotationModal .modal-body {
        flex: 1 1 auto;
        min-height: 0;
        overflow-y: auto;
        overscroll-behavior: contain;
        -webkit-overflow-scrolling: touch;
    }
</style>

{{-- Modal Convertir a Venta (Simple o Mixto en Contado y Crédito) --}}
<div class="modal fade" id="convertQuotationModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <form method="POST" action="{{ route('quotations.convert', $quotation) }}" id="convertQuotationForm" class="modal-content border-0 shadow rounded-4">
            @csrf
            <div class="modal-header bg-success text-white py-3 px-4">
                <h5 class="modal-title fw-bold"><i class="bi bi-bag-check-fill me-2"></i>Convertir Cotización a Venta</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-3 p-sm-4">
                <div class="alert alert-light border rounded-3 py-2 px-3 mb-3 d-flex justify-content-between align-items-center">
                    <span class="small text-muted fw-semibold">Total a Facturar:</span>
                    <strong class="fs-5 font-monospace text-primary">${{ $fmtCop($quotation->total) }}</strong>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted mb-1">Modalidad de Venta</label>
                    <input type="hidden" name="is_credit" id="conv_is_credit" value="0">
                    <div class="btn-group w-100">
                        <button type="button" class="btn btn-sm btn-primary fw-semibold" id="convBtnCash">Contado</button>
                        <button type="button" class="btn btn-sm btn-outline-warning text-dark fw-semibold" id="convBtnCredit">Crédito / Fiado</button>
                    </div>
                </div>

                <div id="convCreditFields" class="d-none mb-3 p-3 bg-warning-subtle bg-opacity-25 border rounded-3">
                    <div class="mb-2">
                        <label for="conv_customer_id" class="form-label small fw-semibold mb-1">Cliente Nominal <span class="text-danger">*</span></label>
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
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-1 mb-1">
                            <label for="conv_due_date" class="form-label small fw-semibold mb-0">Fecha de Vencimiento <span class="text-danger">*</span></label>
                            <div class="d-flex gap-1">
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 rounded-pill conv-due-chip" data-days="8">+8 días</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 rounded-pill conv-due-chip" data-days="15">+15 días</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 rounded-pill conv-due-chip" data-days="30">+30 días</button>
                            </div>
                        </div>
                        <input type="date" id="conv_due_date" name="due_date" class="form-control form-control-sm"
                               min="{{ now('America/Bogota')->format('Y-m-d') }}"
                               value="{{ now('America/Bogota')->addDays(15)->format('Y-m-d') }}">
                    </div>
                    <div class="mb-2">
                        <label for="conv_initial_abono" class="form-label small fw-semibold mb-1">Abono Inicial (COP, Opcional)</label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">$</span>
                            <input type="number" id="conv_initial_abono" name="initial_payment" class="form-control font-monospace fw-bold" min="0" step="100" value="0">
                        </div>
                    </div>

                    {{-- Resumen financiero compacto en Crédito --}}
                    <div class="p-2 rounded-3 bg-white border small" id="convCreditFinancialSummary">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Total a Facturar:</span>
                            <strong class="font-monospace">${{ $fmtCop($quotation->total) }}</strong>
                        </div>
                        <div class="d-flex justify-content-between mt-1">
                            <span class="text-muted">Abono Inicial:</span>
                            <strong class="font-monospace text-success" id="convSummaryAbono">$0</strong>
                        </div>
                        <div class="d-flex justify-content-between border-top pt-1 mt-1">
                            <span class="fw-semibold text-dark">Saldo a Cartera:</span>
                            <strong class="font-monospace text-danger" id="convSummaryBalance">${{ $fmtCop($quotation->total) }}</strong>
                        </div>
                    </div>

                    <div id="convZeroDownNotice" class="alert alert-light border text-muted small py-2 px-3 mt-2 mb-0">
                        <i class="bi bi-info-circle me-1"></i>
                        Sin abono inicial — el valor total (<strong>${{ $fmtCop($quotation->total) }}</strong>) pasará íntegro a Cartera.
                    </div>

                    <div id="convExcessDownAlert" class="alert alert-danger small py-2 px-3 mt-2 mb-0 d-none">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        El abono inicial debe ser menor al total; para pago completo selecciona modalidad <strong>Contado</strong>.
                    </div>
                </div>

                {{-- Constructor Multi-Línea de Medios de Pago (Contado o Crédito con Abono Inicial > 0) --}}
                <div class="mb-0" id="convPaymentsSection">
                    <div class="d-flex justify-content-between align-items-center mb-2 gap-2 flex-wrap">
                        <label class="form-label small fw-bold text-dark mb-0" id="convPaymentsTitle">
                            <i class="bi bi-wallet2 text-primary me-1"></i>Medios de Pago
                        </label>
                        <button type="button" class="btn btn-outline-primary btn-sm rounded-pill py-0 px-3 fw-semibold" id="btnAddConvPayment">
                            <i class="bi bi-plus-circle me-1"></i>Agregar método
                        </button>
                    </div>

                    <div id="convPaymentLinesContainer"></div>

                    <div class="p-2 rounded-3 border bg-light small mt-2" id="convCoverageBox">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Total Medios de Pago:</span>
                            <strong class="font-monospace" id="convEnteredTotal">$0</strong>
                        </div>
                        <div class="d-flex justify-content-between mt-1">
                            <span class="text-muted" id="convTargetLabel">Total a Facturar:</span>
                            <strong class="font-monospace" id="convTargetAmount">$0</strong>
                        </div>
                        <div class="mt-1 fw-semibold text-center" id="convCoverageStatus"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light border-top py-2 px-4">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-success rounded-pill px-4 fw-bold" id="btnConfirmConvert">
                    <i class="bi bi-check-circle me-1"></i> Confirmar y Facturar
                </button>
            </div>
        </form>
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
    const total = Math.round((@json((float) $quotation->total) || 0) * 100) / 100;
    const modalEl = document.getElementById('convertQuotationModal');
    const isCreditInput = document.getElementById('conv_is_credit');
    const btnCash = document.getElementById('convBtnCash');
    const btnCredit = document.getElementById('convBtnCredit');
    const creditBox = document.getElementById('convCreditFields');
    const customerSelect = document.getElementById('conv_customer_id');
    const dueDateInput = document.getElementById('conv_due_date');
    const initAbono = document.getElementById('conv_initial_abono');
    const summaryAbonoEl = document.getElementById('convSummaryAbono');
    const summaryBalanceEl = document.getElementById('convSummaryBalance');
    const zeroDownNotice = document.getElementById('convZeroDownNotice');
    const excessDownAlert = document.getElementById('convExcessDownAlert');

    const paymentsSection = document.getElementById('convPaymentsSection');
    const paymentsTitleEl = document.getElementById('convPaymentsTitle');
    const btnAddLine = document.getElementById('btnAddConvPayment');
    const linesContainer = document.getElementById('convPaymentLinesContainer');
    const enteredTotalEl = document.getElementById('convEnteredTotal');
    const targetLabelEl = document.getElementById('convTargetLabel');
    const targetAmountEl = document.getElementById('convTargetAmount');
    const coverageStatusEl = document.getElementById('convCoverageStatus');
    const btnSubmit = document.getElementById('btnConfirmConvert');

    let convPayments = [];

    function round2(n) {
        return Math.round((parseFloat(n) || 0) * 100) / 100;
    }

    function fmtCop(val) {
        return '$' + Math.round(parseFloat(val) || 0).toLocaleString('es-CO');
    }

    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function cashHintMarkup(amt, recVal) {
        if (recVal !== null && recVal !== undefined && recVal !== '') {
            const rec = round2(recVal);
            if (rec + 0.01 < amt) {
                return `<div class="small text-danger fw-semibold mt-1 conv-cash-hint">Faltan ${fmtCop(round2(amt - rec))} en efectivo</div>`;
            }
            return `<div class="small text-success fw-semibold mt-1 conv-cash-hint">Cambio / Vuelto: ${fmtCop(Math.max(0, round2(rec - amt)))}</div>`;
        }
        return `<div class="small text-muted mt-1 conv-cash-hint">Pago exacto (${fmtCop(amt)}) si se deja vacío</div>`;
    }

    function currentTarget() {
        if (isCreditInput.value === '1') {
            return Math.max(0, round2(initAbono ? initAbono.value : 0));
        }
        return total;
    }

    function updateValidationState() {
        const isCredit = isCreditInput.value === '1';
        const target = currentTarget();

        if (isCredit) {
            const abono = target;
            const balance = Math.max(0, round2(total - abono));
            if (summaryAbonoEl) summaryAbonoEl.textContent = fmtCop(abono);
            if (summaryBalanceEl) summaryBalanceEl.textContent = fmtCop(balance);

            const excess = abono > 0 && abono >= (total - 0.01);
            if (zeroDownNotice) zeroDownNotice.classList.toggle('d-none', abono > 0);
            if (excessDownAlert) excessDownAlert.classList.toggle('d-none', !excess);

            const showPayments = abono > 0 && !excess;
            if (paymentsSection) paymentsSection.classList.toggle('d-none', !showPayments);

            const hasCustomer = customerSelect && customerSelect.value !== '';
            const hasDueDate = dueDateInput && dueDateInput.value !== '';

            if (!showPayments) {
                if (linesContainer) linesContainer.innerHTML = '';
                convPayments = [];
                if (btnSubmit) btnSubmit.disabled = excess || !hasCustomer || !hasDueDate || total <= 0;
                return;
            }
        } else {
            if (paymentsSection) paymentsSection.classList.remove('d-none');
        }

        const entered = round2(convPayments.reduce((sum, p) => sum + round2(p.amount), 0));
        if (enteredTotalEl) enteredTotalEl.textContent = fmtCop(entered);
        if (targetAmountEl) targetAmountEl.textContent = fmtCop(target);
        if (targetLabelEl) targetLabelEl.textContent = isCredit ? 'Abono Inicial:' : 'Total a Facturar:';

        let cashValid = true;
        convPayments.forEach(p => {
            if (p.method === 'cash' && p.cash_received !== null && p.cash_received !== undefined && p.cash_received !== '') {
                if (round2(p.cash_received) + 0.01 < round2(p.amount)) {
                    cashValid = false;
                }
            }
        });

        const hasPositiveAll = convPayments.length > 0 && convPayments.every(p => round2(p.amount) > 0);
        const diff = round2(target - entered);
        const exactMatch = Math.abs(diff) <= 0.01 && hasPositiveAll;

        if (!cashValid) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            coverageStatusEl.textContent = 'El efectivo recibido es menor al monto asignado';
        } else if (exactMatch) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-success';
            coverageStatusEl.textContent = isCredit
                ? `Abono inicial cubierto (${fmtCop(target)})`
                : `Total cubierto (${fmtCop(target)})`;
        } else if (diff > 0.01) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-warning-emphasis';
            coverageStatusEl.textContent = `Faltan ${fmtCop(diff)} por asignar`;
        } else {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            coverageStatusEl.textContent = `Sobran ${fmtCop(Math.abs(diff))} en los medios de pago`;
        }

        let creditMetaOk = true;
        if (isCredit) {
            creditMetaOk = Boolean(customerSelect && customerSelect.value !== '' && dueDateInput && dueDateInput.value !== '' && target < (total - 0.01));
        }

        if (btnSubmit) {
            btnSubmit.disabled = !(exactMatch && cashValid && creditMetaOk);
        }
    }

    function renderPaymentLines() {
        if (!linesContainer) return;
        linesContainer.innerHTML = '';

        if (btnAddLine) {
            btnAddLine.disabled = convPayments.length >= 5;
        }

        convPayments.forEach((p, idx) => {
            const card = document.createElement('div');
            card.className = 'card border rounded-3 p-2 mb-2 bg-white shadow-none';
            const isCash = p.method === 'cash';
            const amt = round2(p.amount);
            const cashAvailableElsewhere = convPayments.some((other, oIdx) => oIdx !== idx && other.method === 'cash');

            let extraFieldHtml = '';
            if (isCash) {
                const recVal = (p.cash_received !== null && p.cash_received !== undefined && p.cash_received !== '')
                    ? round2(p.cash_received)
                    : null;
                extraFieldHtml = `
                    <div class="mt-2 pt-2 border-top">
                        <label class="form-label small text-muted mb-1">Efectivo Recibido (Opcional)</label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">$</span>
                            <input type="number"
                                   name="payments[${idx}][cash_received]"
                                   class="form-control font-monospace conv-cash-received"
                                   min="0" step="100"
                                   placeholder="Igual al monto"
                                   value="${recVal !== null ? recVal : ''}"
                                   data-idx="${idx}">
                        </div>
                        ${cashHintMarkup(amt, recVal)}
                    </div>
                `;
            } else {
                const defaultPh = (p.method === 'nequi' || p.method === 'daviplata')
                    ? `Ref. ${p.method === 'nequi' ? 'Nequi' : 'Daviplata'} (últimos 4 dígitos)`
                    : 'Últimos 4 dígitos o ref.';
                extraFieldHtml = `
                    <div class="mt-2 pt-2 border-top">
                        <label class="form-label small text-muted mb-1">Referencia / Comprobante (Opcional)</label>
                        <input type="text"
                               name="payments[${idx}][reference]"
                               class="form-control form-control-sm conv-ref-input"
                               maxlength="60"
                               placeholder="${defaultPh}"
                               value="${esc(p.reference || '')}"
                               data-idx="${idx}">
                    </div>
                `;
            }

            const amountColClass = convPayments.length > 1 ? 'col-9 col-sm-4' : 'col-12 col-sm-6';

            card.innerHTML = `
                <div class="row g-2 align-items-center">
                    <div class="col-12 col-sm-6">
                        <select name="payments[${idx}][method]" class="form-select form-select-sm conv-method-select" data-idx="${idx}">
                            <option value="cash" ${p.method === 'cash' ? 'selected' : ''} ${cashAvailableElsewhere ? 'disabled' : ''}>Efectivo</option>
                            <option value="transfer" ${p.method === 'transfer' ? 'selected' : ''}>Transferencia</option>
                            <option value="nequi" ${p.method === 'nequi' ? 'selected' : ''}>Nequi</option>
                            <option value="daviplata" ${p.method === 'daviplata' ? 'selected' : ''}>Daviplata</option>
                            <option value="card" ${p.method === 'card' ? 'selected' : ''}>Tarjeta</option>
                            <option value="other" ${p.method === 'other' ? 'selected' : ''}>Otro</option>
                        </select>
                    </div>
                    <div class="${amountColClass}">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">$</span>
                            <input type="number"
                                   name="payments[${idx}][amount]"
                                   class="form-control text-end font-monospace fw-bold conv-line-amount"
                                   min="1" step="0.01"
                                   value="${amt > 0 ? amt : ''}"
                                   data-idx="${idx}" required>
                        </div>
                    </div>
                    ${convPayments.length > 1 ? `
                        <div class="col-3 col-sm-2 text-end">
                            <button type="button" class="btn btn-sm btn-outline-danger rounded-circle conv-remove-line" data-idx="${idx}" title="Quitar método">
                                <i class="bi bi-x-lg"></i>
                            </button>
                        </div>
                    ` : ''}
                </div>
                ${extraFieldHtml}
            `;

            linesContainer.appendChild(card);
        });

        linesContainer.querySelectorAll('.conv-method-select').forEach(sel => {
            sel.addEventListener('change', function () {
                const idx = parseInt(this.dataset.idx, 10);
                const newMethod = this.value;
                convPayments[idx].method = newMethod;
                if (newMethod !== 'cash') {
                    convPayments[idx].cash_received = null;
                    if ((newMethod === 'nequi' || newMethod === 'daviplata') && !convPayments[idx].reference) {
                        convPayments[idx].reference = newMethod === 'nequi' ? 'Nequi' : 'Daviplata';
                    }
                } else {
                    convPayments[idx].reference = '';
                }
                renderPaymentLines();
                updateValidationState();
            });
        });

        linesContainer.querySelectorAll('.conv-line-amount').forEach(inp => {
            inp.addEventListener('input', function () {
                const idx = parseInt(this.dataset.idx, 10);
                convPayments[idx].amount = Math.max(0, round2(this.value));
                updateValidationState();
                if (convPayments[idx].method === 'cash') {
                    const card = this.closest('.card');
                    const hintEl = card ? card.querySelector('.conv-cash-hint') : null;
                    if (hintEl) {
                        const tmp = document.createElement('div');
                        tmp.innerHTML = cashHintMarkup(convPayments[idx].amount, convPayments[idx].cash_received);
                        const nextHint = tmp.firstElementChild;
                        if (nextHint) {
                            hintEl.className = nextHint.className;
                            hintEl.textContent = nextHint.textContent;
                        }
                    }
                }
            });
        });

        linesContainer.querySelectorAll('.conv-cash-received').forEach(inp => {
            inp.addEventListener('input', function () {
                const idx = parseInt(this.dataset.idx, 10);
                convPayments[idx].cash_received = this.value !== '' ? Math.max(0, round2(this.value)) : null;
                updateValidationState();
                const card = this.closest('.card');
                const hintEl = card ? card.querySelector('.conv-cash-hint') : null;
                if (hintEl) {
                    const tmp = document.createElement('div');
                    tmp.innerHTML = cashHintMarkup(round2(convPayments[idx].amount), convPayments[idx].cash_received);
                    const nextHint = tmp.firstElementChild;
                    if (nextHint) {
                        hintEl.className = nextHint.className;
                        hintEl.textContent = nextHint.textContent;
                    }
                }
            });
        });

        linesContainer.querySelectorAll('.conv-ref-input').forEach(inp => {
            inp.addEventListener('input', function () {
                const idx = parseInt(this.dataset.idx, 10);
                convPayments[idx].reference = this.value;
            });
        });

        linesContainer.querySelectorAll('.conv-remove-line').forEach(btn => {
            btn.addEventListener('click', function () {
                const idx = parseInt(this.dataset.idx, 10);
                convPayments.splice(idx, 1);
                renderPaymentLines();
                updateValidationState();
            });
        });

        updateValidationState();
    }

    function activateCashMode() {
        isCreditInput.value = '0';
        btnCash.className = 'btn btn-sm btn-primary fw-semibold';
        btnCredit.className = 'btn btn-sm btn-outline-warning text-dark fw-semibold';
        creditBox.classList.add('d-none');
        if (paymentsTitleEl) {
            paymentsTitleEl.innerHTML = '<i class="bi bi-wallet2 text-primary me-1"></i>Medios de Pago';
        }
        convPayments = [{ method: 'cash', amount: total, reference: '', cash_received: null }];
        renderPaymentLines();
    }

    function activateCreditMode() {
        isCreditInput.value = '1';
        btnCash.className = 'btn btn-sm btn-outline-primary fw-semibold';
        btnCredit.className = 'btn btn-sm btn-warning text-dark fw-semibold';
        creditBox.classList.remove('d-none');
        if (paymentsTitleEl) {
            paymentsTitleEl.innerHTML = '<i class="bi bi-wallet2 text-primary me-1"></i>Medios de Pago del Abono Inicial';
        }
        const abono = Math.max(0, round2(initAbono ? initAbono.value : 0));
        if (abono > 0 && abono < (total - 0.01)) {
            convPayments = [{ method: 'cash', amount: abono, reference: '', cash_received: null }];
            renderPaymentLines();
        } else {
            convPayments = [];
            updateValidationState();
        }
    }

    btnCash.addEventListener('click', activateCashMode);
    btnCredit.addEventListener('click', activateCreditMode);

    if (modalEl) {
        modalEl.addEventListener('show.bs.modal', function () {
            if (initAbono) initAbono.value = '0';
            activateCashMode();
        });
    }

    document.querySelectorAll('.conv-due-chip').forEach(chip => {
        chip.addEventListener('click', function () {
            const days = parseInt(this.dataset.days, 10) || 15;
            const d = new Date();
            d.setDate(d.getDate() + days);
            const y = d.getFullYear();
            const m = String(d.getMonth() + 1).padStart(2, '0');
            const day = String(d.getDate()).padStart(2, '0');
            if (dueDateInput) {
                dueDateInput.value = `${y}-${m}-${day}`;
                updateValidationState();
            }
        });
    });

    if (customerSelect) customerSelect.addEventListener('change', updateValidationState);
    if (dueDateInput) dueDateInput.addEventListener('change', updateValidationState);

    if (initAbono) {
        initAbono.addEventListener('input', function () {
            if (isCreditInput.value !== '1') return;
            const abono = Math.max(0, round2(this.value));
            const validDown = abono > 0 && abono < (total - 0.01);
            if (!validDown) {
                convPayments = [];
                updateValidationState();
                return;
            }
            if (convPayments.length === 0) {
                convPayments = [{ method: 'cash', amount: abono, reference: '', cash_received: null }];
                renderPaymentLines();
            } else if (convPayments.length === 1) {
                convPayments[0].amount = abono;
                renderPaymentLines();
            } else {
                updateValidationState();
            }
        });
    }

    if (btnAddLine) {
        btnAddLine.addEventListener('click', function () {
            if (convPayments.length >= 5) return;
            const target = currentTarget();
            const entered = round2(convPayments.reduce((sum, p) => sum + round2(p.amount), 0));
            const remaining = Math.max(0, round2(target - entered));
            const hasCash = convPayments.some(p => p.method === 'cash');

            convPayments.push({
                method: hasCash ? 'transfer' : 'cash',
                amount: remaining,
                reference: '',
                cash_received: null,
            });
            renderPaymentLines();

            const lastLine = linesContainer ? linesContainer.lastElementChild : null;
            if (lastLine && typeof lastLine.scrollIntoView === 'function') {
                lastLine.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        });
    }

    activateCashMode();
});
</script>
@endif
@endsection

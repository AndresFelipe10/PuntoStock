@extends('layouts.app')

@section('title', 'Devolución / Cambio — ' . $sale->invoice_number)

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h3 class="fw-bold mb-1"><i class="bi bi-arrow-return-left text-primary me-2"></i>Devolución / Cambio de Mercancía</h3>
        <p class="text-muted small mb-0">
            Factura origen: <strong class="font-monospace text-primary">{{ $sale->invoice_number }}</strong>
            · Cliente: <strong>{{ $sale->display_customer_name }}</strong>
            @if ($sale->is_credit && (float) ($sale->balance ?? 0) > 0)
                · <span class="text-danger fw-semibold">Saldo Cartera: ${{ number_format($sale->balance, 0, ',', '.') }}</span>
            @endif
        </p>
    </div>
    <a href="{{ route('sales.show', $sale) }}" class="btn btn-outline-secondary rounded-pill px-3" style="min-height: 40px; display: inline-flex; align-items: center;">
        <i class="bi bi-arrow-left me-1"></i> Volver a la Factura
    </a>
</div>

@if ($errors->any())
    <div class="alert alert-danger rounded-3 mb-4">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        <strong>Revisa los datos:</strong>
        <ul class="mb-0 mt-1">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ route('sales.returns.store', $sale) }}" id="saleReturnForm">
    @csrf
    <div class="row g-4">
        <div class="col-lg-8">
            {{-- Modalidad y motivo --}}
            <div class="card card-custom p-4 mb-4">
                <div class="row g-3 align-items-start">
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold text-muted d-block">Modalidad</label>
                        <input type="hidden" name="type" id="return_type_input" value="{{ old('type', 'return') }}">
                        <div class="btn-group w-100" role="group">
                            <button type="button" class="btn btn-sm py-2 fw-semibold {{ old('type', 'return') === 'return' ? 'btn-primary' : 'btn-outline-primary' }}" id="btnTypeReturn" style="min-height: 42px;">
                                <i class="bi bi-arrow-return-left me-1"></i> Devolución (Nota Crédito)
                            </button>
                            <button type="button" class="btn btn-sm py-2 fw-semibold {{ old('type') === 'exchange' ? 'btn-info text-white' : 'btn-outline-info' }}" id="btnTypeExchange" style="min-height: 42px;">
                                <i class="bi bi-arrow-left-right me-1"></i> Cambio de Producto
                            </button>
                        </div>
                    </div>
                    <div class="col-md-7">
                        <label for="return_reason" class="form-label small fw-semibold text-muted">Motivo <span class="text-danger">*</span></label>
                        <input type="text" id="return_reason" name="reason" class="form-control" required
                               placeholder="Describe el motivo o selecciona un atajo..."
                               value="{{ old('reason') }}">
                        <div class="d-flex flex-wrap gap-2 mt-2" id="reasonQuickChips">
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill reason-quick-chip" data-reason="Talla o referencia incorrecta">
                                Talla o referencia incorrecta
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill reason-quick-chip" data-reason="Defecto de fábrica / Garantía">
                                Defecto de fábrica / Garantía
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill reason-quick-chip" data-reason="Cambio por preferencia del cliente">
                                Cambio por preferencia del cliente
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Productos de la factura original --}}
            <div class="card card-custom p-4 mb-4">
                <h5 class="fw-bold mb-3 border-bottom pb-2">1. Productos de la Factura a Devolver</h5>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead class="table-light small text-uppercase text-muted">
                            <tr>
                                <th>Producto</th>
                                <th class="text-center">Comprado</th>
                                <th class="text-center">Devuelto</th>
                                <th class="text-center">Disponible</th>
                                <th class="text-center" style="width: 130px;">Cant. Devolver</th>
                                <th class="text-center">Reintegrar Stock</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($returnableJson as $idx => $rItem)
                                <tr>
                                    <td>
                                        <span class="fw-semibold">{{ $rItem['name'] }}</span>
                                        @if (!empty($rItem['variant_label']))
                                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size: 0.68rem;">Talla: {{ $rItem['variant_label'] }}</span>
                                        @endif
                                        @if (($rItem['price_type'] ?? 'retail') === 'wholesale')
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1" style="font-size: 0.68rem;">Por Mayor</span>
                                        @endif
                                        <small class="text-muted d-block font-monospace">{{ $rItem['sku'] }} · Vlr neto/u: ${{ number_format($rItem['net_unit_value'], 0, ',', '.') }}</small>
                                        <input type="hidden" name="items[{{ $idx }}][sale_detail_id]" value="{{ $rItem['sale_detail_id'] }}">
                                    </td>
                                    <td class="text-center font-monospace">{{ $rItem['original_qty'] }}</td>
                                    <td class="text-center font-monospace text-muted">{{ $rItem['returned_qty'] }}</td>
                                    <td class="text-center">
                                        <span class="badge bg-light text-dark border font-monospace">{{ $rItem['remaining_qty'] }}</span>
                                    </td>
                                    <td class="text-center">
                                        <input type="number"
                                               name="items[{{ $idx }}][quantity]"
                                               class="form-control form-control-sm text-center font-monospace fw-bold return-qty-input"
                                               min="0"
                                               max="{{ $rItem['remaining_qty'] }}"
                                               step="1"
                                               data-unit-value="{{ $rItem['net_unit_value'] }}"
                                               value="{{ old("items.{$idx}.quantity", 0) }}"
                                               {{ $rItem['remaining_qty'] <= 0 ? 'disabled' : '' }}>
                                    </td>
                                    <td class="text-center">
                                        <div class="form-check form-switch d-inline-block">
                                            <input class="form-check-input" type="checkbox" name="items[{{ $idx }}][restock_inventory]" value="1" checked {{ $rItem['remaining_qty'] <= 0 ? 'disabled' : '' }}>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Sección de Cambio: Productos Nuevos --}}
            <div class="card card-custom p-4 {{ old('type') === 'exchange' ? '' : 'd-none' }}" id="exchangeSectionCard">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 border-bottom pb-2">
                    <h5 class="fw-bold mb-0 text-info-emphasis">2. Productos Nuevos Entregados al Cliente</h5>
                    <select id="exchangeAddProductSelect" class="form-select form-select-sm" style="max-width: 320px;">
                        <option value="">+ Agregar producto de reemplazo...</option>
                        @foreach ($catalogProducts as $cProd)
                            @if ($cProd['stock'] > 0)
                                <option value="{{ $cProd['id'] }}">{{ $cProd['name'] }} — ${{ number_format($cProd['sale_price'], 0, ',', '.') }} ({{ $cProd['stock'] }} disp.)</option>
                            @endif
                        @endforeach
                    </select>
                </div>

                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead class="table-light small text-uppercase text-muted">
                            <tr>
                                <th>Producto Nuevo</th>
                                <th class="text-center">Stock</th>
                                <th class="text-center" style="width: 130px;">Cantidad</th>
                                <th class="text-end">P. Unitario</th>
                                <th class="text-end">Subtotal</th>
                                <th class="text-center" style="width: 50px;"></th>
                            </tr>
                        </thead>
                        <tbody id="exchangeItemsBody">
                            <tr id="exchangeEmptyRow">
                                <td colspan="6" class="text-center text-muted py-3 small">Agrega el producto nuevo que se lleva el cliente.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Resumen de liquidación --}}
        <div class="col-lg-4">
            <div class="card card-custom p-4">
                <h5 class="fw-bold mb-3 border-bottom pb-2"><i class="bi bi-calculator me-2 text-primary"></i>Liquidación</h5>

                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted small">Valor Devuelto</span>
                    <span class="fw-bold font-monospace text-danger" id="dispReturnedTotal">$0</span>
                </div>
                <div class="d-flex justify-content-between mb-2 d-none" id="dispExchangeRow">
                    <span class="text-muted small">Valor Cambio Entregado</span>
                    <span class="fw-bold font-monospace text-info" id="dispExchangeTotal">$0</span>
                </div>

                @if ($sale->is_credit && (float) ($sale->balance ?? 0) > 0)
                    <div class="d-flex justify-content-between mb-2 text-primary small">
                        <span>Cruce contra Saldo Cartera</span>
                        <span class="fw-bold font-monospace" id="dispCreditOffset">$0</span>
                    </div>
                @endif

                <hr>

                <div class="p-3 rounded-3 bg-light mb-3 text-center" id="settlementBanner">
                    <span class="small text-muted d-block" id="settlementLabel">Resultado Neto</span>
                    <strong class="fs-4 font-monospace" id="settlementAmount">$0</strong>
                </div>

                {{-- Bloque: Sin movimiento de caja --}}
                <div id="zeroMovementBanner" class="alert alert-light border text-center small text-muted py-2 px-3 mb-3 d-none">
                    <i class="bi bi-check-circle me-1"></i>
                    <span id="zeroMovementText">Sin movimiento de dinero en caja</span>
                </div>

                {{-- Bloque: Método de Reembolso al Cliente --}}
                <div id="refundMethodGroup" class="mb-3 d-none">
                    <label for="refund_method" class="form-label small fw-semibold text-muted">Método de Reembolso al Cliente</label>
                    <select id="refund_method" name="refund_method" class="form-select form-select-sm mb-2">
                        <option value="cash">Efectivo (Sale de Caja Menor)</option>
                        <option value="transfer">Transferencia</option>
                        <option value="nequi">Nequi</option>
                        <option value="daviplata">Daviplata</option>
                        <option value="card">Reverso Tarjeta</option>
                        <option value="other">Otro</option>
                    </select>
                    <div id="refundRefGroup" class="d-none">
                        <input type="text" id="refund_reference" name="refund_reference" class="form-control form-control-sm" maxlength="60" placeholder="Referencia / Comprobante (Opcional)">
                    </div>
                </div>

                {{-- Bloque: Medios de Pago del Excedente (Simple o Mixto hasta 5 líneas) --}}
                <div id="additionalPaymentGroup" class="mb-3 d-none">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <label class="form-label small fw-bold text-dark mb-0">
                            <i class="bi bi-wallet2 text-primary me-1"></i>Medios de Pago del Excedente
                        </label>
                        <button type="button" class="btn btn-outline-primary btn-sm rounded-pill py-0 px-2 fw-semibold" id="btnAddExcessPayment">
                            <i class="bi bi-plus-circle me-1"></i>Agregar método
                        </button>
                    </div>

                    <div id="excessPaymentLinesContainer"></div>

                    <div class="p-2 rounded-3 border bg-light small mt-2" id="excessCoverageBox">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Total Pagos Ingresados:</span>
                            <strong class="font-monospace" id="excessTotalEntered">$0</strong>
                        </div>
                        <div class="d-flex justify-content-between mt-1">
                            <span class="text-muted">Excedente a Cobrar:</span>
                            <strong class="font-monospace" id="excessTargetAmount">$0</strong>
                        </div>
                        <div class="mt-1 fw-semibold text-center" id="excessCoverageStatus"></div>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="return_notes" class="form-label small text-muted mb-1">Observaciones (Opcional)</label>
                    <textarea id="return_notes" name="notes" rows="2" class="form-control form-control-sm">{{ old('notes') }}</textarea>
                </div>

                <button type="submit" class="btn btn-primary rounded-pill w-100 fw-bold py-2" id="btnSubmitReturn" style="min-height: 44px;">
                    <i class="bi bi-check-circle me-1"></i> Emitir Nota Crédito
                </button>
            </div>
        </div>
    </div>
</form>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const saleBalance = @json($sale->is_credit ? (float) ($sale->balance ?? 0) : 0.0);
    const catalog = @json($catalogProducts ?? []);
    const typeInput = document.getElementById('return_type_input');
    const btnReturn = document.getElementById('btnTypeReturn');
    const btnExchange = document.getElementById('btnTypeExchange');
    const exchangeCard = document.getElementById('exchangeSectionCard');
    const exSelect = document.getElementById('exchangeAddProductSelect');
    const exBody = document.getElementById('exchangeItemsBody');
    const exEmpty = document.getElementById('exchangeEmptyRow');
    const qtyInputs = Array.from(document.querySelectorAll('.return-qty-input'));
    const reasonInput = document.getElementById('return_reason');
    const reasonChips = Array.from(document.querySelectorAll('.reason-quick-chip'));
    const btnSubmit = document.getElementById('btnSubmitReturn');

    const refundSelect = document.getElementById('refund_method');
    const refundRefGroup = document.getElementById('refundRefGroup');
    const refundRefInput = document.getElementById('refund_reference');

    const btnAddExcess = document.getElementById('btnAddExcessPayment');
    const excessContainer = document.getElementById('excessPaymentLinesContainer');
    const excessEnteredEl = document.getElementById('excessTotalEntered');
    const excessTargetEl = document.getElementById('excessTargetAmount');
    const excessStatusEl = document.getElementById('excessCoverageStatus');

    let exchangeRows = [];
    let additionalPayments = [];
    let lastExcessTarget = 0;

    function esc(s) {
        return String(s || '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    }
    function round2(n) {
        return Math.round(((parseFloat(n) || 0) + Number.EPSILON) * 100) / 100;
    }
    function fmtCop(n) {
        const v = round2(n);
        const c = Math.abs(v - Math.round(v)) > 0.001;
        return v.toLocaleString('es-CO', { minimumFractionDigits: c ? 2 : 0, maximumFractionDigits: c ? 2 : 0 });
    }

    // ── Atajos rápidos en Motivo * ──
    function syncReasonChipState() {
        const val = (reasonInput.value || '').trim().toLowerCase();
        reasonChips.forEach(chip => {
            const matches = (chip.dataset.reason || '').trim().toLowerCase() === val;
            chip.classList.toggle('btn-primary', matches);
            chip.classList.toggle('text-white', matches);
            chip.classList.toggle('btn-outline-secondary', !matches);
        });
    }
    reasonChips.forEach(chip => {
        chip.addEventListener('click', () => {
            reasonInput.value = chip.dataset.reason || '';
            syncReasonChipState();
            reasonInput.focus();
        });
    });
    reasonInput.addEventListener('input', syncReasonChipState);
    syncReasonChipState();

    // ── Ref reembolso cuando no es efectivo ──
    function syncRefundMethodUi() {
        const isCash = refundSelect.value === 'cash';
        refundRefGroup.classList.toggle('d-none', isCash);
        if (isCash && refundRefInput) {
            refundRefInput.value = '';
        }
    }
    if (refundSelect) {
        refundSelect.addEventListener('change', syncRefundMethodUi);
        syncRefundMethodUi();
    }

    function updateSubmitButtonText() {
        const label = typeInput.value === 'exchange' ? 'Confirmar Cambio de Producto' : 'Emitir Nota Crédito';
        btnSubmit.innerHTML = `<i class="bi bi-check-circle me-1"></i> ${label}`;
    }

    // ── Constructor de Pago Simple / Mixto para Excedente ──
    function renderExcessPayments(targetExcess) {
        if (!excessContainer) return;
        excessContainer.innerHTML = '';

        const hasCash = additionalPayments.some(p => p.method === 'cash');
        btnAddExcess.disabled = additionalPayments.length >= 5;

        additionalPayments.forEach((p, idx) => {
            const card = document.createElement('div');
            card.className = 'card p-2 bg-light border rounded-3 shadow-none mb-2';

            const isCash = p.method === 'cash';
            const cashAvailableInOther = hasCash && !isCash;
            const amt = round2(p.amount);
            const recVal = (p.cash_received !== null && p.cash_received !== undefined && p.cash_received !== '')
                ? round2(p.cash_received)
                : null;
            const changeVal = isCash && recVal !== null ? round2(recVal - amt) : 0;

            let extraFieldHtml = '';
            if (isCash) {
                let changeHint = '';
                if (recVal !== null) {
                    if (recVal + 0.01 < amt) {
                        const missing = round2(amt - recVal);
                        changeHint = `<div class="small text-danger fw-semibold mt-1">Faltan $${fmtCop(missing)} en efectivo</div>`;
                    } else {
                        changeHint = `<div class="small text-success fw-semibold mt-1">Cambio / Vuelto: $${fmtCop(Math.max(0, changeVal))}</div>`;
                    }
                } else {
                    changeHint = `<div class="small text-muted mt-1">Pago exacto ($${fmtCop(amt)}) si se deja vacío</div>`;
                }

                extraFieldHtml = `
                    <div class="mt-2 pt-2 border-top">
                        <label class="form-label small text-muted mb-1">Efectivo Recibido</label>
                        <input type="number"
                               name="additional_payments[${idx}][cash_received]"
                               class="form-control form-control-sm font-monospace excess-cash-received"
                               min="0" step="100"
                               placeholder="Ej: ${Math.ceil(amt)}"
                               value="${recVal !== null ? recVal : ''}"
                               data-idx="${idx}">
                        ${changeHint}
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
                               name="additional_payments[${idx}][reference]"
                               class="form-control form-control-sm excess-ref-input"
                               maxlength="60"
                               placeholder="${defaultPh}"
                               value="${esc(p.reference || '')}"
                               data-idx="${idx}">
                    </div>
                `;
            }

            card.innerHTML = `
                <div class="row g-2 align-items-center">
                    <div class="col-6">
                        <select name="additional_payments[${idx}][method]" class="form-select form-select-sm excess-method-select" data-idx="${idx}">
                            <option value="cash" ${p.method === 'cash' ? 'selected' : ''} ${cashAvailableInOther ? 'disabled' : ''}>Efectivo</option>
                            <option value="transfer" ${p.method === 'transfer' ? 'selected' : ''}>Transferencia</option>
                            <option value="nequi" ${p.method === 'nequi' ? 'selected' : ''}>Nequi</option>
                            <option value="daviplata" ${p.method === 'daviplata' ? 'selected' : ''}>Daviplata</option>
                            <option value="card" ${p.method === 'card' ? 'selected' : ''}>Tarjeta</option>
                            <option value="other" ${p.method === 'other' ? 'selected' : ''}>Otro</option>
                        </select>
                    </div>
                    <div class="col-${additionalPayments.length > 1 ? '4' : '6'}">
                        <input type="number"
                               name="additional_payments[${idx}][amount]"
                               class="form-control form-control-sm text-end font-monospace fw-bold excess-amount-input"
                               min="1" step="0.01"
                               value="${amt > 0 ? amt : ''}"
                               data-idx="${idx}" required>
                    </div>
                    ${additionalPayments.length > 1 ? `
                        <div class="col-2 text-end">
                            <button type="button" class="btn btn-sm btn-outline-danger rounded-circle excess-remove-btn" data-idx="${idx}" title="Quitar método">
                                <i class="bi bi-x-lg"></i>
                            </button>
                        </div>
                    ` : ''}
                </div>
                ${extraFieldHtml}
            `;

            excessContainer.appendChild(card);
        });

        excessContainer.querySelectorAll('.excess-method-select').forEach(sel => {
            sel.addEventListener('change', function () {
                const idx = parseInt(this.dataset.idx, 10);
                const newMethod = this.value;
                additionalPayments[idx].method = newMethod;
                if (newMethod !== 'cash') {
                    // Limpia cash_received de inmediato para evitar valores residuales
                    additionalPayments[idx].cash_received = null;
                    if ((newMethod === 'nequi' || newMethod === 'daviplata') && !additionalPayments[idx].reference) {
                        additionalPayments[idx].reference = newMethod === 'nequi' ? 'Nequi' : 'Daviplata';
                    }
                } else {
                    additionalPayments[idx].reference = '';
                }
                renderExcessPayments(targetExcess);
                updateExcessCoverage(targetExcess);
            });
        });

        excessContainer.querySelectorAll('.excess-amount-input').forEach(inp => {
            inp.addEventListener('input', function () {
                const idx = parseInt(this.dataset.idx, 10);
                additionalPayments[idx].amount = Math.max(0, round2(this.value));
                updateExcessCoverage(targetExcess);
                if (additionalPayments[idx].method === 'cash') {
                    const card = this.closest('.card');
                    const recInp = card?.querySelector('.excess-cash-received');
                    const hintEl = card?.querySelector('.mt-2 .small');
                    if (recInp && hintEl) {
                        const a = additionalPayments[idx].amount;
                        const r = recInp.value !== '' ? round2(recInp.value) : null;
                        if (r !== null) {
                            if (r + 0.01 < a) {
                                hintEl.className = 'small text-danger fw-semibold mt-1';
                                hintEl.textContent = `Faltan $${fmtCop(round2(a - r))} en efectivo`;
                            } else {
                                hintEl.className = 'small text-success fw-semibold mt-1';
                                hintEl.textContent = `Cambio / Vuelto: $${fmtCop(Math.max(0, round2(r - a)))}`;
                            }
                        } else {
                            hintEl.className = 'small text-muted mt-1';
                            hintEl.textContent = `Pago exacto ($${fmtCop(a)}) si se deja vacío`;
                        }
                    }
                }
            });
        });

        excessContainer.querySelectorAll('.excess-cash-received').forEach(inp => {
            inp.addEventListener('input', function () {
                const idx = parseInt(this.dataset.idx, 10);
                additionalPayments[idx].cash_received = this.value !== '' ? Math.max(0, round2(this.value)) : null;
                updateExcessCoverage(targetExcess);
                const hintEl = this.parentElement?.querySelector('.small');
                if (hintEl) {
                    const a = round2(additionalPayments[idx].amount);
                    const r = additionalPayments[idx].cash_received;
                    if (r !== null) {
                        if (r + 0.01 < a) {
                            hintEl.className = 'small text-danger fw-semibold mt-1';
                            hintEl.textContent = `Faltan $${fmtCop(round2(a - r))} en efectivo`;
                        } else {
                            hintEl.className = 'small text-success fw-semibold mt-1';
                            hintEl.textContent = `Cambio / Vuelto: $${fmtCop(Math.max(0, round2(r - a)))}`;
                        }
                    } else {
                        hintEl.className = 'small text-muted mt-1';
                        hintEl.textContent = `Pago exacto ($${fmtCop(a)}) si se deja vacío`;
                    }
                }
            });
        });

        excessContainer.querySelectorAll('.excess-ref-input').forEach(inp => {
            inp.addEventListener('input', function () {
                const idx = parseInt(this.dataset.idx, 10);
                additionalPayments[idx].reference = this.value;
            });
        });

        excessContainer.querySelectorAll('.excess-remove-btn').forEach(btn => {
            btn.addEventListener('click', function () {
                const idx = parseInt(this.dataset.idx, 10);
                additionalPayments.splice(idx, 1);
                renderExcessPayments(targetExcess);
                updateExcessCoverage(targetExcess);
            });
        });

        updateExcessCoverage(targetExcess);
    }

    function updateExcessCoverage(targetExcess) {
        const entered = round2(additionalPayments.reduce((s, p) => s + round2(p.amount), 0));
        excessEnteredEl.textContent = '$' + fmtCop(entered);
        excessTargetEl.textContent = '$' + fmtCop(targetExcess);

        const diff = round2(targetExcess - entered);
        let cashValid = true;
        additionalPayments.forEach(p => {
            if (p.method === 'cash' && p.cash_received !== null && p.cash_received !== undefined && p.cash_received !== '') {
                if (round2(p.cash_received) + 0.01 < round2(p.amount)) {
                    cashValid = false;
                }
            }
        });

        const hasPositiveAll = additionalPayments.length > 0 && additionalPayments.every(p => round2(p.amount) > 0);
        const exactMatch = Math.abs(diff) <= 0.01 && hasPositiveAll;

        if (exactMatch && cashValid) {
            excessStatusEl.className = 'mt-1 fw-semibold text-center text-success';
            excessStatusEl.textContent = `Excedente cubierto ($${fmtCop(targetExcess)})`;
            btnSubmit.disabled = false;
        } else if (!cashValid) {
            excessStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            excessStatusEl.textContent = 'El efectivo recibido es menor al monto asignado';
            btnSubmit.disabled = true;
        } else if (diff > 0.01) {
            excessStatusEl.className = 'mt-1 fw-semibold text-center text-warning-emphasis';
            excessStatusEl.textContent = `Faltan $${fmtCop(diff)} por asignar`;
            btnSubmit.disabled = true;
        } else {
            excessStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            excessStatusEl.textContent = `Sobran $${fmtCop(Math.abs(diff))} en los medios de pago`;
            btnSubmit.disabled = true;
        }
    }

    if (btnAddExcess) {
        btnAddExcess.addEventListener('click', () => {
            if (additionalPayments.length >= 5) return;
            const entered = round2(additionalPayments.reduce((s, p) => s + round2(p.amount), 0));
            const remaining = Math.max(0, round2(lastExcessTarget - entered));
            const hasCash = additionalPayments.some(p => p.method === 'cash');
            additionalPayments.push({
                method: hasCash ? 'transfer' : 'cash',
                amount: remaining,
                reference: '',
                cash_received: null,
            });
            renderExcessPayments(lastExcessTarget);
        });
    }

    function recalc() {
        let returnedTotal = 0;
        qtyInputs.forEach(inp => {
            const q = Math.max(0, parseFloat(inp.value) || 0);
            const u = parseFloat(inp.dataset.unitValue) || 0;
            returnedTotal += q * u;
        });
        returnedTotal = round2(returnedTotal);

        const isEx = typeInput.value === 'exchange';
        let exchangeTotal = 0;
        if (isEx) {
            exchangeRows.forEach(r => {
                const uPrice = (r.price_type === 'wholesale' && parseFloat(r.wholesale_price || 0) > 0)
                    ? parseFloat(r.wholesale_price)
                    : parseFloat(r.sale_price || 0);
                exchangeTotal += r.quantity * uPrice;
            });
            exchangeTotal = round2(exchangeTotal);
        }

        document.getElementById('dispReturnedTotal').textContent = '$' + fmtCop(returnedTotal);
        document.getElementById('dispExchangeRow').classList.toggle('d-none', !isEx);
        document.getElementById('dispExchangeTotal').textContent = '$' + fmtCop(exchangeTotal);

        const diff = round2(exchangeTotal - returnedTotal);
        const refundGroup = document.getElementById('refundMethodGroup');
        const addGroup = document.getElementById('additionalPaymentGroup');
        const zeroBanner = document.getElementById('zeroMovementBanner');
        const zeroText = document.getElementById('zeroMovementText');
        const creditOffsetEl = document.getElementById('dispCreditOffset');
        const sLabel = document.getElementById('settlementLabel');
        const sAmt = document.getElementById('settlementAmount');

        refundGroup.classList.add('d-none');
        addGroup.classList.add('d-none');
        zeroBanner.classList.add('d-none');
        if (creditOffsetEl) creditOffsetEl.textContent = '$0';

        // Deshabilitar campos ocultos para no enviar payload basura
        if (refundSelect) refundSelect.disabled = true;
        if (refundRefInput) refundRefInput.disabled = true;

        if (returnedTotal <= 0) {
            sLabel.textContent = 'Selecciona cantidades a devolver';
            sAmt.textContent = '$0';
            sAmt.className = 'fs-4 font-monospace text-muted';
            lastExcessTarget = 0;
            additionalPayments = [];
            if (excessContainer) excessContainer.innerHTML = '';
            btnSubmit.disabled = true;
            return;
        }

        if (isEx && exchangeRows.length === 0) {
            sLabel.textContent = 'Agrega el producto de cambio';
            sAmt.textContent = '$' + fmtCop(returnedTotal);
            sAmt.className = 'fs-4 font-monospace text-warning-emphasis';
            lastExcessTarget = 0;
            additionalPayments = [];
            if (excessContainer) excessContainer.innerHTML = '';
            btnSubmit.disabled = true;
            return;
        }

        if (diff < 0) {
            lastExcessTarget = 0;
            additionalPayments = [];
            if (excessContainer) excessContainer.innerHTML = '';

            const fav = Math.abs(diff);
            const offset = saleBalance > 0 ? Math.min(saleBalance, fav) : 0;
            const refund = Math.max(0, round2(fav - offset));
            if (creditOffsetEl) creditOffsetEl.textContent = '$' + fmtCop(offset);

            if (refund > 0) {
                refundGroup.classList.remove('d-none');
                if (refundSelect) refundSelect.disabled = false;
                if (refundRefInput) refundRefInput.disabled = false;
                syncRefundMethodUi();
                sLabel.textContent = 'A Reembolsar al Cliente';
                sAmt.textContent = '$' + fmtCop(refund);
                sAmt.className = 'fs-4 font-monospace text-danger';
            } else {
                zeroBanner.classList.remove('d-none');
                zeroText.textContent = 'Cubierto 100 % mediante cruce a Cartera (sin salida de caja)';
                sLabel.textContent = 'Abonado a Saldo de Cartera';
                sAmt.textContent = '$' + fmtCop(offset);
                sAmt.className = 'fs-4 font-monospace text-primary';
            }
            btnSubmit.disabled = false;
        } else if (diff > 0) {
            addGroup.classList.remove('d-none');
            sLabel.textContent = 'Excedente a Pagar por el Cliente';
            sAmt.textContent = '$' + fmtCop(diff);
            sAmt.className = 'fs-4 font-monospace text-success';

            if (additionalPayments.length === 0) {
                additionalPayments = [{ method: 'cash', amount: diff, reference: '', cash_received: null }];
            } else if (additionalPayments.length === 1 && Math.abs(lastExcessTarget - diff) > 0.01) {
                additionalPayments[0].amount = diff;
            }
            lastExcessTarget = diff;
            renderExcessPayments(diff);
        } else {
            lastExcessTarget = 0;
            additionalPayments = [];
            if (excessContainer) excessContainer.innerHTML = '';
            zeroBanner.classList.remove('d-none');
            zeroText.textContent = 'Sin movimiento de dinero en caja';
            sLabel.textContent = 'Cambio Mano a Mano (Saldo $0)';
            sAmt.textContent = '$0';
            sAmt.className = 'fs-4 font-monospace text-dark';
            btnSubmit.disabled = false;
        }
    }

    function renderExchange() {
        exBody.innerHTML = '';
        if (exchangeRows.length === 0) {
            exBody.appendChild(exEmpty);
            recalc();
            return;
        }
        exchangeRows.forEach((row, idx) => {
            const wPrice = parseFloat(row.wholesale_price || 0);
            const hasWholesale = Number.isFinite(wPrice) && wPrice > 0;
            const activePrice = (row.price_type === 'wholesale' && hasWholesale) ? wPrice : parseFloat(row.sale_price || 0);
            const activeType = (row.price_type === 'wholesale' && hasWholesale) ? 'wholesale' : 'retail';
            const tierToggleHtml = hasWholesale
                ? `<div class="btn-group btn-group-sm mt-1" role="group">
                       <button type="button" class="btn ${activeType !== 'wholesale' ? 'btn-dark active' : 'btn-outline-secondary'} py-0 px-1 ex-tier-btn" data-idx="${idx}" data-tier="retail" style="font-size:0.68rem;">Detal</button>
                       <button type="button" class="btn ${activeType === 'wholesale' ? 'btn-warning text-dark fw-bold active' : 'btn-outline-secondary'} py-0 px-1 ex-tier-btn" data-idx="${idx}" data-tier="wholesale" style="font-size:0.68rem;">Mayor</button>
                   </div>`
                : '';

            const variantBadge = row.variant_label
                ? `<span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size: 0.68rem;">Talla: ${esc(row.variant_label)}</span>`
                : '';
            const variantHidden = row.product_variant_id
                ? `<input type="hidden" name="exchange_items[${idx}][product_variant_id]" value="${row.product_variant_id}">`
                : '';

            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td>
                    <span class="fw-semibold">${esc(row.name)}</span>
                    ${variantBadge}
                    <small class="text-muted d-block font-monospace">${esc(row.sku)}</small>
                    <input type="hidden" name="exchange_items[${idx}][product_id]" value="${row.id}">
                    ${variantHidden}
                    <input type="hidden" name="exchange_items[${idx}][price_type]" value="${activeType}">
                </td>
                <td class="text-center font-monospace">${row.stock}</td>
                <td class="text-center">
                    <input type="number" name="exchange_items[${idx}][quantity]" value="${row.quantity}" min="1" max="${row.stock}"
                           class="form-control form-control-sm text-center font-monospace ex-qty" data-idx="${idx}">
                </td>
                <td class="text-end font-monospace">
                    <div>$${fmtCop(activePrice)}</div>
                    ${tierToggleHtml}
                </td>
                <td class="text-end font-monospace fw-semibold">$${fmtCop(row.quantity * activePrice)}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-outline-danger rounded-circle ex-rem" data-idx="${idx}"><i class="bi bi-trash3"></i></button>
                </td>
            `;
            exBody.appendChild(tr);
        });
        exBody.querySelectorAll('.ex-qty').forEach(inp => inp.addEventListener('change', function () {
            const i = parseInt(this.dataset.idx, 10);
            exchangeRows[i].quantity = Math.max(1, Math.min(exchangeRows[i].stock, parseInt(this.value, 10) || 1));
            renderExchange();
        }));
        exBody.querySelectorAll('.ex-tier-btn').forEach(btn => btn.addEventListener('click', function () {
            const i = parseInt(this.dataset.idx, 10);
            if (!exchangeRows[i]) return;
            exchangeRows[i].price_type = this.dataset.tier === 'wholesale' ? 'wholesale' : 'retail';
            renderExchange();
        }));
        exBody.querySelectorAll('.ex-rem').forEach(b => b.addEventListener('click', function () {
            exchangeRows.splice(parseInt(this.dataset.idx, 10), 1);
            renderExchange();
        }));
        recalc();
    }

    btnReturn.addEventListener('click', () => {
        typeInput.value = 'return';
        btnReturn.className = 'btn btn-sm py-2 fw-semibold btn-primary';
        btnExchange.className = 'btn btn-sm py-2 fw-semibold btn-outline-info';
        exchangeCard.classList.add('d-none');
        updateSubmitButtonText();
        recalc();
    });

    btnExchange.addEventListener('click', () => {
        typeInput.value = 'exchange';
        btnReturn.className = 'btn btn-sm py-2 fw-semibold btn-outline-primary';
        btnExchange.className = 'btn btn-sm py-2 fw-semibold btn-info text-white';
        exchangeCard.classList.remove('d-none');
        updateSubmitButtonText();
        recalc();
    });

    function addExchangeProduct(prod, chosenVariant = null) {
        if (!prod) return;

        if (prod.has_variants && Array.isArray(prod.variants) && prod.variants.length > 0 && !chosenVariant) {
            window.openVariantPickerModal(prod, {
                allowZeroStock: false,
                subtitle: 'Selecciona la talla de reemplazo a entregar al cliente:',
                onSelect: function (variantObj) {
                    addExchangeProduct(prod, variantObj);
                }
            });
            return;
        }

        const variantId = chosenVariant ? parseInt(chosenVariant.id, 10) : null;
        const variantLabel = chosenVariant ? (chosenVariant.size_label || '') : null;
        const effectiveSku = chosenVariant ? (chosenVariant.sku || prod.sku || '') : (prod.sku || '');
        const effectiveStock = chosenVariant ? parseFloat(chosenVariant.stock || 0) : parseFloat(prod.stock || 0);

        if (effectiveStock <= 0) {
            return;
        }

        const existing = exchangeRows.find(r => parseInt(r.id, 10) === parseInt(prod.id, 10) && (r.product_variant_id || null) === (variantId || null));
        if (existing) {
            existing.quantity = Math.min(effectiveStock, existing.quantity + 1);
        } else {
            exchangeRows.push({
                ...prod,
                product_variant_id: variantId,
                variant_label: variantLabel,
                sku: effectiveSku,
                stock: effectiveStock,
                price_type: 'retail',
                quantity: 1
            });
        }
        renderExchange();
    }

    if (exSelect) {
        exSelect.addEventListener('change', function () {
            const id = parseInt(this.value, 10);
            if (!id) return;
            const prod = catalog.find(p => p.id === id);
            if (prod) {
                addExchangeProduct(prod, null);
            }
            this.selectedIndex = 0;
        });
    }

    qtyInputs.forEach(inp => inp.addEventListener('input', recalc));
    updateSubmitButtonText();
    recalc();
});
</script>
@include('products.partials.variant-picker-modal')
@endsection

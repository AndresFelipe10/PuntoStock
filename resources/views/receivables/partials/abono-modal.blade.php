{{-- Modal reutilizable para Registrar Abono de Cartera (Simple o Mixto) --}}
<style>
    #registerAbonoModal .modal-dialog {
        max-height: calc(100dvh - 1.5rem);
        height: auto;
        margin: 0.75rem auto;
    }
    #registerAbonoModal .modal-content {
        display: flex;
        flex-direction: column;
        max-height: calc(100dvh - 1.5rem);
        overflow: hidden;
    }
    @media (min-width: 576px) {
        #registerAbonoModal .modal-dialog {
            max-height: calc(100dvh - 2rem);
            margin: 1rem auto;
        }
        #registerAbonoModal .modal-content {
            max-height: calc(100dvh - 2rem);
        }
    }
    #registerAbonoModal .modal-header,
    #registerAbonoModal .modal-footer {
        flex-shrink: 0;
    }
    #registerAbonoModal .modal-body {
        flex: 1 1 auto;
        min-height: 0;
        overflow-y: auto;
        overscroll-behavior: contain;
        -webkit-overflow-scrolling: touch;
    }
</style>

<div class="modal fade" id="registerAbonoModal" tabindex="-1" aria-labelledby="registerAbonoModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <form method="POST" action="" id="registerAbonoForm" class="modal-content rounded-4 border-0 shadow">
            @csrf
            <div class="modal-header border-bottom py-3 px-4">
                <h5 class="modal-title fw-bold" id="registerAbonoModalLabel">
                    <i class="bi bi-cash-coin text-primary me-2"></i>Registrar Abono
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-3 p-sm-4">
                <div class="bg-light rounded-3 p-2 px-3 border mb-3 small">
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Factura:</span>
                        <strong class="font-monospace" id="abonoModalInvoice">—</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Cliente:</span>
                        <strong id="abonoModalCustomer">—</strong>
                    </div>
                    <div class="d-flex justify-content-between border-top pt-1 mt-1">
                        <span class="text-muted fw-semibold">Saldo Pendiente:</span>
                        <strong class="text-danger font-monospace fs-6" id="abonoModalBalanceDisplay">$0</strong>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="abono_amount" class="form-label small fw-semibold text-secondary mb-1">Valor del Abono (COP) <span class="text-danger">*</span></label>
                    <div class="input-group">
                        <span class="input-group-text">$</span>
                        <input type="number" step="0.01" min="1" id="abono_amount" name="amount" class="form-control fw-bold font-monospace" required>
                        <button type="button" class="btn btn-outline-primary btn-sm fw-semibold" id="btnAbonoSaldoTotal">Saldo total</button>
                    </div>
                </div>

                {{-- Constructor Interactivo de Medios de Pago (1 a 5 líneas, máx. 1 en efectivo) --}}
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2 gap-2 flex-wrap">
                        <label class="form-label small fw-bold text-dark mb-0">
                            <i class="bi bi-wallet2 text-primary me-1"></i>Medios de Pago del Abono
                        </label>
                        <button type="button" class="btn btn-outline-primary btn-sm rounded-pill py-0 px-3 fw-semibold" id="btnAddAbonoPayment">
                            <i class="bi bi-plus-circle me-1"></i>Agregar método
                        </button>
                    </div>

                    <div id="abonoPaymentLinesContainer"></div>

                    <div class="p-2 rounded-3 border bg-light small mt-2" id="abonoCoverageBox">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Total Medios de Pago:</span>
                            <strong class="font-monospace" id="abonoEnteredTotal">$0</strong>
                        </div>
                        <div class="d-flex justify-content-between mt-1">
                            <span class="text-muted">Valor del Abono:</span>
                            <strong class="font-monospace" id="abonoTargetAmount">$0</strong>
                        </div>
                        <div class="mt-1 fw-semibold text-center" id="abonoCoverageStatus"></div>
                    </div>
                </div>

                <div class="mb-0">
                    <label for="abono_notes" class="form-label small fw-semibold text-secondary mb-1">Notas (Opcional)</label>
                    <textarea id="abono_notes" name="notes" class="form-control form-control-sm" rows="2" maxlength="500" placeholder="Observaciones del abono..."></textarea>
                </div>
            </div>
            <div class="modal-footer border-top bg-light py-2 px-4">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-3" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4 fw-semibold" id="btnSaveAbono">
                    <i class="bi bi-check2-circle me-1"></i> Guardar Abono
                </button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('registerAbonoForm');
    const invoiceEl = document.getElementById('abonoModalInvoice');
    const customerEl = document.getElementById('abonoModalCustomer');
    const balanceDisplayEl = document.getElementById('abonoModalBalanceDisplay');
    const amountInput = document.getElementById('abono_amount');
    const notesInput = document.getElementById('abono_notes');
    const btnSaldoTotal = document.getElementById('btnAbonoSaldoTotal');
    const btnAddLine = document.getElementById('btnAddAbonoPayment');
    const linesContainer = document.getElementById('abonoPaymentLinesContainer');
    const enteredTotalEl = document.getElementById('abonoEnteredTotal');
    const targetAmountEl = document.getElementById('abonoTargetAmount');
    const coverageStatusEl = document.getElementById('abonoCoverageStatus');
    const btnSave = document.getElementById('btnSaveAbono');

    let currentMaxBalance = 0;
    let abonoPayments = [];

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
                return `<div class="small text-danger fw-semibold mt-1 abono-cash-hint">Faltan ${fmtCop(round2(amt - rec))} en efectivo</div>`;
            }
            return `<div class="small text-success fw-semibold mt-1 abono-cash-hint">Cambio / Vuelto: ${fmtCop(Math.max(0, round2(rec - amt)))}</div>`;
        }
        return `<div class="small text-muted mt-1 abono-cash-hint">Pago exacto (${fmtCop(amt)}) si se deja vacío</div>`;
    }

    function updateCoverage() {
        if (!linesContainer || !enteredTotalEl || !targetAmountEl || !coverageStatusEl || !btnSave) return;

        const targetAmount = round2(amountInput ? amountInput.value : 0);
        const enteredTotal = round2(abonoPayments.reduce((sum, p) => sum + round2(p.amount), 0));

        enteredTotalEl.textContent = fmtCop(enteredTotal);
        targetAmountEl.textContent = fmtCop(targetAmount);

        let cashValid = true;
        abonoPayments.forEach(p => {
            if (p.method === 'cash' && p.cash_received !== null && p.cash_received !== undefined && p.cash_received !== '') {
                if (round2(p.cash_received) + 0.01 < round2(p.amount)) {
                    cashValid = false;
                }
            }
        });

        const hasPositiveAll = abonoPayments.length > 0 && abonoPayments.every(p => round2(p.amount) > 0);
        const diff = round2(targetAmount - enteredTotal);
        const exactMatch = Math.abs(diff) <= 0.01 && hasPositiveAll;

        if (targetAmount <= 0) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            coverageStatusEl.textContent = 'Ingresa un valor de abono mayor a $0';
            btnSave.disabled = true;
        } else if (currentMaxBalance > 0 && (targetAmount - currentMaxBalance) > 0.01) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            coverageStatusEl.textContent = `El abono supera el saldo pendiente (${fmtCop(currentMaxBalance)})`;
            btnSave.disabled = true;
        } else if (!cashValid) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            coverageStatusEl.textContent = 'El efectivo recibido es menor al monto asignado';
            btnSave.disabled = true;
        } else if (exactMatch) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-success';
            coverageStatusEl.textContent = `Abono cubierto (${fmtCop(targetAmount)})`;
            btnSave.disabled = false;
        } else if (diff > 0.01) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-warning-emphasis';
            coverageStatusEl.textContent = `Faltan ${fmtCop(diff)} por asignar`;
            btnSave.disabled = true;
        } else {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            coverageStatusEl.textContent = `Sobran ${fmtCop(Math.abs(diff))} en los medios de pago`;
            btnSave.disabled = true;
        }
    }

    function renderPaymentLines() {
        if (!linesContainer) return;
        linesContainer.innerHTML = '';

        if (btnAddLine) {
            btnAddLine.disabled = abonoPayments.length >= 5;
        }

        abonoPayments.forEach((p, idx) => {
            const card = document.createElement('div');
            card.className = 'card border rounded-3 p-2 mb-2 bg-white shadow-none';
            const isCash = p.method === 'cash';
            const amt = round2(p.amount);
            const cashAvailableElsewhere = abonoPayments.some((other, oIdx) => oIdx !== idx && other.method === 'cash');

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
                                   class="form-control font-monospace abono-cash-received"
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
                               class="form-control form-control-sm abono-ref-input"
                               maxlength="60"
                               placeholder="${defaultPh}"
                               value="${esc(p.reference || '')}"
                               data-idx="${idx}">
                    </div>
                `;
            }

            const amountColClass = abonoPayments.length > 1 ? 'col-9 col-sm-4' : 'col-12 col-sm-6';

            card.innerHTML = `
                <div class="row g-2 align-items-center">
                    <div class="col-12 col-sm-6">
                        <select name="payments[${idx}][method]" class="form-select form-select-sm abono-method-select" data-idx="${idx}">
                            <option value="cash" ${p.method === 'cash' ? 'selected' : ''} ${cashAvailableElsewhere ? 'disabled' : ''}>Efectivo</option>
                            <option value="transfer" ${p.method === 'transfer' ? 'selected' : ''}>Transferencia Bancaria</option>
                            <option value="nequi" ${p.method === 'nequi' ? 'selected' : ''}>Nequi</option>
                            <option value="daviplata" ${p.method === 'daviplata' ? 'selected' : ''}>Daviplata</option>
                            <option value="card" ${p.method === 'card' ? 'selected' : ''}>Tarjeta débito/crédito</option>
                            <option value="other" ${p.method === 'other' ? 'selected' : ''}>Otro</option>
                        </select>
                    </div>
                    <div class="${amountColClass}">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">$</span>
                            <input type="number"
                                   name="payments[${idx}][amount]"
                                   class="form-control text-end font-monospace fw-bold abono-line-amount"
                                   min="1" step="0.01"
                                   value="${amt > 0 ? amt : ''}"
                                   data-idx="${idx}" required>
                        </div>
                    </div>
                    ${abonoPayments.length > 1 ? `
                        <div class="col-3 col-sm-2 text-end">
                            <button type="button" class="btn btn-sm btn-outline-danger rounded-circle abono-remove-line" data-idx="${idx}" title="Quitar método">
                                <i class="bi bi-x-lg"></i>
                            </button>
                        </div>
                    ` : ''}
                </div>
                ${extraFieldHtml}
            `;

            linesContainer.appendChild(card);
        });

        linesContainer.querySelectorAll('.abono-method-select').forEach(sel => {
            sel.addEventListener('change', function () {
                const idx = parseInt(this.dataset.idx, 10);
                const newMethod = this.value;
                abonoPayments[idx].method = newMethod;
                if (newMethod !== 'cash') {
                    // Limpiar cash_received de inmediato para evitar basura residual
                    abonoPayments[idx].cash_received = null;
                    if ((newMethod === 'nequi' || newMethod === 'daviplata') && !abonoPayments[idx].reference) {
                        abonoPayments[idx].reference = newMethod === 'nequi' ? 'Nequi' : 'Daviplata';
                    }
                } else {
                    abonoPayments[idx].reference = '';
                }
                renderPaymentLines();
                updateCoverage();
            });
        });

        linesContainer.querySelectorAll('.abono-line-amount').forEach(inp => {
            inp.addEventListener('input', function () {
                const idx = parseInt(this.dataset.idx, 10);
                abonoPayments[idx].amount = Math.max(0, round2(this.value));
                updateCoverage();
                if (abonoPayments[idx].method === 'cash') {
                    const card = this.closest('.card');
                    const hintEl = card ? card.querySelector('.abono-cash-hint') : null;
                    if (hintEl) {
                        const tmp = document.createElement('div');
                        tmp.innerHTML = cashHintMarkup(abonoPayments[idx].amount, abonoPayments[idx].cash_received);
                        const nextHint = tmp.firstElementChild;
                        if (nextHint) {
                            hintEl.className = nextHint.className;
                            hintEl.textContent = nextHint.textContent;
                        }
                    }
                }
            });
        });

        linesContainer.querySelectorAll('.abono-cash-received').forEach(inp => {
            inp.addEventListener('input', function () {
                const idx = parseInt(this.dataset.idx, 10);
                abonoPayments[idx].cash_received = this.value !== '' ? Math.max(0, round2(this.value)) : null;
                updateCoverage();
                const card = this.closest('.card');
                const hintEl = card ? card.querySelector('.abono-cash-hint') : null;
                if (hintEl) {
                    const tmp = document.createElement('div');
                    tmp.innerHTML = cashHintMarkup(round2(abonoPayments[idx].amount), abonoPayments[idx].cash_received);
                    const nextHint = tmp.firstElementChild;
                    if (nextHint) {
                        hintEl.className = nextHint.className;
                        hintEl.textContent = nextHint.textContent;
                    }
                }
            });
        });

        linesContainer.querySelectorAll('.abono-ref-input').forEach(inp => {
            inp.addEventListener('input', function () {
                const idx = parseInt(this.dataset.idx, 10);
                abonoPayments[idx].reference = this.value;
            });
        });

        linesContainer.querySelectorAll('.abono-remove-line').forEach(btn => {
            btn.addEventListener('click', function () {
                const idx = parseInt(this.dataset.idx, 10);
                abonoPayments.splice(idx, 1);
                renderPaymentLines();
                updateCoverage();
            });
        });

        updateCoverage();
    }

    function openAbonoModalFromTrigger(btn) {
        currentMaxBalance = round2(btn.dataset.balance || 0);
        if (form) form.action = btn.dataset.action || '';
        if (invoiceEl) invoiceEl.textContent = btn.dataset.invoice || '—';
        if (customerEl) customerEl.textContent = btn.dataset.customer || '—';
        if (balanceDisplayEl) balanceDisplayEl.textContent = fmtCop(currentMaxBalance);
        if (amountInput) {
            amountInput.value = currentMaxBalance;
            amountInput.max = currentMaxBalance;
        }
        if (notesInput) notesInput.value = '';

        abonoPayments = [{
            method: 'cash',
            amount: currentMaxBalance,
            reference: '',
            cash_received: null,
        }];
        renderPaymentLines();
    }

    document.querySelectorAll('.btn-open-abono').forEach(btn => {
        btn.addEventListener('click', function () {
            openAbonoModalFromTrigger(this);
        });
    });

    if (btnAddLine) {
        btnAddLine.addEventListener('click', function () {
            if (abonoPayments.length >= 5) return;
            const targetAmount = round2(amountInput ? amountInput.value : 0);
            const enteredTotal = round2(abonoPayments.reduce((sum, p) => sum + round2(p.amount), 0));
            const remaining = Math.max(0, round2(targetAmount - enteredTotal));
            const hasCash = abonoPayments.some(p => p.method === 'cash');

            abonoPayments.push({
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

    if (btnSaldoTotal) {
        btnSaldoTotal.addEventListener('click', function () {
            if (amountInput) {
                amountInput.value = currentMaxBalance;
                if (abonoPayments.length === 1) {
                    abonoPayments[0].amount = currentMaxBalance;
                    renderPaymentLines();
                } else {
                    updateCoverage();
                }
            }
        });
    }

    if (amountInput) {
        amountInput.addEventListener('input', function () {
            const newTarget = Math.max(0, round2(this.value));
            if (abonoPayments.length === 1) {
                abonoPayments[0].amount = newTarget;
                const firstAmtInput = linesContainer ? linesContainer.querySelector('.abono-line-amount') : null;
                if (firstAmtInput) {
                    firstAmtInput.value = newTarget > 0 ? newTarget : '';
                }
                if (abonoPayments[0].method === 'cash') {
                    const hintEl = linesContainer ? linesContainer.querySelector('.abono-cash-hint') : null;
                    if (hintEl) {
                        const tmp = document.createElement('div');
                        tmp.innerHTML = cashHintMarkup(newTarget, abonoPayments[0].cash_received);
                        const nextHint = tmp.firstElementChild;
                        if (nextHint) {
                            hintEl.className = nextHint.className;
                            hintEl.textContent = nextHint.textContent;
                        }
                    }
                }
            }
            updateCoverage();
        });
    }
});
</script>

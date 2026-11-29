{{-- Modal reutilizable para Registrar Pago / Abono a Proveedor (Simple o Mixto) --}}
<style>
    #registerPurchasePaymentModal .modal-dialog {
        max-height: calc(100dvh - 1.5rem);
        height: auto;
        margin: 0.75rem auto;
    }
    #registerPurchasePaymentModal .modal-content {
        display: flex;
        flex-direction: column;
        max-height: calc(100dvh - 1.5rem);
        overflow: hidden;
    }
    @media (min-width: 576px) {
        #registerPurchasePaymentModal .modal-dialog {
            max-height: calc(100dvh - 2rem);
            margin: 1rem auto;
        }
        #registerPurchasePaymentModal .modal-content {
            max-height: calc(100dvh - 2rem);
        }
    }
    #registerPurchasePaymentModal .modal-header,
    #registerPurchasePaymentModal .modal-footer {
        flex-shrink: 0;
    }
    #registerPurchasePaymentModal .modal-body {
        flex: 1 1 auto;
        min-height: 0;
        overflow-y: auto;
        overscroll-behavior: contain;
        -webkit-overflow-scrolling: touch;
    }
</style>

<div class="modal fade" id="registerPurchasePaymentModal" tabindex="-1" aria-labelledby="registerPurchasePaymentModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <form method="POST" action="" id="registerPurchasePaymentForm" class="modal-content rounded-4 border-0 shadow">
            @csrf
            <div class="modal-header border-bottom py-3 px-4">
                <h5 class="modal-title fw-bold" id="registerPurchasePaymentModalLabel">
                    <i class="bi bi-cash-coin text-primary me-2"></i>Registrar Pago a Proveedor
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-3 p-sm-4">
                <div class="bg-light rounded-3 p-2 px-3 border mb-3 small">
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Compra:</span>
                        <strong class="font-monospace" id="ppModalPurchaseNumber">—</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Factura Proveedor:</span>
                        <strong class="font-monospace" id="ppModalSupplierInvoice">—</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Proveedor:</span>
                        <strong id="ppModalSupplierName">—</strong>
                    </div>
                    <div class="d-flex justify-content-between border-top pt-1 mt-1">
                        <span class="text-muted fw-semibold">Saldo Pendiente por Pagar:</span>
                        <strong class="text-danger font-monospace fs-6" id="ppModalBalanceDisplay">$0</strong>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-7">
                        <label for="pp_amount" class="form-label small fw-semibold text-secondary mb-1">Valor del Pago (COP) <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="number" step="0.01" min="1" id="pp_amount" name="amount" class="form-control fw-bold font-monospace" required>
                            <button type="button" class="btn btn-outline-primary btn-sm fw-semibold" id="btnPpSaldoTotal">Saldo total</button>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <label for="pp_payment_date" class="form-label small fw-semibold text-secondary mb-1">Fecha y Hora del Pago</label>
                        <input type="datetime-local" id="pp_payment_date" name="payment_date" class="form-control" value="{{ now('America/Bogota')->format('Y-m-d\TH:i') }}">
                    </div>
                </div>

                {{-- Constructor Interactivo de Medios de Pago (1 a 5 líneas, máx. 1 en efectivo) --}}
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2 gap-2 flex-wrap">
                        <label class="form-label small fw-bold text-dark mb-0">
                            <i class="bi bi-wallet2 text-primary me-1"></i>Medios de Pago Utilizados
                        </label>
                        <button type="button" class="btn btn-outline-primary btn-sm rounded-pill py-0 px-3 fw-semibold" id="btnAddPpLine">
                            <i class="bi bi-plus-circle me-1"></i>Agregar método
                        </button>
                    </div>

                    <div id="ppPaymentLinesContainer"></div>

                    <div class="p-2 rounded-3 border bg-light small mt-2">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Total Medios de Pago:</span>
                            <strong class="font-monospace" id="ppEnteredTotal">$0</strong>
                        </div>
                        <div class="d-flex justify-content-between mt-1">
                            <span class="text-muted">Valor del Abono:</span>
                            <strong class="font-monospace" id="ppTargetAmount">$0</strong>
                        </div>
                        <div class="mt-1 fw-semibold text-center" id="ppCoverageStatus"></div>
                    </div>
                </div>

                <div class="mb-0">
                    <label for="pp_notes" class="form-label small fw-semibold text-secondary mb-1">Notas del Comprobante (Opcional)</label>
                    <textarea id="pp_notes" name="notes" rows="2" class="form-control" placeholder="Ej. Transferencia Bancolombia factura proveedor..."></textarea>
                </div>
            </div>
            <div class="modal-footer border-top py-3 px-4 bg-white">
                <button type="button" class="btn btn-light border px-4" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary fw-semibold px-4" id="btnSavePurchasePayment">
                    <i class="bi bi-check-circle me-1"></i>Guardar Pago
                </button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modalEl = document.getElementById('registerPurchasePaymentModal');
    if (!modalEl) return;

    const formEl = document.getElementById('registerPurchasePaymentForm');
    const purchaseNumEl = document.getElementById('ppModalPurchaseNumber');
    const supplierInvEl = document.getElementById('ppModalSupplierInvoice');
    const supplierNameEl = document.getElementById('ppModalSupplierName');
    const balanceDisplayEl = document.getElementById('ppModalBalanceDisplay');
    const amountInput = document.getElementById('pp_amount');
    const btnSaldoTotal = document.getElementById('btnPpSaldoTotal');
    const linesContainer = document.getElementById('ppPaymentLinesContainer');
    const btnAddLine = document.getElementById('btnAddPpLine');
    const enteredTotalEl = document.getElementById('ppEnteredTotal');
    const targetAmountEl = document.getElementById('ppTargetAmount');
    const coverageStatusEl = document.getElementById('ppCoverageStatus');
    const btnSave = document.getElementById('btnSavePurchasePayment');

    let currentMaxBalance = 0;
    let ppLines = [];

    function round2(n) {
        const num = parseFloat(n);
        if (!Number.isFinite(num)) return 0;
        return Math.round((num + Number.EPSILON) * 100) / 100;
    }

    function fmtCop(val) {
        const num = round2(val);
        return '$' + num.toLocaleString('es-CO', {
            minimumFractionDigits: num % 1 !== 0 ? 2 : 0,
            maximumFractionDigits: 2
        });
    }

    function escHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function updateCoverage() {
        const targetAmount = round2(amountInput ? amountInput.value : 0);
        const enteredTotal = round2(ppLines.reduce((sum, l) => sum + round2(l.amount), 0));

        enteredTotalEl.textContent = fmtCop(enteredTotal);
        targetAmountEl.textContent = fmtCop(targetAmount);

        const hasPositiveAll = ppLines.length > 0 && ppLines.every(l => round2(l.amount) > 0);
        const diff = round2(targetAmount - enteredTotal);
        const exactMatch = Math.abs(diff) <= 0.01 && hasPositiveAll;

        if (targetAmount <= 0) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            coverageStatusEl.textContent = 'Ingresa un valor de pago mayor a $0';
            btnSave.disabled = true;
        } else if (currentMaxBalance > 0 && (targetAmount - currentMaxBalance) > 0.01) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            coverageStatusEl.textContent = `El monto supera el saldo pendiente (${fmtCop(currentMaxBalance)})`;
            btnSave.disabled = true;
        } else if (exactMatch) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-success';
            coverageStatusEl.textContent = `Pago cubierto (${fmtCop(targetAmount)})`;
            btnSave.disabled = false;
        } else if (diff > 0.01) {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-warning-emphasis';
            coverageStatusEl.textContent = `Faltan ${fmtCop(diff)} por asignar`;
            btnSave.disabled = true;
        } else {
            coverageStatusEl.className = 'mt-1 fw-semibold text-center text-danger';
            coverageStatusEl.textContent = `Sobrepasa el monto en ${fmtCop(Math.abs(diff))}`;
            btnSave.disabled = true;
        }
    }

    function renderLines() {
        const hasCash = ppLines.some(l => l.method === 'cash');
        linesContainer.innerHTML = ppLines.map((l, idx) => {
            const isCash = l.method === 'cash';
            const cashOptDisabled = (!isCash && hasCash) ? 'disabled' : '';
            const safeAmount = (l.amount === '' || l.amount === null || l.amount === undefined) ? '' : l.amount;
            const safeRef = escHtml(l.reference ?? '');

            return `
            <div class="card border shadow-none rounded-3 p-2 mb-2 bg-white" data-pp-line-idx="${idx}">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="badge bg-light text-secondary border">Pago #${idx + 1}</span>
                    ${ppLines.length > 1
                        ? `<button type="button" class="btn btn-sm btn-link text-danger p-0 text-decoration-none btn-remove-pp-line" data-idx="${idx}">Quitar</button>`
                        : ''}
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label small text-muted mb-0">Método</label>
                        <select name="payments[${idx}][method]" class="form-select form-select-sm pp-method-select" data-idx="${idx}" required>
                            <option value="cash" ${l.method === 'cash' ? 'selected' : ''} ${cashOptDisabled}>Efectivo</option>
                            <option value="transfer" ${l.method === 'transfer' ? 'selected' : ''}>Transferencia / Nequi / Daviplata</option>
                            <option value="card" ${l.method === 'card' ? 'selected' : ''}>Tarjeta débito/crédito</option>
                            <option value="other" ${l.method === 'other' ? 'selected' : ''}>Otro</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small text-muted mb-0">Monto ($)</label>
                        <input type="number" name="payments[${idx}][amount]" step="0.01" min="0.01"
                               class="form-control form-control-sm fw-bold font-monospace pp-amount-input"
                               data-idx="${idx}" value="${safeAmount}" required>
                    </div>
                    ${!isCash ? `
                    <div class="col-12">
                        <input type="text" name="payments[${idx}][reference]" maxlength="60"
                               class="form-control form-control-sm pp-ref-input" data-idx="${idx}"
                               value="${safeRef}" placeholder="N° comprobante, banco, Nequi o referencia (Opcional)">
                    </div>` : ''}
                </div>
            </div>`;
        }).join('');

        if (btnAddLine) {
            btnAddLine.disabled = ppLines.length >= 5;
        }
        updateCoverage();
    }

    linesContainer.addEventListener('change', function (e) {
        if (!e.target.classList.contains('pp-method-select')) return;
        const idx = parseInt(e.target.dataset.idx, 10);
        const newMethod = e.target.value;
        ppLines[idx].method = newMethod;
        if (newMethod === 'cash') {
            ppLines[idx].reference = '';
        }
        renderLines();
    });

    linesContainer.addEventListener('input', function (e) {
        const idx = parseInt(e.target.dataset.idx, 10);
        if (e.target.classList.contains('pp-amount-input')) {
            ppLines[idx].amount = e.target.value;
            updateCoverage();
        } else if (e.target.classList.contains('pp-ref-input')) {
            ppLines[idx].reference = e.target.value;
        }
    });

    linesContainer.addEventListener('click', function (e) {
        const btn = e.target.closest('.btn-remove-pp-line');
        if (!btn || ppLines.length <= 1) return;
        const idx = parseInt(btn.dataset.idx, 10);
        ppLines.splice(idx, 1);
        renderLines();
    });

    if (btnAddLine) {
        btnAddLine.addEventListener('click', function () {
            if (ppLines.length >= 5) return;
            const targetAmount = round2(amountInput ? amountInput.value : 0);
            const entered = round2(ppLines.reduce((sum, l) => sum + round2(l.amount), 0));
            const remaining = Math.max(0, round2(targetAmount - entered));
            const hasCash = ppLines.some(l => l.method === 'cash');

            ppLines.push({
                method: hasCash ? 'transfer' : 'cash',
                amount: remaining > 0 ? remaining : '',
                reference: ''
            });
            renderLines();
        });
    }

    if (amountInput) {
        amountInput.addEventListener('input', function () {
            if (ppLines.length === 1) {
                ppLines[0].amount = amountInput.value;
                const inputInLine = linesContainer.querySelector('.pp-amount-input[data-idx="0"]');
                if (inputInLine) {
                    inputInLine.value = amountInput.value;
                }
            }
            updateCoverage();
        });
    }

    if (btnSaldoTotal) {
        btnSaldoTotal.addEventListener('click', function () {
            if (currentMaxBalance <= 0) return;
            const bal = round2(currentMaxBalance);
            amountInput.value = bal;
            if (ppLines.length === 1) {
                ppLines[0].amount = bal;
                renderLines();
            } else {
                updateCoverage();
            }
        });
    }

    modalEl.addEventListener('show.bs.modal', function (event) {
        const trigger = event.relatedTarget;
        if (!trigger) return;

        const actionUrl = trigger.getAttribute('data-action') || '';
        const purchaseNum = trigger.getAttribute('data-purchase-number') || '—';
        const supplierInv = trigger.getAttribute('data-supplier-invoice') || 'Sin número';
        const supplierName = trigger.getAttribute('data-supplier-name') || '—';
        const rawBal = parseFloat(trigger.getAttribute('data-balance') || '0');

        currentMaxBalance = round2(rawBal);
        formEl.action = actionUrl;
        purchaseNumEl.textContent = purchaseNum;
        supplierInvEl.textContent = supplierInv;
        supplierNameEl.textContent = supplierName;
        balanceDisplayEl.textContent = fmtCop(currentMaxBalance);

        amountInput.max = currentMaxBalance;
        amountInput.value = currentMaxBalance;

        ppLines = [{
            method: 'cash',
            amount: currentMaxBalance,
            reference: ''
        }];
        renderLines();
    });

    formEl.addEventListener('submit', function () {
        if (btnSave.disabled) return;
        btnSave.disabled = true;
        btnSave.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Guardando...';
    });
});
</script>

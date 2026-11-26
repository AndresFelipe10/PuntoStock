{{-- Modal reutilizable para Registrar Abono de Cartera --}}
<div class="modal fade" id="registerAbonoModal" tabindex="-1" aria-labelledby="registerAbonoModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content rounded-4 border-0 shadow">
            <form method="POST" action="" id="registerAbonoForm">
                @csrf
                <div class="modal-header border-bottom">
                    <h5 class="modal-title fw-bold" id="registerAbonoModalLabel">
                        <i class="bi bi-cash-coin text-primary me-2"></i>Registrar Abono
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="bg-light rounded-3 p-3 border mb-3 small">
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
                        <label for="abono_amount" class="form-label small fw-semibold text-secondary">Valor del Abono (COP) <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="number" step="0.01" min="1" id="abono_amount" name="amount" class="form-control fw-bold font-monospace" required>
                            <button type="button" class="btn btn-outline-primary btn-sm" id="btnAbonoSaldoTotal">Saldo total</button>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="abono_method" class="form-label small fw-semibold text-secondary">Método de Pago <span class="text-danger">*</span></label>
                        <select id="abono_method" name="method" class="form-select" required>
                            <option value="cash">Efectivo</option>
                            <option value="nequi">Nequi</option>
                            <option value="daviplata">Daviplata</option>
                            <option value="transfer">Transferencia Bancaria</option>
                            <option value="card">Tarjeta débito/crédito</option>
                            <option value="other">Otro</option>
                        </select>
                    </div>

                    <div class="mb-3" id="abonoCashReceivedGroup">
                        <label for="abono_cash_received" class="form-label small fw-semibold text-secondary">Efectivo Recibido (Opcional)</label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="number" step="0.01" min="0" id="abono_cash_received" name="cash_received" class="form-control font-monospace" placeholder="Igual al abono">
                        </div>
                        <div class="small mt-1 fw-semibold text-success d-none" id="abonoChangePreview"></div>
                    </div>

                    <div class="mb-3 d-none" id="abonoReferenceGroup">
                        <label for="abono_reference" class="form-label small fw-semibold text-secondary">Referencia / Comprobante (Opcional)</label>
                        <input type="text" id="abono_reference" name="reference" class="form-control" maxlength="60" placeholder="Ej. Ref Nequi 12345">
                    </div>

                    <div class="mb-0">
                        <label for="abono_notes" class="form-label small fw-semibold text-secondary">Notas (Opcional)</label>
                        <textarea id="abono_notes" name="notes" class="form-control" rows="2" maxlength="500" placeholder="Observaciones del abono..."></textarea>
                    </div>
                </div>
                <div class="modal-footer border-top bg-light">
                    <button type="button" class="btn btn-outline-secondary rounded-pill px-3" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary rounded-pill px-4 fw-semibold">
                        <i class="bi bi-check2-circle me-1"></i> Guardar Abono
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('registerAbonoForm');
    const invoiceEl = document.getElementById('abonoModalInvoice');
    const customerEl = document.getElementById('abonoModalCustomer');
    const balanceDisplayEl = document.getElementById('abonoModalBalanceDisplay');
    const amountInput = document.getElementById('abono_amount');
    const methodSelect = document.getElementById('abono_method');
    const cashGroup = document.getElementById('abonoCashReceivedGroup');
    const cashInput = document.getElementById('abono_cash_received');
    const changePreview = document.getElementById('abonoChangePreview');
    const refGroup = document.getElementById('abonoReferenceGroup');
    const btnSaldoTotal = document.getElementById('btnAbonoSaldoTotal');
    let currentMaxBalance = 0;

    function fmtCop(val) {
        return '$' + Math.round(parseFloat(val) || 0).toLocaleString('es-CO');
    }

    function updateCashChange() {
        if (!methodSelect || !amountInput || !cashInput || !changePreview) return;
        const isCash = methodSelect.value === 'cash';
        if (cashGroup) cashGroup.classList.toggle('d-none', !isCash);
        if (refGroup) refGroup.classList.toggle('d-none', isCash);

        if (!isCash || cashInput.value.trim() === '') {
            changePreview.classList.add('d-none');
            changePreview.textContent = '';
            return;
        }

        const amt = parseFloat(amountInput.value) || 0;
        const rec = parseFloat(cashInput.value) || 0;
        const change = rec - amt;
        changePreview.classList.remove('d-none');
        if (change >= 0) {
            changePreview.className = 'small mt-1 fw-semibold text-success';
            changePreview.textContent = 'Cambio / Vuelto: ' + fmtCop(change);
        } else {
            changePreview.className = 'small mt-1 fw-semibold text-danger';
            changePreview.textContent = 'Falta efectivo por ' + fmtCop(Math.abs(change));
        }
    }

    document.querySelectorAll('.btn-open-abono').forEach(btn => {
        btn.addEventListener('click', function () {
            currentMaxBalance = parseFloat(this.dataset.balance) || 0;
            if (form) form.action = this.dataset.action || '';
            if (invoiceEl) invoiceEl.textContent = this.dataset.invoice || '';
            if (customerEl) customerEl.textContent = this.dataset.customer || '';
            if (balanceDisplayEl) balanceDisplayEl.textContent = fmtCop(currentMaxBalance);
            if (amountInput) {
                amountInput.value = currentMaxBalance;
                amountInput.max = currentMaxBalance;
            }
            if (cashInput) cashInput.value = '';
            if (methodSelect) methodSelect.value = 'cash';
            updateCashChange();
        });
    });

    if (btnSaldoTotal) {
        btnSaldoTotal.addEventListener('click', function () {
            if (amountInput) {
                amountInput.value = currentMaxBalance;
                updateCashChange();
            }
        });
    }

    if (methodSelect) methodSelect.addEventListener('change', updateCashChange);
    if (amountInput) amountInput.addEventListener('input', updateCashChange);
    if (cashInput) cashInput.addEventListener('input', updateCashChange);
});
</script>

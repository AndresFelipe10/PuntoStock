{{-- Modal Corporativo para Anulación de Abono --}}
<div class="modal fade" id="cancelAbonoModal" tabindex="-1" aria-labelledby="cancelAbonoModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4 overflow-hidden">
            <div class="modal-header bg-danger text-white py-3 px-4">
                <h5 class="modal-title fw-bold d-flex align-items-center" id="cancelAbonoModalLabel">
                    <i class="bi bi-x-circle-fill me-2 fs-5"></i> Anular Abono de Cartera
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-4 text-center">
                <div class="text-danger mb-3">
                    <i class="bi bi-exclamation-triangle-fill display-4"></i>
                </div>
                <h5 class="fw-bold text-dark mb-2">¿Estás seguro de anular este abono?</h5>
                <div class="alert alert-light border rounded-3 p-3 text-start small mb-3">
                    <div class="mb-1">
                        <span class="text-muted">Recibo de Abono:</span>
                        <strong class="font-monospace text-dark" id="cancelAbonoReceipt">—</strong>
                    </div>
                    <div>
                        <span class="text-muted">Valor Abonado:</span>
                        <strong class="font-monospace text-danger" id="cancelAbonoAmount">$0</strong>
                    </div>
                </div>
                <div class="alert alert-warning border-0 small mb-0 text-start">
                    <i class="bi bi-info-circle me-1"></i>
                    El saldo pendiente de la factura asociada se restaurará automáticamente al anular este abono. Esta acción no se puede deshacer.
                </div>
            </div>
            <div class="modal-footer bg-light px-4 py-3 justify-content-end gap-2 border-0">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">
                    Volver
                </button>
                <form method="POST" action="" id="cancelAbonoForm">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold">
                        <i class="bi bi-x-circle me-1"></i> Sí, Anular Abono
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const cancelForm = document.getElementById('cancelAbonoForm');
    const receiptEl = document.getElementById('cancelAbonoReceipt');
    const amountEl = document.getElementById('cancelAbonoAmount');

    document.querySelectorAll('.btn-open-cancel-abono').forEach(btn => {
        btn.addEventListener('click', function () {
            if (cancelForm) cancelForm.action = this.dataset.action || '';
            if (receiptEl) receiptEl.textContent = this.dataset.receipt || '—';
            if (amountEl) amountEl.textContent = this.dataset.amount || '$0';
        });
    });
});
</script>

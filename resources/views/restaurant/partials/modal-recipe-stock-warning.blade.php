{{-- Modal Corporativo de Advertencia de Stock en Insumos de Receta --}}
<div class="modal fade" id="modalRecipeStockWarning" tabindex="-1" aria-labelledby="modalRecipeStockWarningLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold text-dark d-flex align-items-center" id="modalRecipeStockWarningLabel">
                    <i class="bi bi-exclamation-triangle-fill text-warning me-2 fs-4"></i>
                    Aviso de Stock en Insumos de Receta
                </h5>
                <button type="button" class="btn-close" id="btnRecipeWarningClose" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body py-3">
                <p class="text-secondary mb-3">
                    El plato <strong class="text-dark" id="recipeWarningDishName">[Nombre del Plato]</strong> requiere insumos cuyo stock registrado en sistema es insuficiente:
                </p>
                <div class="p-3 bg-light rounded-3 border mb-3">
                    <ul class="mb-0 ps-3 text-secondary" id="recipeWarningIngredientsList">
                        <!-- Llenado dinámicamente -->
                    </ul>
                </div>
                <div class="alert alert-warning py-2 px-3 small rounded-3 mb-0">
                    <i class="bi bi-info-circle-fill me-1"></i>
                    La preparación en cocina continuará y podrá registrar el plato. Recuerde ingresar luego las facturas o compras correspondientes en <strong>Inventario</strong> para mantener las existencias al día.
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-outline-secondary px-3 rounded-pill" id="btnRecipeWarningCancel">
                    <i class="bi bi-x-circle me-1"></i> Cancelar
                </button>
                <button type="button" class="btn btn-warning px-4 rounded-pill fw-semibold text-dark" id="btnRecipeWarningConfirm">
                    <i class="bi bi-check-circle-fill me-1"></i> Sí, registrar plato
                </button>
            </div>
        </div>
    </div>
</div>

<script>
function showRecipeStockWarningModal(dishName, ingredients, onConfirm, onCancel) {
    const modalEl = document.getElementById('modalRecipeStockWarning');
    if (!modalEl || !ingredients || ingredients.length === 0) {
        if (typeof onConfirm === 'function') onConfirm();
        return;
    }

    const dishNameEl = document.getElementById('recipeWarningDishName');
    const listEl = document.getElementById('recipeWarningIngredientsList');
    const btnConfirm = document.getElementById('btnRecipeWarningConfirm');
    const btnCancel = document.getElementById('btnRecipeWarningCancel');
    const btnClose = document.getElementById('btnRecipeWarningClose');

    if (dishNameEl) dishNameEl.textContent = dishName;
    if (listEl) {
        listEl.innerHTML = '';
        ingredients.forEach(ing => {
            const li = document.createElement('li');
            li.className = 'mb-1';
            const avail = Number(ing.stock).toLocaleString('es-CO');
            const req = Number(ing.required).toLocaleString('es-CO');
            li.innerHTML = `<strong>${ing.name}</strong> (Disponible: <span class="text-danger fw-bold">${avail} ${ing.unit}</span> / Requerido: ${req} ${ing.unit})`;
            listEl.appendChild(li);
        });
    }

    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    let resolved = false;

    function cleanup() {
        btnConfirm?.removeEventListener('click', handleConfirm);
        btnCancel?.removeEventListener('click', handleCancel);
        btnClose?.removeEventListener('click', handleCancel);
    }

    function handleConfirm() {
        if (resolved) return;
        resolved = true;
        cleanup();
        modal.hide();
        if (typeof onConfirm === 'function') onConfirm();
    }

    function handleCancel() {
        if (resolved) return;
        resolved = true;
        cleanup();
        modal.hide();
        if (typeof onCancel === 'function') onCancel();
    }

    btnConfirm?.addEventListener('click', handleConfirm);
    btnCancel?.addEventListener('click', handleCancel);
    btnClose?.addEventListener('click', handleCancel);

    modal.show();
}
</script>

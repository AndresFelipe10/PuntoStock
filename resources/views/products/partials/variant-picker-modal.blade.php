<div class="modal fade" id="retailVariantPickerModal" tabindex="-1" aria-labelledby="retailVariantPickerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header border-bottom px-4 py-3" style="background-color: #1B2A49; color: #FFFFFF;">
                <div class="pe-2">
                    <h5 class="modal-title fw-bold mb-0 text-white" id="retailVariantPickerModalLabel">
                        <i class="bi bi-rulers me-2" style="color: #E8A317;"></i>Seleccionar Talla / Variante
                    </h5>
                    <small class="text-white-50 d-block" id="variantPickerProductMeta"></small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-4" style="background-color: #F8FAFC;">
                <p class="small text-secondary mb-3 fw-semibold" id="variantPickerSubtitle">
                    Elige la talla o variante que deseas agregar:
                </p>
                <div class="mb-3 d-none" id="variantPickerFilterWrap">
                    <input type="text"
                           id="variantPickerFilterInput"
                           class="form-control form-control-sm rounded-3"
                           placeholder="Filtrar talla o SKU..."
                           autocomplete="off"
                           style="min-height: 40px;">
                </div>
                <div class="row g-2" id="variantPickerButtonsGrid"></div>
                <div class="alert alert-warning small d-none mt-3 mb-0" id="variantPickerEmptyAlert">
                    <i class="bi bi-exclamation-triangle me-1"></i> No hay tallas disponibles que coincidan con tu búsqueda.
                </div>
            </div>
            <div class="modal-footer border-top bg-white px-4 py-2 d-flex justify-content-between align-items-center">
                <small class="text-muted">Precio único aplicado según tarifa vigente del producto.</small>
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal" style="min-height: 44px;">
                    Cerrar
                </button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    if (window.openVariantPickerModal) return;

    function formatStockVal(raw) {
        const num = Number(raw || 0);
        if (!Number.isFinite(num)) return '0';
        return Number.isInteger(num) ? String(num) : num.toFixed(2).replace(/\.?0+$/, '');
    }

    window.openVariantPickerModal = function (product, options) {
        options = options || {};
        const modalEl = document.getElementById('retailVariantPickerModal');
        if (!modalEl || typeof bootstrap === 'undefined') return;

        const metaEl = document.getElementById('variantPickerProductMeta');
        const subtitleEl = document.getElementById('variantPickerSubtitle');
        const filterWrap = document.getElementById('variantPickerFilterWrap');
        const filterInput = document.getElementById('variantPickerFilterInput');
        const gridEl = document.getElementById('variantPickerButtonsGrid');
        const emptyAlert = document.getElementById('variantPickerEmptyAlert');

        const variants = Array.isArray(product?.variants) ? product.variants.filter(v => v.is_active !== false) : [];
        const allowZeroStock = Boolean(options.allowZeroStock);

        if (metaEl) {
            metaEl.textContent = (product?.name || 'Producto') + (product?.sku ? ' · SKU Base: ' + product.sku : '');
        }
        if (subtitleEl && options.subtitle) {
            subtitleEl.textContent = options.subtitle;
        }
        if (filterWrap && filterInput) {
            filterInput.value = '';
            filterWrap.classList.toggle('d-none', variants.length <= 6);
        }

        const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);

        function renderButtons(query) {
            if (!gridEl) return;
            gridEl.innerHTML = '';
            const q = String(query || '').trim().toLowerCase();
            const filtered = variants.filter(v => {
                if (!q) return true;
                return String(v.size_label || '').toLowerCase().includes(q)
                    || String(v.sku || '').toLowerCase().includes(q);
            });

            if (emptyAlert) {
                emptyAlert.classList.toggle('d-none', filtered.length > 0);
            }

            filtered.forEach(v => {
                const stockNum = Number(v.stock || 0);
                const disabled = !allowZeroStock && stockNum <= 0;

                const col = document.createElement('div');
                col.className = 'col-6 col-sm-4';

                const btn = document.createElement('button');
                btn.type = 'button';
                btn.disabled = disabled;
                btn.className = disabled
                    ? 'btn btn-light border text-muted w-100 text-start p-2 rounded-3 d-flex flex-column justify-content-between opacity-75'
                    : 'btn btn-outline-dark bg-white border w-100 text-start p-2 rounded-3 d-flex flex-column justify-content-between shadow-sm';
                btn.style.minHeight = '64px';
                if (!disabled) {
                    btn.style.borderColor = '#1B2A49';
                }

                const topRow = document.createElement('div');
                topRow.className = 'd-flex justify-content-between align-items-center w-100 gap-1 mb-1';

                const sizeSpan = document.createElement('span');
                sizeSpan.className = 'fw-bold fs-6';
                sizeSpan.style.color = disabled ? '#6c757d' : '#1B2A49';
                sizeSpan.textContent = v.size_label || 'Única';

                const stockBadge = document.createElement('span');
                stockBadge.className = stockNum > 0
                    ? 'badge bg-success-subtle text-success border border-success-subtle rounded-pill'
                    : 'badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill';
                stockBadge.style.fontSize = '0.7rem';
                stockBadge.textContent = stockNum > 0
                    ? (formatStockVal(stockNum) + ' disp.')
                    : (allowZeroStock ? '0 stock' : 'Sin stock');

                topRow.appendChild(sizeSpan);
                topRow.appendChild(stockBadge);

                const skuDiv = document.createElement('div');
                skuDiv.className = 'font-monospace text-muted text-truncate w-100';
                skuDiv.style.fontSize = '0.7rem';
                skuDiv.textContent = v.sku || '';

                btn.appendChild(topRow);
                btn.appendChild(skuDiv);

                if (!disabled) {
                    btn.addEventListener('click', function () {
                        bsModal.hide();
                        if (typeof options.onSelect === 'function') {
                            options.onSelect(v, product);
                        }
                    });
                }

                col.appendChild(btn);
                gridEl.appendChild(col);
            });
        }

        if (filterInput) {
            filterInput.oninput = function () {
                renderButtons(this.value);
            };
        }

        renderButtons('');
        bsModal.show();
    };
})();
</script>

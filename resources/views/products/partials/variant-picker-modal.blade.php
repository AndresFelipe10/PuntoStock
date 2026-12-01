<style>
    .variant-picker-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
    }

    @media (min-width: 576px) {
        .variant-picker-grid {
            grid-template-columns: repeat(auto-fill, minmax(145px, 1fr));
        }
    }

    .variant-size-card {
        appearance: none;
        width: 100%;
        min-height: 62px;
        background-color: #FFFFFF;
        border: 1px solid #E2E8F0;
        border-radius: 10px;
        padding: 10px 12px;
        text-align: left;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 4px;
        transition: border-color 0.15s ease, background-color 0.15s ease;
        cursor: pointer;
    }

    .variant-size-card:hover:not(:disabled),
    .variant-size-card:focus-visible:not(:disabled) {
        border-color: #0D6EFD;
        background-color: #F8FAFF;
        outline: none;
    }

    .variant-size-card:disabled {
        background-color: #F8FAFC;
        border-color: #E2E8F0;
        cursor: not-allowed;
        opacity: 0.72;
    }

    #retailVariantPickerModal .modal-body {
        max-height: min(64vh, 440px);
        overflow-y: auto;
    }
</style>

<div class="modal fade" id="retailVariantPickerModal" tabindex="-1" aria-labelledby="retailVariantPickerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content rounded-4 border-0 shadow">
            <div class="modal-header bg-white border-bottom px-4 py-3">
                <div class="pe-2">
                    <h5 class="modal-title fw-bold fs-6 mb-0" style="color: #0F172A;" id="retailVariantPickerModalLabel">
                        <i class="bi bi-rulers text-primary me-2"></i>Seleccionar Talla / Variante
                    </h5>
                    <div class="text-muted small mt-1" id="variantPickerProductMeta"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-4 bg-white">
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
                <div class="variant-picker-grid" id="variantPickerButtonsGrid"></div>
                <div class="alert alert-warning small d-none mt-3 mb-0" id="variantPickerEmptyAlert">
                    <i class="bi bi-exclamation-triangle me-1"></i> No hay tallas disponibles que coincidan con tu búsqueda.
                </div>
            </div>
            <div class="modal-footer border-top bg-light px-4 py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <small class="text-muted">Tarifa vigente aplicada automáticamente</small>
                <button type="button" class="btn btn-light border btn-sm px-3 ms-auto" data-bs-dismiss="modal" style="min-height: 38px;">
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
            metaEl.textContent = (product?.name || 'Producto') + (product?.sku ? ' · SKU: ' + product.sku : '');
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
                const minStockNum = Number(v.min_stock || 0);
                const disabled = !allowZeroStock && stockNum <= 0;

                const btn = document.createElement('button');
                btn.type = 'button';
                btn.disabled = disabled;
                btn.className = 'variant-size-card';

                const topRow = document.createElement('div');
                topRow.className = 'd-flex justify-content-between align-items-center w-100 gap-1';

                const sizeSpan = document.createElement('span');
                sizeSpan.className = 'fw-bold';
                sizeSpan.style.fontSize = '0.95rem';
                sizeSpan.style.color = disabled ? '#64748B' : '#0F172A';
                sizeSpan.textContent = v.size_label || 'Única';

                const stockBadge = document.createElement('span');
                stockBadge.className = 'badge rounded-pill fw-semibold';
                stockBadge.style.fontSize = '0.7rem';

                if (stockNum <= 0) {
                    stockBadge.style.backgroundColor = '#F1F5F9';
                    stockBadge.style.color = '#64748B';
                    stockBadge.style.border = '1px solid #E2E8F0';
                    stockBadge.textContent = allowZeroStock ? '0 stock' : 'Agotado';
                } else if (minStockNum > 0 && stockNum <= minStockNum) {
                    stockBadge.style.backgroundColor = '#FEF3C7';
                    stockBadge.style.color = '#92400E';
                    stockBadge.style.border = '1px solid #FDE68A';
                    stockBadge.textContent = formatStockVal(stockNum) + ' disp.';
                } else {
                    stockBadge.style.backgroundColor = '#ECFDF5';
                    stockBadge.style.color = '#065F46';
                    stockBadge.style.border = '1px solid #A7F3D0';
                    stockBadge.textContent = formatStockVal(stockNum) + ' disp.';
                }

                topRow.appendChild(sizeSpan);
                topRow.appendChild(stockBadge);

                const skuDiv = document.createElement('div');
                skuDiv.className = 'font-monospace text-muted text-truncate w-100';
                skuDiv.style.fontSize = '0.72rem';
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

                gridEl.appendChild(btn);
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

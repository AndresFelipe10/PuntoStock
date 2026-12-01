@php
    $editingProduct = $product ?? null;
    $hasVariantHistory = $editingProduct ? $editingProduct->hasVariantHistory() : false;
    $hasVariantsEnabled = old('has_variants', $editingProduct?->has_variants ? '1' : '0') == '1';

    $oldVariants = old('variants');
    if (is_array($oldVariants)) {
        $initialVariants = collect($oldVariants)->values()->map(function ($row) use ($editingProduct) {
            $vid = ! empty($row['id']) ? (int) $row['id'] : null;
            $existing = ($editingProduct && $vid)
                ? $editingProduct->variants->firstWhere('id', $vid)
                : null;
            return [
                'id' => $vid,
                'size_label' => (string) ($row['size_label'] ?? ''),
                'sku' => (string) ($row['sku'] ?? ''),
                'stock' => (string) ($row['stock'] ?? '0'),
                'min_stock' => (string) ($row['min_stock'] ?? '2'),
                'is_active' => array_key_exists('is_active', $row)
                    ? filter_var($row['is_active'], FILTER_VALIDATE_BOOLEAN)
                    : true,
                'has_history' => $existing ? $existing->hasTransactionalHistory() : false,
            ];
        })->all();
    } elseif ($editingProduct && $editingProduct->relationLoaded('variants') && $editingProduct->variants->isNotEmpty()) {
        $initialVariants = $editingProduct->variants->map(function ($v) {
            return [
                'id' => $v->id,
                'size_label' => (string) $v->size_label,
                'sku' => (string) $v->sku,
                'stock' => \App\Models\Product::formatQuantityValue($v->stock),
                'min_stock' => \App\Models\Product::formatQuantityValue($v->min_stock),
                'is_active' => (bool) $v->is_active,
                'has_history' => $v->hasTransactionalHistory(),
            ];
        })->values()->all();
    } else {
        $initialVariants = [];
    }

    $variantValidationErrors = [];
    if ($errors->any()) {
        foreach ($errors->getMessages() as $key => $msgs) {
            if (str_starts_with($key, 'variants') || $key === 'has_variants') {
                foreach ($msgs as $m) {
                    $variantValidationErrors[] = $m;
                }
            }
        }
    }
@endphp

<style>
    #retailVariantBuilderCard .variant-preset-pill {
        --bs-btn-color: #334155;
        --bs-btn-bg: #FFFFFF;
        --bs-btn-border-color: #CBD5E1;
        --bs-btn-hover-color: #0D6EFD;
        --bs-btn-hover-bg: #EEF4FF;
        --bs-btn-hover-border-color: #0D6EFD;
        --bs-btn-active-color: #0D6EFD;
        --bs-btn-active-bg: #EEF4FF;
        --bs-btn-active-border-color: #0D6EFD;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.375rem;
        min-height: 36px;
        max-width: 100%;
        background-color: #FFFFFF;
        border: 1px solid #CBD5E1;
        color: #334155;
        font-weight: 500;
        white-space: normal;
        text-align: center;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;
    }

    #retailVariantBuilderCard .variant-preset-pill i {
        color: #64748B;
        transition: color 0.15s ease;
    }

    #retailVariantBuilderCard .variant-preset-pill:hover,
    #retailVariantBuilderCard .variant-preset-pill:focus-visible {
        background-color: #EEF4FF;
        border-color: #0D6EFD;
        color: #0D6EFD;
        outline: none;
        box-shadow: 0 0 0 2px rgba(13, 110, 253, 0.14);
    }

    #retailVariantBuilderCard .variant-preset-pill:hover i,
    #retailVariantBuilderCard .variant-preset-pill:focus-visible i {
        color: #0D6EFD;
    }

    #retailVariantBuilderCard .variant-preset-pill:active,
    #retailVariantBuilderCard .variant-preset-pill.is-active,
    #retailVariantBuilderCard .variant-preset-pill.is-active:hover,
    #retailVariantBuilderCard .variant-preset-pill.is-active:focus-visible {
        background-color: #EEF4FF;
        border: 1.5px solid #0D6EFD;
        color: #0D6EFD;
        font-weight: 600;
    }

    #retailVariantBuilderCard .variant-preset-pill:active i,
    #retailVariantBuilderCard .variant-preset-pill.is-active i,
    #retailVariantBuilderCard .variant-preset-pill.is-active:hover i,
    #retailVariantBuilderCard .variant-preset-pill.is-active:focus-visible i {
        color: #0D6EFD;
    }

    #retailVariantBuilderCard .variant-custom-btn {
        --bs-btn-color: #0D6EFD;
        --bs-btn-bg: #F8FAFF;
        --bs-btn-border-color: #0D6EFD;
        --bs-btn-hover-color: #FFFFFF;
        --bs-btn-hover-bg: #0D6EFD;
        --bs-btn-hover-border-color: #0D6EFD;
        --bs-btn-active-color: #FFFFFF;
        --bs-btn-active-bg: #0D6EFD;
        --bs-btn-active-border-color: #0D6EFD;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.375rem;
        min-height: 36px;
        max-width: 100%;
        background-color: #F8FAFF;
        border: 1px dashed #0D6EFD;
        color: #0D6EFD;
        font-weight: 600;
        white-space: normal;
        text-align: center;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;
    }

    #retailVariantBuilderCard .variant-custom-btn i {
        color: #0D6EFD;
        transition: color 0.15s ease;
    }

    #retailVariantBuilderCard .variant-custom-btn:hover,
    #retailVariantBuilderCard .variant-custom-btn:focus-visible,
    #retailVariantBuilderCard .variant-custom-btn:active {
        background-color: #0D6EFD;
        border: 1px solid #0D6EFD;
        color: #FFFFFF;
        outline: none;
        box-shadow: 0 2px 6px rgba(13, 110, 253, 0.22);
    }

    #retailVariantBuilderCard .variant-custom-btn:hover i,
    #retailVariantBuilderCard .variant-custom-btn:focus-visible i,
    #retailVariantBuilderCard .variant-custom-btn:active i {
        color: #FFFFFF;
    }

    @media (max-width: 575.98px) {
        #retailVariantBuilderCard .variant-preset-pill,
        #retailVariantBuilderCard .variant-custom-btn {
            min-height: 40px;
            padding-top: 0.45rem;
            padding-bottom: 0.45rem;
        }
    }
</style>

<div class="card border rounded-3 p-3 mb-4" style="background-color: #F8FAFC; border-color: #DCE3EE !important;" id="retailVariantBuilderCard">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div>
            <div class="form-check form-switch mb-1">
                <input type="hidden" name="has_variants" value="0">
                <input class="form-check-input"
                       type="checkbox"
                       role="switch"
                       id="has_variants_toggle"
                       name="has_variants"
                       value="1"
                       {{ $hasVariantsEnabled ? 'checked' : '' }}
                       {{ $hasVariantHistory ? 'data-locked-history=1' : '' }}>
                <label class="form-check-label fw-bold" style="color: #1B2A49;" for="has_variants_toggle">
                    <i class="bi bi-rulers text-primary me-1" aria-hidden="true"></i> Este producto maneja tallas o variantes
                </label>
            </div>
            <p class="text-muted small mb-0">
                Gestiona existencias y códigos de barras independientes por talla (ej. S, M, L, XL o 38, 39, 40) manteniendo un precio único.
            </p>
        </div>

        <span class="badge bg-white text-dark border px-3 py-2 font-monospace {{ $hasVariantsEnabled ? '' : 'd-none' }}" id="variantTotalStockBadge">
            Stock total: <strong id="variantTotalStockValue" style="color: #1B2A49;">0</strong> und.
        </span>
    </div>

    @if ($hasVariantHistory)
        <div class="alert alert-info py-2 px-3 small mt-2 mb-0 rounded-3">
            <i class="bi bi-shield-lock me-1"></i>
            Este producto ya tiene historial en ventas, compras o Kardex por talla. Puedes activar/desactivar o agregar nuevas tallas sin perder la trazabilidad histórica.
        </div>
    @endif

    @if (!empty($variantValidationErrors))
        <div class="alert alert-danger py-2 px-3 small mt-2 mb-0 rounded-3">
            <ul class="mb-0 ps-3">
                @foreach (array_unique($variantValidationErrors) as $verr)
                    <li>{{ $verr }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div id="variantsPanelBody" class="mt-3 pt-3 border-top {{ $hasVariantsEnabled ? '' : 'd-none' }}">
        <div class="mb-3">
            <span class="d-block small fw-semibold text-secondary mb-2">Generador rápido de tallas:</span>
            <div class="d-flex flex-wrap align-items-center gap-2" id="variantPresetsGroup">
                <button type="button"
                        class="btn btn-sm rounded-pill px-3 variant-preset-btn variant-preset-pill"
                        data-preset="XS,S,M,L,XL,XXL"
                        aria-pressed="false">
                    <i class="bi bi-tag" aria-hidden="true"></i>
                    <span>Ropa (XS–XXL)</span>
                </button>
                <button type="button"
                        class="btn btn-sm rounded-pill px-3 variant-preset-btn variant-preset-pill"
                        data-preset="35,36,37,38,39,40"
                        aria-pressed="false">
                    <i class="bi bi-tag" aria-hidden="true"></i>
                    <span>Calzado Dama (35–40)</span>
                </button>
                <button type="button"
                        class="btn btn-sm rounded-pill px-3 variant-preset-btn variant-preset-pill"
                        data-preset="38,39,40,41,42,43"
                        aria-pressed="false">
                    <i class="bi bi-tag" aria-hidden="true"></i>
                    <span>Calzado Hombre (38–43)</span>
                </button>
                <button type="button"
                        class="btn btn-sm rounded-pill px-3 variant-preset-btn variant-preset-pill"
                        data-preset="28,30,32,34,36,38"
                        aria-pressed="false">
                    <i class="bi bi-tag" aria-hidden="true"></i>
                    <span>Jeans (28–38)</span>
                </button>
                <button type="button"
                        class="btn btn-sm rounded-pill px-3 variant-custom-btn"
                        id="btnAddCustomVariantRow">
                    <i class="bi bi-plus-circle" aria-hidden="true"></i>
                    <span>Agregar talla personalizada</span>
                </button>
            </div>
            <div id="variantPresetNotice" class="small text-muted mt-2 d-none" role="status" aria-live="polite"></div>
        </div>

        <div class="table-responsive bg-white border rounded-3">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light small text-uppercase text-muted">
                    <tr>
                        <th style="min-width: 110px;">Talla <span class="text-danger">*</span></th>
                        <th style="min-width: 170px;">SKU Escaneable <span class="text-muted fw-normal">(Opcional)</span></th>
                        <th style="width: 110px;">Stock</th>
                        <th style="width: 110px;">Stock Mín.</th>
                        <th class="text-center" style="width: 90px;">Activa</th>
                        <th class="text-center" style="width: 80px;">Acción</th>
                    </tr>
                </thead>
                <tbody id="variantsTableBody"></tbody>
            </table>
        </div>
        <p class="text-muted small mb-0 mt-2">
            <i class="bi bi-upc-scan me-1" aria-hidden="true"></i> Si dejas el SKU vacío, el sistema generará automáticamente un código único para cada talla al guardar.
        </p>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const toggle = document.getElementById('has_variants_toggle');
    const panelBody = document.getElementById('variantsPanelBody');
    const totalBadge = document.getElementById('variantTotalStockBadge');
    const totalValueEl = document.getElementById('variantTotalStockValue');
    const tbody = document.getElementById('variantsTableBody');
    const btnAddRow = document.getElementById('btnAddCustomVariantRow');
    const presetNoticeEl = document.getElementById('variantPresetNotice');
    const presetButtons = Array.from(document.querySelectorAll('#retailVariantBuilderCard .variant-preset-btn'));
    const simpleStockRow = document.getElementById('simpleStockRow');
    const parentStockInput = document.getElementById('stock');
    const parentMinStockInput = document.getElementById('min_stock');
    const parentSkuInput = document.getElementById('sku');
    const lockedByHistory = toggle?.dataset.lockedHistory === '1';

    if (!toggle || !tbody) return;

    let variantRows = @json($initialVariants);
    let activePresetValue = null;

    function escapeAttr(val) {
        return String(val ?? '')
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function normalizeLabelsList(list) {
        return list.map(s => String(s || '').trim().toLowerCase()).filter(Boolean);
    }

    function buildDefaultVariantRow(sizeLabel) {
        return {
            id: null,
            size_label: sizeLabel,
            sku: '',
            stock: '0',
            min_stock: '2',
            is_active: true,
            has_history: false,
        };
    }

    function setPresetNotice(message) {
        if (!presetNoticeEl) return;
        if (!message) {
            presetNoticeEl.textContent = '';
            presetNoticeEl.classList.add('d-none');
            return;
        }
        presetNoticeEl.textContent = message;
        presetNoticeEl.classList.remove('d-none');
    }

    function setActivePresetButton(activeBtn) {
        activePresetValue = activeBtn ? (activeBtn.dataset.preset || '') : null;
        presetButtons.forEach(btn => {
            const isMatch = Boolean(activeBtn && btn === activeBtn);
            btn.classList.toggle('is-active', isMatch);
            btn.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
        });
    }

    function detectInitialPresetButton() {
        const currentLabels = normalizeLabelsList(variantRows.map(r => r.size_label));
        if (currentLabels.length === 0) {
            setActivePresetButton(null);
            return;
        }

        const matchBtn = presetButtons.find(btn => {
            const presetLabels = normalizeLabelsList(String(btn.dataset.preset || '').split(','));
            return presetLabels.length === currentLabels.length
                && presetLabels.every((lbl, i) => lbl === currentLabels[i]);
        }) || null;

        setActivePresetButton(matchBtn);
    }

    function slugifySize(label) {
        return String(label || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toUpperCase()
            .replace(/[^A-Z0-9-]+/g, '-')
            .replace(/^-+|-+$/g, '') || 'U';
    }

    function buildSkuPlaceholder(sizeLabel) {
        const parentRaw = String(parentSkuInput?.value || '').trim().toUpperCase().replace(/[^A-Z0-9-]+/g, '');
        const base = parentRaw || 'ART';
        return base + '-' + slugifySize(sizeLabel);
    }

    function computeAndSyncTotalStock() {
        let total = 0;
        variantRows.forEach(r => {
            if (r.is_active !== false) {
                const n = parseFloat(r.stock);
                if (!Number.isNaN(n) && n > 0) total += n;
            }
        });
        total = Math.round(total * 1000) / 1000;
        if (totalValueEl) {
            totalValueEl.textContent = Number.isInteger(total) ? String(total) : total.toFixed(2).replace(/\.?0+$/, '');
        }
        if (toggle.checked && parentStockInput) {
            parentStockInput.value = String(total);
        }
    }

    function renderVariantsTable() {
        const enabled = toggle.checked;
        tbody.innerHTML = '';

        if (variantRows.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4 small">Usa los botones rápidos superiores o haz clic en "Agregar talla personalizada" para añadir tallas.</td></tr>';
            computeAndSyncTotalStock();
            return;
        }

        variantRows.forEach((row, idx) => {
            const tr = document.createElement('tr');
            const disAttr = enabled ? '' : 'disabled';
            const checkedAttr = row.is_active !== false ? 'checked' : '';
            const skuPlaceholder = buildSkuPlaceholder(row.size_label);

            let actionHtml = '';
            if (row.has_history) {
                actionHtml = '<span class="badge bg-light text-secondary border" title="Tiene movimientos o ventas históricas">Historial</span>';
            } else {
                actionHtml = `<button type="button" class="btn btn-sm btn-outline-danger rounded-circle btn-remove-variant" data-index="${idx}" title="Quitar talla" style="min-width: 38px; min-height: 38px;"><i class="bi bi-trash3"></i></button>`;
            }

            tr.innerHTML = `
                <td>
                    ${row.id ? `<input type="hidden" name="variants[${idx}][id]" value="${escapeAttr(row.id)}" ${disAttr}>` : ''}
                    <input type="text"
                           name="variants[${idx}][size_label]"
                           value="${escapeAttr(row.size_label)}"
                           class="form-control form-control-sm fw-bold var-size-input"
                           data-index="${idx}"
                           placeholder="Ej. M, 40"
                           maxlength="40"
                           ${enabled ? 'required' : ''}
                           ${disAttr}
                           style="min-height: 40px;">
                </td>
                <td>
                    <input type="text"
                           name="variants[${idx}][sku]"
                           value="${escapeAttr(row.sku)}"
                           class="form-control form-control-sm font-monospace var-sku-input"
                           data-index="${idx}"
                           placeholder="${escapeAttr(skuPlaceholder)}"
                           maxlength="60"
                           ${disAttr}
                           style="min-height: 40px;">
                </td>
                <td>
                    <input type="number"
                           step="any"
                           min="0"
                           name="variants[${idx}][stock]"
                           value="${escapeAttr(row.stock)}"
                           class="form-control form-control-sm font-monospace text-end var-stock-input"
                           data-index="${idx}"
                           ${disAttr}
                           style="min-height: 40px;">
                </td>
                <td>
                    <input type="number"
                           step="any"
                           min="0"
                           name="variants[${idx}][min_stock]"
                           value="${escapeAttr(row.min_stock)}"
                           class="form-control form-control-sm font-monospace text-end var-minstock-input"
                           data-index="${idx}"
                           ${disAttr}
                           style="min-height: 40px;">
                </td>
                <td class="text-center">
                    <input type="hidden" name="variants[${idx}][is_active]" value="0" ${disAttr}>
                    <input type="checkbox"
                           class="form-check-input var-active-check"
                           name="variants[${idx}][is_active]"
                           value="1"
                           data-index="${idx}"
                           ${checkedAttr}
                           ${disAttr}
                           style="width: 1.25rem; height: 1.25rem;">
                </td>
                <td class="text-center">${actionHtml}</td>
            `;
            tbody.appendChild(tr);
        });

        tbody.querySelectorAll('.var-size-input').forEach(inp => {
            inp.addEventListener('input', function () {
                const i = parseInt(this.dataset.index, 10);
                variantRows[i].size_label = this.value;
                const skuInp = tbody.querySelector(`.var-sku-input[data-index="${i}"]`);
                if (skuInp) skuInp.placeholder = buildSkuPlaceholder(this.value);
            });
        });

        tbody.querySelectorAll('.var-sku-input').forEach(inp => {
            inp.addEventListener('input', function () {
                const i = parseInt(this.dataset.index, 10);
                variantRows[i].sku = this.value;
            });
        });

        tbody.querySelectorAll('.var-stock-input').forEach(inp => {
            inp.addEventListener('input', function () {
                const i = parseInt(this.dataset.index, 10);
                variantRows[i].stock = this.value;
                computeAndSyncTotalStock();
            });
        });

        tbody.querySelectorAll('.var-minstock-input').forEach(inp => {
            inp.addEventListener('input', function () {
                const i = parseInt(this.dataset.index, 10);
                variantRows[i].min_stock = this.value;
            });
        });

        tbody.querySelectorAll('.var-active-check').forEach(chk => {
            chk.addEventListener('change', function () {
                const i = parseInt(this.dataset.index, 10);
                variantRows[i].is_active = this.checked;
                computeAndSyncTotalStock();
            });
        });

        tbody.querySelectorAll('.btn-remove-variant').forEach(btn => {
            btn.addEventListener('click', function () {
                const i = parseInt(this.dataset.index, 10);
                variantRows.splice(i, 1);

                if (variantRows.length === 0) {
                    setActivePresetButton(null);
                    setPresetNotice('');
                } else if (activePresetValue) {
                    const expectedLabels = normalizeLabelsList(activePresetValue.split(','));
                    const remainingKeys = new Set(normalizeLabelsList(variantRows.map(r => r.size_label)));
                    if (!expectedLabels.every(lbl => remainingKeys.has(lbl))) {
                        setActivePresetButton(null);
                    }
                }

                renderVariantsTable();
            });
        });

        computeAndSyncTotalStock();
    }

    function applyToggleState() {
        const enabled = toggle.checked;
        if (panelBody) panelBody.classList.toggle('d-none', !enabled);
        if (totalBadge) totalBadge.classList.toggle('d-none', !enabled);
        if (simpleStockRow) simpleStockRow.classList.toggle('d-none', enabled);
        if (parentStockInput) parentStockInput.required = !enabled;
        if (parentMinStockInput) parentMinStockInput.required = !enabled;

        if (enabled && variantRows.length === 0) {
            variantRows = [
                buildDefaultVariantRow('S'),
                buildDefaultVariantRow('M'),
                buildDefaultVariantRow('L'),
            ];
            setActivePresetButton(null);
            setPresetNotice('');
        }
        renderVariantsTable();
    }

    toggle.addEventListener('change', function () {
        if (lockedByHistory && !this.checked) {
            this.checked = true;
            alert('No puedes desactivar tallas porque este producto ya tiene historial en ventas, compras o movimientos por variante.');
            return;
        }
        applyToggleState();
    });

    presetButtons.forEach(btn => {
        btn.addEventListener('click', function () {
            const labels = String(this.dataset.preset || '')
                .split(',')
                .map(s => s.trim())
                .filter(Boolean);

            if (labels.length === 0) return;

            const persistedRows = variantRows.filter(r => Boolean(r.id));

            if (persistedRows.length === 0) {
                variantRows = labels.map(lbl => buildDefaultVariantRow(lbl));
                setPresetNotice('');
            } else {
                const persistedKeys = new Set(
                    persistedRows.map(r => String(r.size_label || '').trim().toLowerCase())
                );
                const nextRows = persistedRows.map(r => ({ ...r }));
                let addedCount = 0;

                labels.forEach(lbl => {
                    const key = lbl.toLowerCase();
                    if (!persistedKeys.has(key)) {
                        nextRows.push(buildDefaultVariantRow(lbl));
                        persistedKeys.add(key);
                        addedCount++;
                    }
                });

                variantRows = nextRows;
                const preservedText = persistedRows.length === 1
                    ? 'Se conservó 1 talla ya guardada en el catálogo para proteger su inventario e historial'
                    : `Se conservaron ${persistedRows.length} tallas ya guardadas en el catálogo para proteger su inventario e historial`;
                const addedText = addedCount > 0
                    ? ` y se agregaron ${addedCount} talla(s) nueva(s) del grupo seleccionado.`
                    : '; todas las tallas del grupo seleccionado ya existían.';
                setPresetNotice(preservedText + addedText);
            }

            setActivePresetButton(this);
            renderVariantsTable();
        });
    });

    if (btnAddRow) {
        btnAddRow.addEventListener('click', function () {
            variantRows.push(buildDefaultVariantRow(''));
            renderVariantsTable();
            const inputs = tbody.querySelectorAll('.var-size-input');
            if (inputs.length > 0) {
                const lastInput = inputs[inputs.length - 1];
                if (typeof lastInput.scrollIntoView === 'function') {
                    lastInput.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
                lastInput.focus();
            }
        });
    }

    if (parentSkuInput) {
        parentSkuInput.addEventListener('input', function () {
            if (!toggle.checked) return;
            tbody.querySelectorAll('.var-sku-input').forEach(inp => {
                const i = parseInt(inp.dataset.index, 10);
                if (variantRows[i]) {
                    inp.placeholder = buildSkuPlaceholder(variantRows[i].size_label);
                }
            });
        });
    }

    applyToggleState();
    detectInitialPresetButton();
});
</script>

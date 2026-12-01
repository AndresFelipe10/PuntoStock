@extends('layouts.app')

@section('title', 'Registrar Movimiento de Inventario')

@section('content')
<div class="row justify-content-center">
    <div class="col-12" style="max-width: 780px;">
        <div class="card card-custom p-4 p-md-5 bg-white shadow-sm border rounded-4">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h3 class="fw-bold mb-1">Registrar Movimiento</h3>
                    <p class="text-muted small mb-0">Modifica y audita las existencias de un producto en <strong>{{ $currentBusiness->name }}</strong>.</p>
                </div>
                <a href="{{ route('inventory.index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-left me-1"></i> Volver
                </a>
            </div>

            @if ($errors->any())
                <div class="alert alert-danger mb-4 py-2 px-3 small rounded-3">
                    <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle-fill me-1"></i> Corrige los siguientes errores:</div>
                    <ul class="mb-0 ps-3">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('inventory.store') }}" novalidate id="inventoryMovementForm">
                @csrf

                {{-- Bloque 1 (Full-width): Selector de Producto --}}
                <div class="mb-3">
                    <label class="form-label small fw-semibold text-secondary">Producto <span class="text-danger">*</span></label>
                    
                    {{-- Barra de búsqueda rápida sincronizada --}}
                    <div class="position-relative mb-2">
                        <div class="input-group">
                            <span class="input-group-text bg-light text-muted border-end-0">
                                <i class="bi bi-search text-muted"></i>
                            </span>
                            <input type="text" 
                                   id="product_search_input" 
                                   class="form-control border-start-0" 
                                   placeholder="Escribe para buscar producto por nombre o SKU..." 
                                   autocomplete="off">
                            <button type="button" class="btn btn-outline-secondary d-none" id="btn_clear_product_search" title="Limpiar búsqueda">
                                <i class="bi bi-x-lg"></i>
                            </button>
                        </div>
                        <div id="product_search_results" class="list-group position-absolute w-100 shadow-lg border rounded-3 overflow-auto d-none" 
                             style="max-height: 240px; z-index: 1060; top: 100%; left: 0; background: #fff;"></div>
                    </div>

                    {{-- Dropdown estándar sincronizado con Optgroups --}}
                    <div class="input-group">
                        <span class="input-group-text bg-light text-muted"><i class="bi bi-box-seam"></i></span>
                        <select class="form-select @error('product_id') is-invalid @enderror" id="product_id" name="product_id" required>
                            <option value="" disabled {{ old('product_id', $selectedProductId) ? '' : 'selected' }}>O selecciona directamente de la lista desplegable...</option>
                            @php
                                $standardProducts = $products->filter(fn($p) => $p->isStandard());
                                $rawMaterialProducts = $products->filter(fn($p) => $p->isRawMaterial());
                            @endphp

                            @if ($standardProducts->isNotEmpty())
                                <optgroup label="Mercancía de Mostrador" id="optgroup_standard">
                                    @foreach ($standardProducts as $product)
                                        @php
                                            $unitLabel = $product->unitAbbreviation();
                                            $formattedStock = \App\Models\Product::formatQuantityValue($product->stock);
                                        @endphp
                                        <option value="{{ $product->id }}" 
                                                data-name="{{ $product->name }}" 
                                                data-sku="{{ $product->sku }}" 
                                                data-stock="{{ $formattedStock }}"
                                                data-unit="{{ $unitLabel }}"
                                                data-type="Mercancía"
                                                data-group="standard"
                                                data-has-variants="{{ $product->has_variants ? '1' : '0' }}"
                                                {{ old('product_id', $selectedProductId) == $product->id ? 'selected' : '' }}>
                                            {{ $product->name }} (SKU: {{ $product->sku }}) — Stock: {{ $formattedStock }} {{ $unitLabel }}
                                        </option>
                                    @endforeach
                                </optgroup>
                            @endif

                            @if ($rawMaterialProducts->isNotEmpty())
                                <optgroup label="Insumos / Materias Primas" id="optgroup_raw_material">
                                    @foreach ($rawMaterialProducts as $product)
                                        @php
                                            $unitLabel = $product->unitAbbreviation();
                                            $formattedStock = \App\Models\Product::formatQuantityValue($product->stock);
                                        @endphp
                                        <option value="{{ $product->id }}" 
                                                data-name="{{ $product->name }}" 
                                                data-sku="{{ $product->sku }}" 
                                                data-stock="{{ $formattedStock }}"
                                                data-unit="{{ $unitLabel }}"
                                                data-type="Insumo"
                                                data-group="raw_material"
                                                {{ old('product_id', $selectedProductId) == $product->id ? 'selected' : '' }}>
                                            {{ $product->name }} (SKU: {{ $product->sku }}) — Stock: {{ $formattedStock }} {{ $unitLabel }}
                                        </option>
                                    @endforeach
                                </optgroup>
                            @endif
                        </select>
                        @error('product_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>

                {{-- Selector Dinámico de Talla / Variante (solo cuando el producto maneja tallas) --}}
                <div class="mb-3 d-none" id="variantSelectorBlock">
                    <label for="product_variant_id" class="form-label small fw-semibold text-secondary">
                        Talla / Variante <span class="text-danger">*</span>
                    </label>
                    <select class="form-select @error('product_variant_id') is-invalid @enderror" id="product_variant_id" name="product_variant_id">
                        <option value="">Selecciona una talla...</option>
                    </select>
                    @error('product_variant_id')
                        <div class="text-danger small mt-1">{{ $message }}</div>
                    @enderror
                </div>

                {{-- Bloque 2: 2 Columnas Simétricas (Tipo de Movimiento + Actualizar Costo Opcional) --}}
                <div class="row g-3 mb-3 align-items-start">
                    <div class="col-12 col-md-6" id="movementTypeContainer">
                        <label for="type" class="form-label small fw-semibold text-secondary">Tipo de Movimiento <span class="text-danger">*</span></label>
                        <select class="form-select @error('type') is-invalid @enderror" id="type" name="type" required>
                            <option value="entry" {{ old('type') === 'entry' ? 'selected' : '' }}>Entrada / Compra (+)</option>
                            <option value="exit" {{ old('type') === 'exit' ? 'selected' : '' }}>Salida / Merma / Consumo (-)</option>
                            <option value="adjustment" {{ old('type') === 'adjustment' ? 'selected' : '' }}>Ajuste de Conteo Físico (~)</option>
                        </select>
                    </div>

                    <div class="col-12 col-md-6 d-none" id="costUpdateContainer">
                        <label for="new_cost_price" class="form-label small fw-semibold text-secondary">
                            Actualizar Costo de Compra <span class="text-muted">(Opcional)</span>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="text" 
                                   inputmode="numeric" 
                                   data-cop-money="true" 
                                   class="form-control @error('new_cost_price') is-invalid @enderror" 
                                   id="new_cost_price" 
                                   name="new_cost_price" 
                                   value="{{ old('new_cost_price') }}" 
                                   placeholder="Opcional: mantener costo actual">
                        </div>
                        <div class="form-text text-muted" style="font-size: 0.72rem;">
                            <i class="bi bi-info-circle me-1"></i>Actualiza el costo base sin alterar el desacoplamiento con el stock.
                        </div>
                    </div>
                </div>

                {{-- Bloque 3: Cantidad / Nuevo Stock --}}
                <div class="mb-3">
                    <label for="quantity" class="form-label small fw-semibold text-secondary">Cantidad / Nuevo Stock <span class="text-danger">*</span></label>
                    <div class="input-group">
                        <button type="button" class="btn btn-outline-secondary px-3" id="btnQtyMinus" title="Disminuir cantidad" style="min-height: 42px;">
                            <i class="bi bi-dash-lg"></i>
                        </button>
                        <input type="number" 
                               min="0" 
                               step="any"
                               class="form-control text-center fw-bold font-monospace fs-5 @error('quantity') is-invalid @enderror" 
                               id="quantity" 
                               name="quantity" 
                               value="{{ old('quantity', '1') }}" 
                               required
                               style="min-height: 42px;">
                        <span class="input-group-text fw-bold text-secondary font-monospace px-3" id="quantityUnitSuffix">und</span>
                        <button type="button" class="btn btn-outline-secondary px-3" id="btnQtyPlus" title="Aumentar cantidad" style="min-height: 42px;">
                            <i class="bi bi-plus-lg"></i>
                        </button>
                    </div>
                    @error('quantity')
                        <div class="text-danger small mt-1">{{ $message }}</div>
                    @enderror
                    <div class="mt-2 d-none" id="quickAddContainer">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="small text-muted me-1 fw-semibold">Atajos rápidos:</span>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-2.5 py-1 quick-qty-btn" data-add="500">+500 <span class="quick-unit-label">g</span></button>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-2.5 py-1 quick-qty-btn" data-add="1000">+1.000 <span class="quick-unit-label">g</span></button>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-2.5 py-1 quick-qty-btn" data-add="2500">+2.500 <span class="quick-unit-label">g</span></button>
                        </div>
                    </div>
                    <div class="form-text text-muted small mt-1" id="quantityHelper">
                        En entradas/salidas indica las unidades a sumar/restar. En ajustes indica el stock total real.
                    </div>
                </div>

                {{-- Bloque 4 (Full-width): Motivo o Justificación --}}
                <div class="mb-4">
                    <label for="reason" class="form-label small fw-semibold text-secondary">Motivo o Justificación <span class="text-danger">*</span></label>
                    <input type="text" 
                           class="form-control @error('reason') is-invalid @enderror" 
                           id="reason" 
                           name="reason" 
                           value="{{ old('reason') }}" 
                           placeholder="Escribe el motivo del movimiento o elige un atajo abajo..." 
                           required>
                    @error('reason')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                    <div class="mt-2 d-flex flex-wrap align-items-center gap-2">
                        <span class="small text-muted me-1 fw-semibold">Atajos:</span>
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 py-1 reason-shortcut-btn" data-reason="Compra a proveedor">Compra a proveedor</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 py-1 reason-shortcut-btn" data-reason="Producto dañado">Producto dañado</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 py-1 reason-shortcut-btn" data-reason="Conteo mensual">Conteo mensual</button>
                    </div>
                </div>

                {{-- Pie de acciones --}}
                <div class="d-flex flex-column flex-sm-row justify-content-end gap-2 pt-3 border-top">
                    <a href="{{ route('inventory.index') }}" class="btn btn-outline-secondary px-4 rounded-3 text-center">Cancelar</a>
                    <button type="submit" class="btn btn-primary px-4 rounded-3 fw-semibold text-center">
                        <i class="bi bi-check-circle-fill me-1"></i> Aplicar y Guardar Movimiento
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const productSelect = document.getElementById('product_id');
    const searchInput = document.getElementById('product_search_input');
    const searchResults = document.getElementById('product_search_results');
    const btnClearSearch = document.getElementById('btn_clear_product_search');
    const quantityInput = document.getElementById('quantity');
    const btnQtyMinus = document.getElementById('btnQtyMinus');
    const btnQtyPlus = document.getElementById('btnQtyPlus');

    const productVariantsMap = @json($productVariantsMap ?? []);
    let pendingVariantSelectionId = @json(old('product_variant_id', $selectedVariantId ?? null));
    const variantSelectorBlock = document.getElementById('variantSelectorBlock');
    const variantSelect = document.getElementById('product_variant_id');

    const productsData = [];
    if (productSelect) {
        Array.from(productSelect.options).forEach((opt) => {
            if (!opt.value) return;
            const variants = productVariantsMap[opt.value] || [];
            productsData.push({
                id: opt.value,
                name: opt.dataset.name || opt.text.split(' (')[0].trim(),
                sku: opt.dataset.sku || '',
                stock: opt.dataset.stock || '',
                unit: opt.dataset.unit || 'und',
                type: opt.dataset.type || '',
                hasVariants: opt.dataset.hasVariants === '1',
                variants: variants,
                text: opt.text.trim()
            });
        });
    }

    let highlightedIndex = -1;

    function filterSelectOptgroups(query) {
        if (!productSelect) return;
        const q = (query || '').toLowerCase().trim();
        const optgroups = productSelect.querySelectorAll('optgroup');

        optgroups.forEach(group => {
            let visibleCount = 0;
            const options = group.querySelectorAll('option');
            options.forEach(opt => {
                const name = (opt.dataset.name || '').toLowerCase();
                const sku = (opt.dataset.sku || '').toLowerCase();
                const text = opt.textContent.toLowerCase();
                const matches = !q || name.includes(q) || sku.includes(q) || text.includes(q);

                if (matches) {
                    opt.hidden = false;
                    opt.style.display = '';
                    visibleCount++;
                } else {
                    opt.hidden = true;
                    opt.style.display = 'none';
                }
            });

            if (visibleCount > 0 || !q) {
                group.hidden = false;
                group.style.display = '';
            } else {
                group.hidden = true;
                group.style.display = 'none';
            }
        });
    }

    function renderMatches(query) {
        if (!searchResults) return;
        searchResults.innerHTML = '';
        highlightedIndex = -1;

        if (!query) {
            searchResults.classList.add('d-none');
            return;
        }

        const q = query.toLowerCase();
        const matches = productsData.filter(p =>
            p.name.toLowerCase().includes(q)
            || p.sku.toLowerCase().includes(q)
            || (p.variants || []).some(v =>
                String(v.sku || '').toLowerCase().includes(q)
                || String(v.size_label || '').toLowerCase().includes(q)
            )
        );

        if (matches.length === 0) {
            const emptyItem = document.createElement('div');
            emptyItem.className = 'list-group-item text-muted small py-2 px-3 text-center';
            emptyItem.textContent = 'No se encontraron productos coincidentes';
            searchResults.appendChild(emptyItem);
            searchResults.classList.remove('d-none');
            return;
        }

        matches.forEach((p, idx) => {
            const itemBtn = document.createElement('button');
            itemBtn.type = 'button';
            itemBtn.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2 px-3 product-result-item';
            itemBtn.dataset.index = idx;

            const matchedVariant = (p.variants || []).find(v =>
                String(v.sku || '').toLowerCase() === q
                || String(v.sku || '').toLowerCase().includes(q)
                || String(v.size_label || '').toLowerCase() === q
            );

            const leftDiv = document.createElement('div');
            leftDiv.className = 'text-start text-truncate me-2';
            const badgeType = p.type ? `<span class="badge bg-light text-secondary border me-1">${p.type}</span>` : '';
            const badgeVar = matchedVariant
                ? `<span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1">Talla: ${matchedVariant.size_label}</span>`
                : (p.hasVariants ? `<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle ms-1">${p.variants.length} tallas</span>` : '');
            leftDiv.innerHTML = `<strong class="d-block text-dark text-truncate">${p.name}${badgeVar}</strong>` +
                `<small class="text-muted font-monospace">${badgeType}SKU: ${matchedVariant ? matchedVariant.sku : p.sku}</small>`;

            const rightDiv = document.createElement('div');
            rightDiv.className = 'text-end flex-shrink-0';
            rightDiv.innerHTML = `<span class="badge bg-light text-dark border font-monospace">Stock: ${matchedVariant ? matchedVariant.stock : p.stock} ${p.unit}</span>`;

            itemBtn.appendChild(leftDiv);
            itemBtn.appendChild(rightDiv);

            function chooseItem() {
                pendingVariantSelectionId = matchedVariant ? matchedVariant.id : null;
                productSelect.value = p.id;
                productSelect.dispatchEvent(new Event('change'));
                searchInput.value = p.name;
                if (btnClearSearch) btnClearSearch.classList.remove('d-none');
                searchResults.classList.add('d-none');
                highlightedIndex = -1;

                if (quantityInput) {
                    quantityInput.focus();
                    try { quantityInput.select(); } catch(e) {}
                }
            }

            itemBtn.addEventListener('click', function (e) {
                e.preventDefault();
                chooseItem();
            });

            itemBtn.addEventListener('mouseenter', function () {
                highlightedIndex = idx;
                updateHighlight();
            });

            searchResults.appendChild(itemBtn);
        });

        searchResults.classList.remove('d-none');
    }

    function updateHighlight() {
        if (!searchResults) return;
        const items = searchResults.querySelectorAll('button.product-result-item');
        items.forEach((btn, idx) => {
            if (idx === highlightedIndex) {
                btn.classList.add('active', 'bg-primary', 'text-white');
                btn.querySelectorAll('.text-dark, .text-muted').forEach(el => {
                    el.classList.add('text-white');
                    el.classList.remove('text-dark', 'text-muted');
                });
                btn.scrollIntoView({ block: 'nearest' });
            } else {
                btn.classList.remove('active', 'bg-primary', 'text-white');
                btn.querySelectorAll('.text-white').forEach(el => {
                    el.classList.remove('text-white');
                });
            }
        });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            const query = this.value.trim();
            renderMatches(query);
            filterSelectOptgroups(query);
            if (btnClearSearch) {
                if (query) {
                    btnClearSearch.classList.remove('d-none');
                } else {
                    btnClearSearch.classList.add('d-none');
                }
            }
        });

        searchInput.addEventListener('keydown', function (e) {
            if (!searchResults) return;
            const items = searchResults.querySelectorAll('button.product-result-item');
            const isVisible = !searchResults.classList.contains('d-none') && items.length > 0;

            if (e.key === 'Enter' || e.keyCode === 13) {
                e.preventDefault(); // Prevenir submit accidental
                if (isVisible) {
                    const target = (highlightedIndex >= 0 && items[highlightedIndex]) ? items[highlightedIndex] : items[0];
                    if (target) {
                        target.click();
                    }
                } else if (quantityInput) {
                    quantityInput.focus();
                    try { quantityInput.select(); } catch(e) {}
                }
            } else if (e.key === 'ArrowDown' || e.keyCode === 40) {
                if (isVisible) {
                    e.preventDefault();
                    highlightedIndex = (highlightedIndex + 1) % items.length;
                    updateHighlight();
                }
            } else if (e.key === 'ArrowUp' || e.keyCode === 38) {
                if (isVisible) {
                    e.preventDefault();
                    highlightedIndex = (highlightedIndex - 1 + items.length) % items.length;
                    updateHighlight();
                }
            } else if (e.key === 'Escape' || e.keyCode === 27) {
                searchResults.classList.add('d-none');
                highlightedIndex = -1;
            }
        });
    }

    if (btnClearSearch) {
        btnClearSearch.addEventListener('click', function () {
            searchInput.value = '';
            btnClearSearch.classList.add('d-none');
            if (searchResults) searchResults.classList.add('d-none');
            filterSelectOptgroups('');
            if (productSelect) {
                productSelect.value = '';
                productSelect.dispatchEvent(new Event('change'));
            }
            if (searchInput) searchInput.focus();
        });
    }

    document.addEventListener('click', function (e) {
        if (searchInput && searchResults && !searchInput.contains(e.target) && !searchResults.contains(e.target)) {
            searchResults.classList.add('d-none');
        }
    });

    const typeSelect = document.getElementById('type');
    const unitSuffix = document.getElementById('quantityUnitSuffix');
    const quickAddContainer = document.getElementById('quickAddContainer');
    const costUpdateContainer = document.getElementById('costUpdateContainer');

    function syncVariantSelector(selectedOpt) {
        if (!variantSelectorBlock || !variantSelect) return;
        const pid = selectedOpt ? selectedOpt.value : '';
        const hasVariants = selectedOpt && selectedOpt.dataset.hasVariants === '1';
        const variants = pid && productVariantsMap[pid] ? productVariantsMap[pid] : [];

        variantSelect.innerHTML = '';
        if (hasVariants && variants.length > 0) {
            const placeholderOpt = document.createElement('option');
            placeholderOpt.value = '';
            placeholderOpt.textContent = 'Selecciona la talla o variante...';
            variantSelect.appendChild(placeholderOpt);

            variants.forEach(v => {
                const o = document.createElement('option');
                o.value = v.id;
                o.textContent = `Talla ${v.size_label} (SKU: ${v.sku}) — Stock: ${v.stock} und.`;
                variantSelect.appendChild(o);
            });

            if (pendingVariantSelectionId) {
                variantSelect.value = String(pendingVariantSelectionId);
                pendingVariantSelectionId = null;
            } else if (variants.length === 1) {
                variantSelect.value = String(variants[0].id);
            }

            variantSelect.required = true;
            variantSelectorBlock.classList.remove('d-none');
        } else {
            variantSelect.required = false;
            variantSelect.value = '';
            variantSelectorBlock.classList.add('d-none');
            pendingVariantSelectionId = null;
        }
    }

    function updateInventoryFormDynamics() {
        const selectedOpt = productSelect && productSelect.selectedIndex >= 0 ? productSelect.options[productSelect.selectedIndex] : null;
        const unit = selectedOpt ? (selectedOpt.dataset.unit || 'und') : 'und';
        const isEntry = typeSelect && typeSelect.value === 'entry';

        syncVariantSelector(selectedOpt);

        if (unitSuffix) {
            unitSuffix.textContent = unit;
        }

        if (quickAddContainer) {
            if (unit === 'g' || unit === 'ml') {
                quickAddContainer.classList.remove('d-none');
                quickAddContainer.querySelectorAll('.quick-unit-label').forEach(el => el.textContent = unit);
            } else {
                quickAddContainer.classList.add('d-none');
            }
        }

        if (costUpdateContainer) {
            if (isEntry && selectedOpt && selectedOpt.value) {
                costUpdateContainer.classList.remove('d-none');
            } else {
                costUpdateContainer.classList.add('d-none');
            }
        }
    }

    if (typeSelect) {
        typeSelect.addEventListener('change', updateInventoryFormDynamics);
    }

    // Botones de incremento rápido
    document.querySelectorAll('.quick-qty-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const addVal = parseFloat(this.dataset.add) || 0;
            const currentVal = parseFloat(quantityInput.value) || 0;
            quantityInput.value = currentVal + addVal;
            quantityInput.dispatchEvent(new Event('input'));
        });
    });

    // Sincronización desde el dropdown <select> hacia el input
    if (productSelect) {
        productSelect.addEventListener('change', function () {
            const opt = productSelect.options[productSelect.selectedIndex];
            if (opt && opt.value) {
                if (searchInput) searchInput.value = opt.dataset.name || opt.text.split(' (SKU:')[0].trim();
                if (btnClearSearch) btnClearSearch.classList.remove('d-none');
            } else {
                if (searchInput) searchInput.value = '';
                if (btnClearSearch) btnClearSearch.classList.add('d-none');
            }
            if (searchResults) searchResults.classList.add('d-none');
            updateInventoryFormDynamics();
        });

        // Pre-cargar si ya hay producto pre-seleccionado
        if (productSelect.value) {
            const selectedOpt = productSelect.options[productSelect.selectedIndex];
            if (selectedOpt && selectedOpt.value) {
                if (searchInput) searchInput.value = selectedOpt.dataset.name || selectedOpt.text.split(' (SKU:')[0].trim();
                if (btnClearSearch) btnClearSearch.classList.remove('d-none');
            }
        }
    }

    updateInventoryFormDynamics();

    // Controles de cantidad: auto-selección en foco y steppers
    if (quantityInput) {
        quantityInput.addEventListener('focus', function () {
            this.select();
        });

        if (btnQtyMinus) {
            btnQtyMinus.addEventListener('click', function () {
                let currentVal = parseFloat(quantityInput.value) || 0;
                quantityInput.value = Math.max(0, currentVal - 1);
            });
        }

        if (btnQtyPlus) {
            btnQtyPlus.addEventListener('click', function () {
                let currentVal = parseFloat(quantityInput.value) || 0;
                quantityInput.value = currentVal + 1;
            });
        }
    }

    // Atajos de motivo o justificación
    const reasonInput = document.getElementById('reason');
    const reasonBtns = document.querySelectorAll('.reason-shortcut-btn');

    reasonBtns.forEach(btn => {
        btn.addEventListener('click', function () {
            const reasonVal = this.dataset.reason;
            if (reasonInput) {
                reasonInput.value = reasonVal;
                reasonInput.classList.remove('is-invalid');
                reasonInput.dispatchEvent(new Event('input', { bubbles: true }));
                reasonInput.focus();
            }
            reasonBtns.forEach(b => {
                b.classList.remove('btn-primary', 'text-white');
                b.classList.add('btn-outline-secondary');
            });
            this.classList.remove('btn-outline-secondary');
            this.classList.add('btn-primary', 'text-white');
        });
    });

    if (reasonInput) {
        reasonInput.addEventListener('input', function () {
            const val = this.value.trim();
            reasonBtns.forEach(b => {
                if (b.dataset.reason === val) {
                    b.classList.remove('btn-outline-secondary');
                    b.classList.add('btn-primary', 'text-white');
                } else {
                    b.classList.remove('btn-primary', 'text-white');
                    b.classList.add('btn-outline-secondary');
                }
            });
        });

        if (reasonInput.value) {
            const val = reasonInput.value.trim();
            reasonBtns.forEach(b => {
                if (b.dataset.reason === val) {
                    b.classList.remove('btn-outline-secondary');
                    b.classList.add('btn-primary', 'text-white');
                }
            });
        }
    }
});
</script>
@endsection


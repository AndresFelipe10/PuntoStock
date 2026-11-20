{{-- Componente de Receta y Escandallo (Bill of Materials) para Restaurantes --}}
@php
    $rawIngredients = isset($availableIngredients) && $availableIngredients ? $availableIngredients->filter(fn($i) => $i->isRawMaterial()) : collect();
    $standardIngredients = isset($availableIngredients) && $availableIngredients ? $availableIngredients->filter(fn($i) => !$i->isRawMaterial()) : collect();
@endphp
<div id="recipe_section" class="card border mb-4 rounded-3 shadow-sm bg-white" style="display: {{ old('product_type', ($product->product_type ?? 'dish')) === 'dish' ? 'block' : 'none' }};">
    <div class="card-header bg-light d-flex justify-content-between align-items-center py-2 px-3 border-bottom">
        <div>
            <span class="fw-bold text-dark"><i class="bi bi-diagram-3-fill text-primary me-2"></i>Receta y Control de Insumos (Escandallo)</span>
            <small class="text-muted d-block" style="font-size: 0.78rem;">Descuenta materias primas automáticamente del inventario al facturar este plato.</small>
        </div>
        <div class="text-end">
            <span class="small text-muted d-none d-sm-inline me-1">Costo Teórico:</span>
            <span id="theoretical_cost_badge" class="badge bg-primary text-white px-3 py-2 fs-6 fw-bold shadow-sm">$0.00</span>
        </div>
    </div>
    <div class="card-body p-3">
        @if ($availableIngredients->isEmpty())
            <div class="alert alert-info py-2 px-3 small rounded-3 mb-0">
                <i class="bi bi-info-circle-fill me-1"></i>
                No tiene mercancías ni materias primas registradas en el inventario. Puede guardar este plato y asociar su receta más adelante desde "Editar Plato", una vez haya registrado sus insumos o materias primas.
            </div>
        @else
            <div class="table-responsive mb-2">
                <table class="table table-sm align-middle table-hover mb-0" id="recipe_items_table">
                    <thead class="table-light">
                        <tr class="small text-secondary">
                            <th style="min-width: 260px;">Insumo / Materia Prima <span class="text-danger">*</span></th>
                            <th style="width: 140px;">Cantidad Requerida <span class="text-danger">*</span></th>
                            <th style="width: 130px;">Unidad</th>
                            <th style="width: 130px;" class="text-end">Costo Unit.</th>
                            <th style="width: 130px;" class="text-end">Subtotal</th>
                            <th style="width: 45px;" class="text-center"></th>
                        </tr>
                    </thead>
                    <tbody id="recipe_items_tbody">
                        @php
                            $existingItems = old('recipe_items');
                            if ($existingItems === null && isset($product) && $product->relationLoaded('recipeItems')) {
                                $existingItems = $product->recipeItems->map(function ($item) {
                                    return [
                                        'ingredient_id' => $item->ingredient_id,
                                        'quantity' => $item->quantity,
                                        'unit' => $item->unit,
                                    ];
                                })->toArray();
                            }
                            $existingItems = is_array($existingItems) ? $existingItems : [];

                            $rawIngredients = $availableIngredients->filter(fn($i) => $i->isRawMaterial());
                            $standardIngredients = $availableIngredients->filter(fn($i) => !$i->isRawMaterial());
                        @endphp

                        @forelse ($existingItems as $index => $itemData)
                            <tr class="recipe-row" data-index="{{ $index }}">
                                <td>
                                    <select name="recipe_items[{{ $index }}][ingredient_id]" class="form-select form-select-sm recipe-ingredient-select" required>
                                        <option value="" data-cost="0" data-unit="unit" data-unit-label="Unidad (und)">-- Seleccionar insumo o mercancía --</option>
                                        @if ($rawIngredients->isNotEmpty())
                                            <optgroup label="Insumos / Materias Primas">
                                                @foreach ($rawIngredients as $ingredient)
                                                    <option value="{{ $ingredient->id }}" 
                                                            data-cost="{{ $ingredient->getBaseUnitCost() }}" 
                                                            data-unit="{{ $ingredient->base_unit ?? 'unit' }}"
                                                            data-unit-label="{{ match($ingredient->base_unit) { 'gram' => 'Gramos (g)', 'milliliter' => 'Mililitros (ml)', default => 'Unidad (und)' } }}"
                                                            {{ (int) ($itemData['ingredient_id'] ?? 0) === (int) $ingredient->id ? 'selected' : '' }}>
                                                        {{ $ingredient->name }} (Stock: {{ number_format($ingredient->stock, 2) }} {{ $ingredient->base_unit ?? 'und' }})
                                                    </option>
                                                @endforeach
                                            </optgroup>
                                        @endif
                                        @if ($standardIngredients->isNotEmpty())
                                            <optgroup label="Mercancía de Mostrador">
                                                @foreach ($standardIngredients as $ingredient)
                                                    <option value="{{ $ingredient->id }}" 
                                                            data-cost="{{ $ingredient->getBaseUnitCost() }}" 
                                                            data-unit="{{ $ingredient->base_unit ?? 'unit' }}"
                                                            data-unit-label="{{ match($ingredient->base_unit) { 'gram' => 'Gramos (g)', 'milliliter' => 'Mililitros (ml)', default => 'Unidad (und)' } }}"
                                                            {{ (int) ($itemData['ingredient_id'] ?? 0) === (int) $ingredient->id ? 'selected' : '' }}>
                                                        {{ $ingredient->name }} (Stock: {{ number_format($ingredient->stock, 2) }} {{ $ingredient->base_unit ?? 'und' }})
                                                    </option>
                                                @endforeach
                                            </optgroup>
                                        @endif
                                    </select>
                                </td>
                                <td>
                                    <input type="number" 
                                           step="0.001" 
                                           min="0.001" 
                                           name="recipe_items[{{ $index }}][quantity]" 
                                           class="form-control form-control-sm recipe-quantity-input text-end fw-semibold" 
                                           value="{{ $itemData['quantity'] ?? '1' }}" 
                                           required>
                                </td>
                                <td>
                                    <span class="badge bg-light text-secondary border px-2.5 py-1.5 font-monospace recipe-unit-badge">
                                        {{ match($itemData['unit'] ?? 'unit') { 'gram' => 'Gramos (g)', 'milliliter' => 'Mililitros (ml)', default => 'Unidad (und)' } }}
                                    </span>
                                    <input type="hidden" name="recipe_items[{{ $index }}][unit]" class="recipe-unit-input" value="{{ $itemData['unit'] ?? 'unit' }}">
                                </td>
                                <td class="text-end text-muted small recipe-unit-cost">$0</td>
                                <td class="text-end fw-semibold text-dark small recipe-subtotal-cost">$0</td>
                                <td class="text-center">
                                    <button type="button" class="btn btn-outline-danger btn-sm border-0 recipe-remove-btn py-0 px-1" title="Eliminar insumo">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </td>
                            </tr>
                        @empty
                            {{-- Sin filas iniciales --}}
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="d-flex flex-column flex-md-row align-items-stretch align-items-md-center justify-content-between gap-3 pt-3 border-top mt-2">
                <button type="button" class="btn btn-outline-primary btn-sm px-3 py-2 rounded-3 fw-semibold text-nowrap d-inline-flex align-items-center justify-content-center gap-2" id="btn_add_recipe_item">
                    <i class="bi bi-plus-circle fs-6"></i>
                    <span>Agregar Insumo a la Receta</span>
                </button>
                <small class="text-muted text-center text-md-end" style="font-size: 0.75rem;">
                    <i class="bi bi-shield-check text-success me-1"></i>Si el plato no lleva receta, déjelo vacío y se facturará sin descuento de insumos.
                </small>
            </div>
        @endif
    </div>
</div>

{{-- Template para fila dinámica de insumo --}}
<template id="recipe_item_template">
    <tr class="recipe-row" data-index="__INDEX__">
        <td>
            <select name="recipe_items[__INDEX__][ingredient_id]" class="form-select form-select-sm recipe-ingredient-select" required>
                <option value="" data-cost="0" data-unit="unit" data-unit-label="Unidad (und)">-- Seleccionar insumo o mercancía --</option>
                @if ($rawIngredients->isNotEmpty())
                    <optgroup label="Insumos / Materias Primas">
                        @foreach ($rawIngredients as $ingredient)
                            <option value="{{ $ingredient->id }}" 
                                    data-cost="{{ $ingredient->getBaseUnitCost() }}" 
                                    data-unit="{{ $ingredient->base_unit ?? 'unit' }}"
                                    data-unit-label="{{ match($ingredient->base_unit) { 'gram' => 'Gramos (g)', 'milliliter' => 'Mililitros (ml)', default => 'Unidad (und)' } }}">
                                {{ $ingredient->name }} (Stock: {{ number_format($ingredient->stock, 2) }} {{ $ingredient->base_unit ?? 'und' }})
                            </option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($standardIngredients->isNotEmpty())
                    <optgroup label="Mercancía de Mostrador">
                        @foreach ($standardIngredients as $ingredient)
                            <option value="{{ $ingredient->id }}" 
                                    data-cost="{{ $ingredient->getBaseUnitCost() }}" 
                                    data-unit="{{ $ingredient->base_unit ?? 'unit' }}"
                                    data-unit-label="{{ match($ingredient->base_unit) { 'gram' => 'Gramos (g)', 'milliliter' => 'Mililitros (ml)', default => 'Unidad (und)' } }}">
                                {{ $ingredient->name }} (Stock: {{ number_format($ingredient->stock, 2) }} {{ $ingredient->base_unit ?? 'und' }})
                            </option>
                        @endforeach
                    </optgroup>
                @endif
            </select>
        </td>
        <td>
            <input type="number" 
                   step="0.001" 
                   min="0.001" 
                   name="recipe_items[__INDEX__][quantity]" 
                   class="form-control form-control-sm recipe-quantity-input text-end fw-semibold" 
                   value="1" 
                   required>
        </td>
        <td>
            <span class="badge bg-light text-secondary border px-2.5 py-1.5 font-monospace recipe-unit-badge">Unidad (und)</span>
            <input type="hidden" name="recipe_items[__INDEX__][unit]" class="recipe-unit-input" value="unit">
        </td>
        <td class="text-end text-muted small recipe-unit-cost">$0</td>
        <td class="text-end fw-semibold text-dark small recipe-subtotal-cost">$0</td>
        <td class="text-center">
            <button type="button" class="btn btn-outline-danger btn-sm border-0 recipe-remove-btn py-0 px-1" title="Eliminar insumo">
                <i class="bi bi-trash"></i>
            </button>
        </td>
    </tr>
</template>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const tbody = document.getElementById('recipe_items_tbody');
    const template = document.getElementById('recipe_item_template');
    const addBtn = document.getElementById('btn_add_recipe_item');
    const badge = document.getElementById('theoretical_cost_badge');
    let nextIndex = tbody ? tbody.querySelectorAll('.recipe-row').length : 0;

    function formatCop(amount) {
        return '$' + Math.round(amount).toLocaleString('es-CO');
    }

    function recalculateRow(row) {
        const select = row.querySelector('.recipe-ingredient-select');
        const qtyInput = row.querySelector('.recipe-quantity-input');
        const costCell = row.querySelector('.recipe-unit-cost');
        const subtotalCell = row.querySelector('.recipe-subtotal-cost');
        const unitBadge = row.querySelector('.recipe-unit-badge');
        const unitInput = row.querySelector('.recipe-unit-input');

        if (!select || !qtyInput) return 0;

        const opt = select.options[select.selectedIndex];
        const cost = opt && opt.value ? (parseFloat(opt.dataset.cost) || 0) : 0;
        const qty = parseFloat(qtyInput.value) || 0;
        const subtotal = cost * qty;

        if (costCell) {
            const unitSym = opt && opt.value ? (opt.dataset.unit === 'gram' ? '/g' : (opt.dataset.unit === 'milliliter' ? '/ml' : '/und')) : '';
            const formattedCost = (cost > 0 && cost < 1) ? '$' + cost.toFixed(2) : formatCop(cost);
            costCell.textContent = cost > 0 ? (formattedCost + unitSym) : '$0';
        }
        if (subtotalCell) {
            subtotalCell.textContent = formatCop(subtotal);
        }

        // Sincronizar badge y hidden input de acuerdo a la base_unit del insumo seleccionado
        if (opt && opt.value) {
            const unitLabel = opt.dataset.unitLabel || 'Unidad (und)';
            const unitValue = opt.dataset.unit || 'unit';
            if (unitBadge) unitBadge.textContent = unitLabel;
            if (unitInput) unitInput.value = unitValue;
        } else {
            if (unitBadge) unitBadge.textContent = 'Unidad (und)';
            if (unitInput) unitInput.value = 'unit';
        }

        return subtotal;
    }

    function recalculateTotal() {
        if (!tbody) return;
        let total = 0;
        tbody.querySelectorAll('.recipe-row').forEach(row => {
            total += recalculateRow(row);
        });
        if (badge) {
            badge.textContent = formatCop(total);
        }
    }

    function attachRowEvents(row) {
        const select = row.querySelector('.recipe-ingredient-select');
        const qtyInput = row.querySelector('.recipe-quantity-input');
        const removeBtn = row.querySelector('.recipe-remove-btn');

        if (select) {
            select.addEventListener('change', function () {
                recalculateTotal();
            });
        }
        if (qtyInput) {
            qtyInput.addEventListener('input', recalculateTotal);
        }
        if (removeBtn) {
            removeBtn.addEventListener('click', function () {
                row.remove();
                recalculateTotal();
            });
        }
    }

    if (addBtn && template && tbody) {
        addBtn.addEventListener('click', function () {
            const html = template.innerHTML.replaceAll('__INDEX__', nextIndex);
            tbody.insertAdjacentHTML('beforeend', html);
            const newRow = tbody.lastElementChild;
            attachRowEvents(newRow);
            nextIndex++;
            recalculateTotal();
        });
    }

    if (tbody) {
        tbody.querySelectorAll('.recipe-row').forEach(row => {
            attachRowEvents(row);
        });
        recalculateTotal();
    }
});
</script>

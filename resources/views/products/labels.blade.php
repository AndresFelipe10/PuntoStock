@extends('layouts.app')

@section('title', 'Impresión de Etiquetas SKU')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h3 class="fw-bold mb-1"><i class="bi bi-upc-scan text-primary me-2"></i>Impresión de Etiquetas de Código de Barras</h3>
        <p class="text-muted small mb-0">Genera lotes de etiquetas Code 128B para góndolas y empaques de <strong>{{ $business->name }}</strong>.</p>
    </div>
    <a href="{{ route('products.index') }}" class="btn btn-outline-secondary rounded-pill px-3">
        <i class="bi bi-arrow-left me-1"></i> Volver al Catálogo
    </a>
</div>

@if ($errors->any())
    <div class="alert alert-danger rounded-3 mb-4">
        <ul class="mb-0">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ route('products.labels.print') }}" target="_blank" id="labelsBatchForm">
    @csrf
    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card card-custom p-4 bg-white">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 border-bottom pb-2">
                    <h5 class="fw-bold mb-0">Productos y Copias</h5>
                    <div class="input-group input-group-sm" style="max-width: 320px;">
                        <span class="input-group-text bg-light"><i class="bi bi-plus-circle text-primary"></i></span>
                        <select id="addProductLabelSelect" class="form-select">
                            <option value="">+ Agregar otro producto al lote...</option>
                            @foreach ($products as $prod)
                                <option value="{{ $prod->id }}"
                                        data-name="{{ $prod->name }}"
                                        data-sku="{{ $prod->sku }}"
                                        data-price="{{ number_format($prod->sale_price, 0, ',', '.') }}">
                                    {{ $prod->sku }} — {{ $prod->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead class="table-light small text-uppercase text-muted">
                            <tr>
                                <th>Producto</th>
                                <th>SKU</th>
                                <th class="text-end">Precio Venta</th>
                                <th class="text-center" style="width: 140px;">Copias (1-100)</th>
                                <th class="text-center" style="width: 60px;"></th>
                            </tr>
                        </thead>
                        <tbody id="labelItemsBody"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card card-custom p-4 bg-white">
                <h5 class="fw-bold mb-3 border-bottom pb-2">Formato y Opciones</h5>

                <div class="mb-3">
                    <label for="labelLayout" class="form-label small fw-semibold text-muted">Tipo de Papel / Impresora</label>
                    <select id="labelLayout" name="layout" class="form-select">
                        <option value="thermal_50x25" {{ ($defaultLayout ?? '') === 'thermal_50x25' ? 'selected' : '' }}>Rollo Térmico 50 x 25 mm</option>
                        <option value="thermal_80mm" {{ ($defaultLayout ?? '') === 'thermal_80mm' ? 'selected' : '' }}>Rollo Térmico 80 mm</option>
                        <option value="letter_3col" {{ ($defaultLayout ?? '') === 'letter_3col' ? 'selected' : '' }}>Hoja Carta Adhesiva (3 columnas)</option>
                    </select>
                </div>

                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="show_business_name" name="show_business_name" value="1" checked>
                    <label class="form-check-label small" for="show_business_name">Mostrar nombre del negocio</label>
                </div>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="show_price" name="show_price" value="1" checked>
                    <label class="form-check-label small" for="show_price">Mostrar precio de venta</label>
                </div>
                <div class="form-check form-switch mb-4">
                    <input class="form-check-input" type="checkbox" id="show_sku" name="show_sku" value="1" checked>
                    <label class="form-check-label small" for="show_sku">Mostrar SKU legible debajo</label>
                </div>

                <div class="d-flex justify-content-between align-items-center p-2 bg-light rounded-3 mb-3 small">
                    <span class="text-muted">Total etiquetas a generar:</span>
                    <strong class="font-monospace fs-6 text-primary" id="totalLabelsCount">0</strong>
                </div>

                <button type="submit" class="btn btn-primary rounded-pill w-100 fw-bold py-2" id="btnGenerateLabels">
                    <i class="bi bi-printer me-1"></i> Generar e Imprimir Etiquetas
                </button>
            </div>
        </div>
    </div>
</form>

@php
    $catalogJson = $products->map(fn ($p) => [
        'id' => $p->id,
        'name' => $p->name,
        'sku' => $p->sku,
        'price_fmt' => number_format($p->sale_price, 0, ',', '.'),
    ])->values();
@endphp

<script>
document.addEventListener('DOMContentLoaded', function () {
    const catalog = @json($catalogJson);
    const preselectedIds = @json($preselectedIds ?? []);
    const tbody = document.getElementById('labelItemsBody');
    const addSelect = document.getElementById('addProductLabelSelect');
    const totalEl = document.getElementById('totalLabelsCount');
    const btnGen = document.getElementById('btnGenerateLabels');

    let rows = [];
    preselectedIds.forEach(id => {
        const prod = catalog.find(p => p.id === id);
        if (prod) {
            rows.push({ ...prod, copies: 1 });
        }
    });

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    }

    function updateTotal() {
        const total = rows.reduce((acc, r) => acc + (parseInt(r.copies, 10) || 1), 0);
        totalEl.textContent = total;
        btnGen.disabled = rows.length === 0;
    }

    function render() {
        tbody.innerHTML = '';
        if (rows.length === 0) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">Agrega al menos un producto para imprimir etiquetas.</td></tr>';
            updateTotal();
            return;
        }

        rows.forEach((row, idx) => {
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="fw-semibold">
                    ${escapeHtml(row.name)}
                    <input type="hidden" name="items[${idx}][product_id]" value="${row.id}">
                </td>
                <td><span class="badge bg-light text-dark border font-monospace">${escapeHtml(row.sku)}</span></td>
                <td class="text-end font-monospace">$${escapeHtml(row.price_fmt)}</td>
                <td class="text-center">
                    <input type="number" name="items[${idx}][copies]" value="${row.copies}" min="1" max="100"
                           class="form-control form-control-sm text-center font-monospace copies-input" data-index="${idx}">
                </td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-outline-danger rounded-circle remove-label-row" data-index="${idx}" title="Quitar">
                        <i class="bi bi-trash3"></i>
                    </button>
                </td>
            `;
            tbody.appendChild(tr);
        });

        tbody.querySelectorAll('.copies-input').forEach(inp => {
            inp.addEventListener('change', function () {
                const idx = parseInt(this.dataset.index, 10);
                let val = parseInt(this.value, 10) || 1;
                val = Math.min(100, Math.max(1, val));
                this.value = val;
                rows[idx].copies = val;
                updateTotal();
            });
        });

        tbody.querySelectorAll('.remove-label-row').forEach(btn => {
            btn.addEventListener('click', function () {
                const idx = parseInt(this.dataset.index, 10);
                rows.splice(idx, 1);
                render();
            });
        });

        updateTotal();
    }

    if (addSelect) {
        addSelect.addEventListener('change', function () {
            const id = parseInt(this.value, 10);
            if (!id) return;
            const existing = rows.find(r => r.id === id);
            if (existing) {
                existing.copies = Math.min(100, existing.copies + 1);
            } else {
                const prod = catalog.find(p => p.id === id);
                if (prod) rows.push({ ...prod, copies: 1 });
            }
            this.selectedIndex = 0;
            render();
        });
    }

    render();
});
</script>
@endsection

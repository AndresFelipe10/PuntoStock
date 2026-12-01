@extends('layouts.app')

@php
    $isRestaurant = app(\App\Services\Tenant\TenantManager::class)->get()?->isRestaurant();
@endphp

@section('title', $isRestaurant ? 'Editar Plato / Producto del Menú' : 'Editar Producto')

@section('content')
<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card card-custom p-4 p-md-5 bg-white">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h3 class="fw-bold mb-1">
                        {{ $isRestaurant ? 'Editar Plato / Producto del Menú' : 'Editar Producto' }}
                    </h3>
                    <p class="text-muted small mb-0">Modifica los datos y precios de <strong>{{ $product->name }}</strong>.</p>
                </div>
                <a href="{{ route('products.index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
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

            <form method="POST" action="{{ route('products.update', $product) }}" novalidate>
                @csrf
                @method('PUT')

                @if ($isRestaurant)
                    {{-- Formulario para Restaurante --}}
                    <div class="mb-4 p-3 bg-light rounded-3 border">
                        <label class="form-label small fw-semibold text-secondary d-block mb-2">Modalidad del Artículo en Restaurante</label>
                        <div class="row g-2">
                            <div class="col-md-4">
                                <div class="form-check p-2 border rounded-2 bg-white h-100 shadow-sm">
                                    <input class="form-check-input ms-1 me-2" type="radio" name="product_type" id="type_dish" value="dish" {{ old('product_type', $product->product_type ?? 'dish') === 'dish' ? 'checked' : '' }} onchange="toggleRestaurantProductType()">
                                    <label class="form-check-label fw-semibold text-dark cursor-pointer" for="type_dish">
                                        <i class="bi bi-book-half text-primary me-1"></i> Carta / Menú
                                        <small class="d-block text-muted fw-normal mt-1">Platos y bebidas preparadas. Va a cocina y permite vincular receta (escandallo).</small>
                                    </label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-check p-2 border rounded-2 bg-white h-100 shadow-sm">
                                    <input class="form-check-input ms-1 me-2" type="radio" name="product_type" id="type_standard" value="standard" {{ old('product_type', $product->product_type ?? 'dish') === 'standard' ? 'checked' : '' }} onchange="toggleRestaurantProductType()">
                                    <label class="form-check-label fw-semibold text-dark cursor-pointer" for="type_standard">
                                        <i class="bi bi-boxes text-warning-emphasis me-1"></i> Mercancía
                                        <small class="text-muted d-block mt-1">Productos de reventa directa en mostrador (bebidas selladas, snacks). Controla stock.</small>
                                    </label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-check p-2 border rounded-2 bg-white h-100 shadow-sm">
                                    <input class="form-check-input ms-1 me-2" type="radio" name="product_type" id="type_raw_material" value="raw_material" {{ old('product_type', $product->product_type ?? 'dish') === 'raw_material' ? 'checked' : '' }} onchange="toggleRestaurantProductType()">
                                    <label class="form-check-label fw-semibold text-dark cursor-pointer" for="type_raw_material">
                                        <i class="bi bi-egg-fried text-success me-1"></i> Insumo / Materia Prima
                                        <small class="text-muted d-block mt-1">Ingredientes de recetas (carnes, salsas, panes). Controla stock y no se vende en POS.</small>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- 1. Control de Inventario y Costos (Mercancía) - 3 Columnas Simétricas --}}
                    <div id="standard_inventory_fields" class="row g-3 align-items-end mb-4 p-3 bg-light rounded-3 border" style="display: {{ old('product_type', $product->product_type ?? 'dish') === 'standard' ? 'flex' : 'none' }};">
                        <div class="col-12 mb-1 d-flex justify-content-between align-items-center">
                            <span class="small fw-bold text-dark">
                                <i class="bi bi-boxes text-warning-emphasis me-1"></i>Control de Inventario y Costos (Mercancía)
                            </span>
                            <span class="badge bg-warning-subtle text-warning-emphasis small">Mercancía de Reventa</span>
                        </div>
                        <div class="col-12 col-md-4">
                            <label for="cost_price_standard" class="form-label small fw-semibold text-secondary text-nowrap">Costo de Adquisición <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text">$</span>
                                <input type="text" inputmode="numeric" data-cop-money="true" class="form-control @error('cost_price') is-invalid @enderror" id="cost_price_standard" name="cost_price_standard" value="{{ old('cost_price', $product->cost_price ? number_format($product->cost_price, 0, ',', '.') : '0') }}" placeholder="0" oninput="syncInventoryFields()">
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <label for="stock_standard" class="form-label small fw-semibold text-secondary text-nowrap">Stock Actual <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="number" step="any" min="0" class="form-control @error('stock') is-invalid @enderror" id="stock_standard" name="stock_standard" value="{{ old('stock', (float)($product->stock ?? 0) == (int)($product->stock ?? 0) ? (int)($product->stock ?? 0) : $product->stock) }}" placeholder="0" oninput="syncInventoryFields()">
                                <span class="input-group-text">und</span>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <label for="min_stock_standard" class="form-label small fw-semibold text-secondary text-nowrap">Stock Mínimo (Alerta) <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="number" step="any" min="0" class="form-control @error('min_stock') is-invalid @enderror" id="min_stock_standard" name="min_stock_standard" value="{{ old('min_stock', (float)($product->min_stock ?? 5) == (int)($product->min_stock ?? 5) ? (int)($product->min_stock ?? 5) : $product->min_stock) }}" placeholder="5" oninput="syncInventoryFields()">
                                <span class="input-group-text">und</span>
                            </div>
                        </div>
                    </div>

                    {{-- 2. Control de Insumo / Materia Prima - Grilla Balanceada de 2 Filas en Escritorio --}}
                    <div id="raw_material_inventory_fields" class="row g-3 align-items-end mb-4 p-3 bg-light rounded-3 border" style="display: {{ old('product_type', $product->product_type ?? 'dish') === 'raw_material' ? 'flex' : 'none' }};">
                        <div class="col-12 mb-1 d-flex justify-content-between align-items-center">
                            <span class="small fw-bold text-dark">
                                <i class="bi bi-egg-fried text-success me-1"></i>Control de Insumo / Materia Prima
                            </span>
                            <span class="badge bg-info-subtle text-info-emphasis small">Ingrediente de Recetas</span>
                        </div>
                        {{-- Fila 1: Configuración de Costo (3 columnas simétricas) --}}
                        <div class="col-12 col-md-4">
                            <label for="raw_base_unit" class="form-label small fw-semibold text-secondary text-nowrap">Unidad de Medida Base <span class="text-danger">*</span></label>
                            <select class="form-select @error('base_unit') is-invalid @enderror" id="raw_base_unit" name="raw_base_unit" onchange="onRawUnitChange()">
                                <option value="gram" {{ old('base_unit', $product->base_unit ?? 'gram') === 'gram' ? 'selected' : '' }}>Gramos (g)</option>
                                <option value="milliliter" {{ old('base_unit', $product->base_unit ?? 'gram') === 'milliliter' ? 'selected' : '' }}>Mililitros (ml)</option>
                                <option value="unit" {{ old('base_unit', $product->base_unit ?? 'gram') === 'unit' ? 'selected' : '' }}>Unidad (und)</option>
                            </select>
                        </div>
                        <div class="col-12 col-md-4">
                            <label for="raw_cost_preset" class="form-label small fw-semibold text-secondary text-nowrap">Presentación del Costo <span class="text-danger">*</span></label>
                            <select class="form-select @error('cost_reference_preset') is-invalid @enderror" id="raw_cost_preset" name="raw_cost_preset" data-initial-value="{{ old('cost_reference_preset', (string)((int)($product->cost_reference_qty ?? 500))) }}" onchange="updateRawCostCalculation()">
                                <!-- Llenado dinámicamente por JS -->
                            </select>
                        </div>
                        <div class="col-12 col-md-4">
                            <label for="cost_price_raw" class="form-label small fw-semibold text-secondary text-nowrap">Costo de Compra <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text">$</span>
                                <input type="text" inputmode="numeric" data-cop-money="true" class="form-control @error('cost_price') is-invalid @enderror" id="cost_price_raw" name="cost_price_raw" value="{{ old('cost_price', $product->cost_price ? number_format($product->cost_price, 0, ',', '.') : '0') }}" placeholder="0" oninput="updateRawCostCalculation()">
                            </div>
                        </div>

                        {{-- Fila 2: Control de Existencias (2 columnas simétricas) --}}
                        <div class="col-12 col-md-6">
                            <label for="stock_raw" class="form-label small fw-semibold text-secondary text-nowrap">Stock Actual <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="number" step="any" min="0" class="form-control @error('stock') is-invalid @enderror" id="stock_raw" name="stock_raw" value="{{ old('stock', (float)($product->stock ?? 0) == (int)($product->stock ?? 0) ? (int)($product->stock ?? 0) : $product->stock) }}" placeholder="0" oninput="updateRawCostCalculation()">
                                <span class="input-group-text raw_unit_suffix">g</span>
                            </div>
                            <div class="form-text text-muted" style="font-size: 0.75rem;">Existencia física disponible en cocina o bodega.</div>
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="min_stock_raw" class="form-label small fw-semibold text-secondary text-nowrap">Stock Mínimo (Alerta) <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="number" step="any" min="0" class="form-control @error('min_stock') is-invalid @enderror" id="min_stock_raw" name="min_stock_raw" value="{{ old('min_stock', (float)($product->min_stock ?? 5) == (int)($product->min_stock ?? 5) ? (int)($product->min_stock ?? 5) : $product->min_stock) }}" placeholder="5" oninput="syncInventoryFields()">
                                <span class="input-group-text raw_unit_suffix">g</span>
                            </div>
                            <div class="form-text text-muted" style="font-size: 0.75rem;">Umbral para alertas de reabastecimiento en cocina.</div>
                        </div>

                        {{-- Píldora de Costo Base Calculado --}}
                        <div class="col-12 mt-3">
                            <div id="raw_cost_preview_pill" class="alert alert-info py-2 px-3 small rounded-3 mb-0 d-flex align-items-center justify-content-between">
                                <div class="d-flex align-items-center">
                                    <i class="bi bi-calculator me-2 fs-6"></i>
                                    <span>Costo base calculado:</span>
                                    <strong id="raw_unit_cost_display" class="ms-1 font-monospace">$0,00 por cada gramo (g)</strong>
                                </div>
                                <span class="badge bg-white text-info-emphasis border small d-none d-sm-inline">Uso en recetas</span>
                            </div>
                        </div>
                    </div>

                    {{-- Campos Hidden para sincronización al backend --}}
                    <input type="hidden" id="final_cost_price" name="cost_price" value="{{ old('cost_price', $product->cost_price ?? '0') }}">
                    <input type="hidden" id="final_stock" name="stock" value="{{ old('stock', $product->stock ?? '0') }}">
                    <input type="hidden" id="final_min_stock" name="min_stock" value="{{ old('min_stock', $product->min_stock ?? '5') }}">
                    <input type="hidden" id="final_base_unit" name="base_unit" value="{{ old('base_unit', $product->base_unit ?? 'unit') }}">
                    <input type="hidden" id="final_cost_reference_preset" name="cost_reference_preset" value="{{ old('cost_reference_preset', '') }}">

                    <div class="row g-3 mb-3">
                        <div class="col-md-8" id="product_name_container">
                            <label for="name" class="form-label small fw-semibold text-secondary">Nombre del plato, mercancía o insumo <span class="text-danger">*</span></label>
                            <input type="text" 
                                   class="form-control @error('name') is-invalid @enderror" 
                                   id="name" 
                                   name="name" 
                                   value="{{ old('name', $product->name) }}" 
                                   placeholder="Ej. Bandeja Paisa, Gaseosa Manzana 350ml, Carne Molida 150g" 
                                   required 
                                   autofocus>
                        </div>

                        <div class="col-md-4" id="sale_price_container">
                            <label for="sale_price" class="form-label small fw-semibold text-secondary">Precio de Venta <span class="text-danger" id="sale_price_required">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text">$</span>
                                <input type="text" 
                                       inputmode="numeric"
                                       data-cop-money="true"
                                       class="form-control @error('sale_price') is-invalid @enderror" 
                                       id="sale_price" 
                                       name="sale_price" 
                                       value="{{ old('sale_price', $product->sale_price ? number_format($product->sale_price, 0, ',', '.') : '') }}" 
                                       placeholder="0">
                            </div>
                            <small class="text-muted d-none" id="sale_price_raw_note" style="font-size: 0.72rem;">
                                <i class="bi bi-info-circle me-1"></i>No aplica venta directa (consumo exclusivo por recetas).
                            </small>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="category_id" class="form-label small fw-semibold text-secondary">Categoría del Menú (Opcional)</label>
                            <select class="form-select @error('category_id') is-invalid @enderror" id="category_id" name="category_id">
                                <option value="">-- Sin categoría / General --</option>
                                @foreach ($categories as $category)
                                    <option value="{{ $category->id }}" {{ old('category_id', $product->category_id) == $category->id ? 'selected' : '' }}>
                                        {{ $category->name }}
                                    </option>
                                @endforeach
                            </select>
                            @error('category_id')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-md-6">
                            <label for="sku" class="form-label small fw-semibold text-secondary">Código / Referencia <span class="text-muted">(Opcional)</span></label>
                            <input type="text" 
                                   class="form-control font-monospace @error('sku') is-invalid @enderror" 
                                   id="sku" 
                                   name="sku" 
                                   value="{{ old('sku', $product->sku) }}">
                        </div>
                    </div>

                    <div class="mb-3" id="menu_availability_container">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="is_active" name="is_active" value="1" {{ old('is_active', $product->is_active ? '1' : '0') == '1' ? 'checked' : '' }}>
                            <label class="form-check-label small fw-semibold text-secondary" for="is_active">Disponible en carta / menú</label>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label for="description" class="form-label small fw-semibold text-secondary">Descripción / Acompañamientos <span class="text-muted">(Opcional)</span></label>
                        <textarea class="form-control @error('description') is-invalid @enderror" 
                                  id="description" 
                                  name="description" 
                                  rows="3" 
                                  placeholder="Detalle de ingredientes visibles, salsas, guarnición o acompañamiento...">{{ old('description', $product->description) }}</textarea>
                    </div>

                    {{-- Control de Receta y Escandallo para Platos de Cocina --}}
                    @include('products.partials.recipe-builder', ['product' => $product, 'availableIngredients' => $availableIngredients])

                @else
                    {{-- Formulario Estándar para Comercio (Retail) --}}
                    <input type="hidden" name="product_type" value="{{ $product->product_type ?? 'standard' }}">
                    <input type="hidden" name="base_unit" value="{{ $product->base_unit ?? 'unit' }}">

                    <div class="row g-3 mb-3">
                        <div class="col-md-8">
                            <label for="name" class="form-label small fw-semibold text-secondary">Nombre del producto <span class="text-danger">*</span></label>
                            <input type="text" 
                                   class="form-control @error('name') is-invalid @enderror" 
                                   id="name" 
                                   name="name" 
                                   value="{{ old('name', $product->name) }}" 
                                   required 
                                   autofocus>
                        </div>

                        <div class="col-md-4">
                            <label for="sku" class="form-label small fw-semibold text-secondary">Código / SKU <span class="text-danger">*</span></label>
                            <input type="text" 
                                   class="form-control font-monospace @error('sku') is-invalid @enderror" 
                                   id="sku" 
                                   name="sku" 
                                   value="{{ old('sku', $product->sku) }}" 
                                   required>
                            @error('sku')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="category_id" class="form-label small fw-semibold text-secondary">Categoría (Opcional)</label>
                            <select class="form-select @error('category_id') is-invalid @enderror" id="category_id" name="category_id">
                                <option value="">Sin categoría</option>
                                @foreach ($categories as $category)
                                    <option value="{{ $category->id }}" {{ old('category_id', $product->category_id) == $category->id ? 'selected' : '' }}>
                                        {{ $category->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label for="cost_price_retail" class="form-label small fw-semibold text-secondary">Precio de Compra <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text">$</span>
                                <input type="text" 
                                       inputmode="numeric"
                                       data-cop-money="true"
                                       class="form-control @error('cost_price') is-invalid @enderror" 
                                       id="cost_price_retail" 
                                       name="cost_price" 
                                       value="{{ old('cost_price', $product->cost_price ? number_format($product->cost_price, 0, ',', '.') : '0') }}" 
                                       required>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <label for="sale_price_retail" class="form-label small fw-semibold text-secondary">Precio de Venta (Al Detal) <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text">$</span>
                                <input type="text" 
                                       inputmode="numeric"
                                       data-cop-money="true"
                                       class="form-control @error('sale_price') is-invalid @enderror" 
                                       id="sale_price_retail" 
                                       name="sale_price" 
                                       value="{{ old('sale_price', $product->sale_price ? number_format($product->sale_price, 0, ',', '.') : '') }}" 
                                       required>
                            </div>
                            @if ($currentBusiness?->isVatResponsible())
                                <small class="text-muted d-block mt-1" style="font-size: 0.72rem;">
                                    <i class="bi bi-info-circle me-1"></i>{{ $currentBusiness->tax_included ? 'Este valor incluye IVA.' : 'Precio base antes de IVA (se suma en POS).' }}
                                </small>
                            @endif
                        </div>
                    </div>

                    @include('products.partials.wholesale-fields', ['product' => $product])

                    @if ($currentBusiness?->isVatResponsible())
                        @php
                            $rawRateVal = old('tax_rate', $product->tax_rate);
                            $selectedTaxRate = ($rawRateVal !== null && $rawRateVal !== '') ? (string) (int) round((float) $rawRateVal) : '';
                        @endphp
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="tax_rate" class="form-label small fw-semibold text-secondary">Tarifa de IVA</label>
                                <select class="form-select @error('tax_rate') is-invalid @enderror" id="tax_rate" name="tax_rate">
                                    <option value="" {{ $selectedTaxRate === '' ? 'selected' : '' }}>Heredar del negocio ({{ (int) round((float) ($currentBusiness->default_tax_rate ?? 19)) }}%)</option>
                                    <option value="19" {{ $selectedTaxRate === '19' ? 'selected' : '' }}>IVA 19% (General)</option>
                                    <option value="5" {{ $selectedTaxRate === '5' ? 'selected' : '' }}>IVA 5% (Reducido)</option>
                                    <option value="0" {{ $selectedTaxRate === '0' ? 'selected' : '' }}>0% (Exento / Excluido)</option>
                                </select>
                                @error('tax_rate')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    @endif

                    <div class="row g-3 mb-3" id="simpleStockRow">
                        <div class="col-md-6">
                            <label for="stock" class="form-label small fw-semibold text-secondary">Stock Actual <span class="text-danger">*</span></label>
                            <input type="number" 
                                   min="0" 
                                   step="any"
                                   class="form-control @error('stock') is-invalid @enderror" 
                                   id="stock" 
                                   name="stock" 
                                   value="{{ old('stock', $product->stock) }}" 
                                   required>
                        </div>

                        <div class="col-md-6">
                            <label for="min_stock" class="form-label small fw-semibold text-secondary">Stock Mínimo (Alerta de reposición) <span class="text-danger">*</span></label>
                            <input type="number" 
                                   min="0" 
                                   step="any"
                                   class="form-control @error('min_stock') is-invalid @enderror" 
                                   id="min_stock" 
                                   name="min_stock" 
                                   value="{{ old('min_stock', $product->min_stock) }}" 
                                   required>
                        </div>
                    </div>

                    @include('products.partials.variant-builder', ['product' => $product])

                    <div class="mb-3">
                        <label for="description" class="form-label small fw-semibold text-secondary">Descripción del Producto (Opcional)</label>
                        <textarea class="form-control @error('description') is-invalid @enderror" 
                                  id="description" 
                                  name="description" 
                                  rows="3">{{ old('description', $product->description) }}</textarea>
                    </div>

                    <div class="mb-4 form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="is_active" name="is_active" value="1" {{ old('is_active', $product->is_active ? '1' : '0') == '1' ? 'checked' : '' }}>
                        <label class="form-check-label small fw-semibold text-secondary" for="is_active">Producto activo y disponible para venta</label>
                    </div>
                @endif

                <div class="d-flex justify-content-end gap-2">
                    <a href="{{ route('products.index') }}" class="btn btn-outline-secondary px-4 rounded-3">Cancelar</a>
                    <button type="submit" class="btn btn-primary px-4 rounded-3 fw-semibold">
                        <i class="bi bi-save me-1"></i> Guardar Cambios
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@if ($isRestaurant)
<script>
    const costPresets = {
        gram: [
            { value: '500', label: 'Por Libra (500 g)' },
            { value: '1000', label: 'Por Kilo (1.000 g)' },
            { value: '1', label: 'Por Gramo (1 g)' },
            { value: 'initial', label: 'Por el Stock Inicial ingresado' }
        ],
        milliliter: [
            { value: '1000', label: 'Por Litro (1.000 ml)' },
            { value: '500', label: 'Por Medio Litro (500 ml)' },
            { value: '1', label: 'Por Mililitro (1 ml)' },
            { value: 'initial', label: 'Por el Stock Inicial ingresado' }
        ],
        unit: [
            { value: '1', label: 'Por Unidad (1 und)' }
        ]
    };

    function onRawUnitChange() {
        const unitSelect = document.getElementById('raw_base_unit');
        const unit = unitSelect ? unitSelect.value : 'gram';
        const presetSelect = document.getElementById('raw_cost_preset');
        const suffixes = document.querySelectorAll('.raw_unit_suffix');

        const unitSymbol = unit === 'gram' ? 'g' : (unit === 'milliliter' ? 'ml' : 'und');
        suffixes.forEach(el => el.textContent = unitSymbol);

        if (presetSelect) {
            const currentVal = presetSelect.dataset.initialValue || presetSelect.value;
            presetSelect.innerHTML = '';
            const options = costPresets[unit] || costPresets.gram;
            options.forEach(opt => {
                const el = document.createElement('option');
                el.value = opt.value;
                el.textContent = opt.label;
                presetSelect.appendChild(el);
            });
            if (options.some(o => o.value === currentVal)) {
                presetSelect.value = currentVal;
            } else {
                presetSelect.selectedIndex = 0;
            }
            presetSelect.dataset.initialValue = ''; // Limpiar tras primer uso
        }

        updateRawCostCalculation();
    }

    function parseCopNumber(val) {
        if (!val) return 0;
        let clean = String(val).replace(/[^0-9]/g, '');
        return parseFloat(clean) || 0;
    }

    function updateRawCostCalculation() {
        const unitSelect = document.getElementById('raw_base_unit');
        const presetSelect = document.getElementById('raw_cost_preset');
        const costInput = document.getElementById('cost_price_raw');
        const stockInput = document.getElementById('stock_raw');
        const display = document.getElementById('raw_unit_cost_display');

        const unit = unitSelect ? unitSelect.value : 'gram';
        const unitLabel = unit === 'gram' ? 'gramo (g)' : (unit === 'milliliter' ? 'mililitro (ml)' : 'unidad (und)');
        const cost = parseCopNumber(costInput ? costInput.value : 0);
        const stock = parseFloat(stockInput ? stockInput.value : 0) || 0;
        const preset = presetSelect ? presetSelect.value : '500';

        let refQty = 1;
        if (preset === '500') refQty = 500;
        else if (preset === '1000') refQty = 1000;
        else if (preset === '1') refQty = 1;
        else if (preset === 'initial') refQty = stock > 0 ? stock : 1;

        const unitCost = refQty > 0 ? (cost / refQty) : 0;
        const formattedCost = unitCost < 1 && unitCost > 0 
            ? '$' + unitCost.toFixed(4).replace('.', ',') 
            : '$' + unitCost.toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

        if (display) {
            display.textContent = `${formattedCost} por cada ${unitLabel}`;
        }

        syncInventoryFields();
    }

    function syncInventoryFields() {
        const isStandard = document.getElementById('type_standard')?.checked;
        const isRaw = document.getElementById('type_raw_material')?.checked;

        const finalCost = document.getElementById('final_cost_price');
        const finalStock = document.getElementById('final_stock');
        const finalMinStock = document.getElementById('final_min_stock');
        const finalBaseUnit = document.getElementById('final_base_unit');
        const finalPreset = document.getElementById('final_cost_reference_preset');

        if (isStandard) {
            if (finalCost) finalCost.value = document.getElementById('cost_price_standard')?.value || '0';
            if (finalStock) finalStock.value = document.getElementById('stock_standard')?.value || '0';
            if (finalMinStock) finalMinStock.value = document.getElementById('min_stock_standard')?.value || '0';
            if (finalBaseUnit) finalBaseUnit.value = 'unit';
            if (finalPreset) finalPreset.value = '1';
        } else if (isRaw) {
            if (finalCost) finalCost.value = document.getElementById('cost_price_raw')?.value || '0';
            if (finalStock) finalStock.value = document.getElementById('stock_raw')?.value || '0';
            if (finalMinStock) finalMinStock.value = document.getElementById('min_stock_raw')?.value || '0';
            if (finalBaseUnit) finalBaseUnit.value = document.getElementById('raw_base_unit')?.value || 'gram';
            if (finalPreset) finalPreset.value = document.getElementById('raw_cost_preset')?.value || '500';
        }
    }

    function toggleRestaurantProductType() {
        const isDish = document.getElementById('type_dish')?.checked;
        const isStandard = document.getElementById('type_standard')?.checked;
        const isRaw = document.getElementById('type_raw_material')?.checked;

        const stdFields = document.getElementById('standard_inventory_fields');
        const rawFields = document.getElementById('raw_material_inventory_fields');
        const recipeSec = document.getElementById('recipe_section');
        const salePriceContainer = document.getElementById('sale_price_container');
        const salePriceInput = document.getElementById('sale_price');
        const menuAvailabilityContainer = document.getElementById('menu_availability_container');
        const nameContainer = document.getElementById('product_name_container');

        if (stdFields) stdFields.style.display = isStandard ? 'flex' : 'none';
        if (rawFields) rawFields.style.display = isRaw ? 'flex' : 'none';
        if (recipeSec) recipeSec.style.display = isDish ? 'block' : 'none';

        if (isRaw) {
            // Ocultar precio de venta y disponibilidad en carta para insumos
            if (salePriceContainer) salePriceContainer.classList.add('d-none');
            if (menuAvailabilityContainer) menuAvailabilityContainer.classList.add('d-none');
            if (salePriceInput) {
                salePriceInput.readOnly = true;
                salePriceInput.value = '0';
            }
            if (nameContainer) {
                nameContainer.classList.remove('col-md-8');
                nameContainer.classList.add('col-md-12');
            }
            onRawUnitChange();
        } else {
            // Restaurar para Carta/Menú o Mercancía
            if (salePriceContainer) salePriceContainer.classList.remove('d-none');
            if (menuAvailabilityContainer) menuAvailabilityContainer.classList.remove('d-none');
            if (salePriceInput) {
                salePriceInput.readOnly = false;
            }
            if (nameContainer) {
                nameContainer.classList.remove('col-md-12');
                nameContainer.classList.add('col-md-8');
            }
        }

        syncInventoryFields();
    }

    document.addEventListener('DOMContentLoaded', function () {
        toggleRestaurantProductType();
    });
</script>
@endif


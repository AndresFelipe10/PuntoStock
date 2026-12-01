@extends('layouts.app')

@section('title', $product->name)

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div class="d-flex align-items-center gap-3">
        <a href="{{ route('products.index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
            <i class="bi bi-arrow-left me-1"></i> Volver al Catálogo
        </a>
        <div>
            <h3 class="fw-bold mb-0">{{ $product->name }}</h3>
            <span class="badge bg-light text-dark font-monospace border">SKU: {{ $product->sku }}</span>
        </div>
    </div>

    <div class="d-flex align-items-center gap-2 flex-wrap">
        @if (! ($currentBusiness?->isRestaurant() ?? false) && filled($product->sku))
            <a href="{{ route('products.labels.single', $product) }}" target="_blank" class="btn btn-outline-dark rounded-pill px-4 fw-semibold">
                <i class="bi bi-upc-scan me-1"></i> Imprimir Etiqueta SKU
            </a>
        @endif
        @can('update', $product)
            <a href="{{ route('products.edit', $product) }}" class="btn btn-primary rounded-pill px-4 fw-semibold">
                <i class="bi bi-pencil-square me-1"></i> Editar Producto
            </a>
        @endcan
    </div>
</div>

<div class="row g-4">
    <!-- Información Principal -->
    <div class="col-lg-7">
        <div class="card card-custom p-4 bg-white mb-4">
            <h5 class="fw-bold mb-3 border-bottom pb-2">Información del Artículo</h5>

            <div class="row g-3 mb-3">
                <div class="col-sm-6">
                    <span class="text-muted small d-block">Categoría</span>
                    <span class="fw-semibold">
                        {{ $product->category ? $product->category->name : 'Sin categoría asignada' }}
                    </span>
                </div>
                <div class="col-sm-6">
                    <span class="text-muted small d-block">Estado</span>
                    @if ($product->is_active)
                        <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-2.5 py-1">
                            <i class="bi bi-check-circle-fill me-1"></i> Activo para ventas
                        </span>
                    @else
                        <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle rounded-pill px-2.5 py-1">
                            <i class="bi bi-dash-circle-fill me-1"></i> Inactivo
                        </span>
                    @endif
                </div>
            </div>

            <div class="mb-3">
                <span class="text-muted small d-block">Descripción</span>
                <p class="mb-0 text-secondary">{{ $product->description ?: 'Sin descripción detallada.' }}</p>
            </div>
        </div>

        <!-- Precios y Márgenes -->
        <div class="card card-custom p-4 bg-white mb-4">
            <h5 class="fw-bold mb-3 border-bottom pb-2">Precios y Rentabilidad</h5>

            <div class="row g-3 text-center">
                <div class="col-sm-4">
                    <div class="p-3 bg-light rounded-3">
                        <span class="text-muted small d-block">Precio de Compra</span>
                        <span class="fs-5 fw-bold text-dark">${{ number_format($product->cost_price, 2) }}</span>
                    </div>
                </div>
                <div class="col-sm-4">
                    <div class="p-3 bg-success-subtle rounded-3 border border-success-subtle">
                        <span class="text-success small d-block fw-semibold">Precio de Venta</span>
                        <span class="fs-5 fw-bold text-success">${{ number_format($product->sale_price, 2) }}</span>
                        @if ($currentBusiness?->isVatResponsible() && !$product->isDish() && !$product->isRawMaterial())
                            @php
                                $effRate = (int) round($product->effectiveTaxRate($currentBusiness));
                                $vatLabel = $effRate === 0 ? 'Exento 0%' : "IVA {$effRate}%";
                            @endphp
                            <span class="badge bg-white text-success border border-success-subtle d-inline-block mt-1">{{ $vatLabel }}</span>
                        @endif
                    </div>
                </div>
                <div class="col-sm-4">
                    @php
                        $margin = $product->sale_price - $product->cost_price;
                        $marginPercent = $product->cost_price > 0 ? ($margin / $product->cost_price) * 100 : 0;
                    @endphp
                    <div class="p-3 bg-primary-subtle rounded-3 border border-primary-subtle">
                        <span class="text-primary small d-block fw-semibold">Margen Bruto</span>
                        <span class="fs-5 fw-bold text-primary">${{ number_format($margin, 2) }}</span>
                        <span class="small d-block text-muted">({{ number_format($marginPercent, 1) }}%)</span>
                    </div>
                </div>
            </div>

            @if (!($currentBusiness?->isRestaurant() ?? false) && $product->isStandard() && $product->hasWholesalePrice())
                @php
                    $wPrice = (float) $product->wholesale_price;
                    $wCost = (float) ($product->cost_price ?? 0);
                    $wMargin = $wPrice - $wCost;
                    $wMarginPct = $wCost > 0 ? ($wMargin / $wCost) * 100 : 0;
                    $wMinQty = $product->wholesale_min_qty !== null ? \App\Models\Product::formatQuantityValue($product->wholesale_min_qty) : null;
                @endphp
                <div class="row g-3 text-center mt-2 pt-3 border-top">
                    <div class="col-sm-4">
                        <div class="p-3 bg-warning-subtle rounded-3 border border-warning-subtle">
                            <span class="text-warning-emphasis small d-block fw-semibold">Precio al por Mayor</span>
                            <span class="fs-5 fw-bold text-warning-emphasis">${{ number_format($wPrice, 2) }}</span>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-3 bg-light rounded-3 border">
                            <span class="text-muted small d-block fw-semibold">Cant. Mínima Sugerida</span>
                            <span class="fs-5 fw-bold text-dark">{{ $wMinQty ? $wMinQty . ' und' : 'Manual' }}</span>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-3 bg-light rounded-3 border">
                            <span class="text-secondary small d-block fw-semibold">Margen Bruto Mayorista</span>
                            <span class="fs-5 fw-bold text-dark">${{ number_format($wMargin, 2) }}</span>
                            <span class="small d-block text-muted">({{ number_format($wMarginPct, 1) }}%)</span>
                        </div>
                    </div>
                </div>
            @endif
        </div>

        @if (!($currentBusiness?->isRestaurant() ?? false) && $product->has_variants && $product->variants->isNotEmpty())
            <div class="card card-custom p-4 bg-white mb-4">
                <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2 flex-wrap gap-2">
                    <h5 class="fw-bold mb-0"><i class="bi bi-rulers text-primary me-2"></i>Tallas y Variantes</h5>
                    <a href="{{ route('products.labels.index', ['product_ids' => [$product->id]]) }}" class="btn btn-outline-dark btn-sm rounded-pill px-3 fw-semibold">
                        <i class="bi bi-upc-scan me-1"></i> Imprimir Lote por Tallas
                    </a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle table-hover mb-0">
                        <thead class="table-light small text-uppercase text-muted">
                            <tr>
                                <th>Talla</th>
                                <th>SKU Escaneable</th>
                                <th class="text-center">Stock / Mín.</th>
                                <th class="text-center">Estado</th>
                                <th class="text-end">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($product->variants as $variant)
                                @php
                                    $vOut = (float) $variant->stock <= 0;
                                    $vLow = (float) $variant->stock <= (float) $variant->min_stock;
                                @endphp
                                <tr class="{{ $variant->is_active ? '' : 'opacity-50' }}">
                                    <td class="fw-bold" style="color: #1B2A49;">{{ $variant->size_label }}</td>
                                    <td><span class="badge bg-light text-dark border font-monospace">{{ $variant->sku }}</span></td>
                                    <td class="text-center">
                                        <span class="fw-bold {{ $vOut ? 'text-danger' : ($vLow ? 'text-warning-emphasis' : 'text-success') }}">
                                            {{ \App\Models\Product::formatQuantityValue($variant->stock) }}
                                        </span>
                                        <span class="text-muted small">/ {{ \App\Models\Product::formatQuantityValue($variant->min_stock) }}</span>
                                    </td>
                                    <td class="text-center">
                                        @if (! $variant->is_active)
                                            <span class="badge bg-secondary-subtle text-secondary border rounded-pill">Inactiva</span>
                                        @elseif ($vOut)
                                            <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill">Agotada</span>
                                        @elseif ($vLow)
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill">Stock Bajo</span>
                                        @else
                                            <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill">Disponible</span>
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex gap-1">
                                            @can('create', App\Models\InventoryMovement::class)
                                                <a href="{{ route('inventory.create', ['product_id' => $product->id, 'variant_id' => $variant->id]) }}"
                                                   class="btn btn-sm btn-outline-primary rounded-pill px-2.5"
                                                   title="Ajustar stock de talla {{ $variant->size_label }}">
                                                    <i class="bi bi-arrow-left-right"></i>
                                                </a>
                                            @endcan
                                            <a href="{{ route('products.labels.single', [$product, 'variant_id' => $variant->id]) }}"
                                               target="_blank"
                                               class="btn btn-sm btn-outline-dark rounded-pill px-2.5"
                                               title="Imprimir etiqueta SKU {{ $variant->sku }}">
                                                <i class="bi bi-upc-scan"></i>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if ($product->recipeItems->isNotEmpty())
            <div class="card card-custom p-4 bg-white mb-4">
                <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2">
                    <h5 class="fw-bold mb-0"><i class="bi bi-diagram-3-fill text-primary me-2"></i>Receta e Insumos (Escandallo)</h5>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-3 py-1 fw-bold">
                        Costo Teórico: ${{ number_format($product->calculateRecipeCost(), 2) }}
                    </span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle table-hover mb-0">
                        <thead class="table-light small">
                            <tr>
                                <th>Insumo / Materia Prima</th>
                                <th class="text-center">Cantidad</th>
                                <th class="text-center">Unidad</th>
                                <th class="text-end">Costo Unit.</th>
                                <th class="text-end">Subtotal Costo</th>
                            </tr>
                        </thead>
                        <tbody class="small">
                            @foreach ($product->recipeItems as $item)
                                <tr>
                                    <td>
                                        <span class="fw-semibold">{{ $item->ingredient?->name ?? 'Insumo no disponible' }}</span>
                                        <small class="text-muted d-block font-monospace">SKU: {{ $item->ingredient?->sku ?? 'N/A' }}</small>
                                    </td>
                                    <td class="text-center fw-bold">{{ number_format($item->quantity, 3) }}</td>
                                    <td class="text-center text-muted">{{ $item->unit ?? 'und' }}</td>
                                    <td class="text-end text-muted">${{ number_format($item->ingredient?->cost_price ?? 0, 2) }}</td>
                                    <td class="text-end fw-semibold text-dark">${{ number_format($item->calculateSubtotalCost(), 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>

    <!-- Existencias y Alertas -->
    <div class="col-lg-5">
        <div class="card card-custom p-4 bg-white mb-4">
            <h5 class="fw-bold mb-3 border-bottom pb-2">Control de Existencias</h5>

            @php
                $isLowStock = $product->stock <= $product->min_stock;
                $unit = $product->unitAbbreviation();
                $formattedStock = $product->formatQuantity($product->stock);
                $formattedMin = $product->formatQuantity($product->min_stock);
                $unitLabel = ($unit === 'und.') ? 'unidades' : $unit;
            @endphp

            <div class="p-3 rounded-3 mb-3 text-center {{ $isLowStock ? 'bg-danger-subtle border border-danger-subtle text-danger' : 'bg-light text-dark' }}">
                <span class="small d-block fw-semibold">Stock Actual Disponible</span>
                <span class="display-5 fw-bold">{{ $formattedStock }}</span>
                <span class="d-block small mt-1">{{ $unitLabel }} en inventario</span>
            </div>

            <div class="d-flex justify-content-between align-items-center py-2 border-top">
                <span class="text-muted small">Nivel de alerta (Stock mínimo)</span>
                <span class="fw-semibold">{{ $formattedMin }} {{ $unitLabel }}</span>
            </div>

            <div class="d-flex justify-content-between align-items-center py-2 border-top">
                <span class="text-muted small">Estado de inventario</span>
                @if ($product->stock == 0)
                    <span class="badge bg-danger rounded-pill">Agotado</span>
                @elseif ($isLowStock)
                    <span class="badge bg-warning text-dark rounded-pill">Stock Bajo (Reponer)</span>
                @else
                    <span class="badge bg-success rounded-pill">Óptimo</span>
                @endif
            </div>
        </div>

        @if (!empty($barcodeSvg))
            <div class="card card-custom p-4 bg-white">
                <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2">
                    <h5 class="fw-bold mb-0"><i class="bi bi-upc-scan text-primary me-2"></i>Etiqueta SKU (Code 128)</h5>
                    <span class="badge bg-light text-dark border font-monospace">{{ $product->sku }}</span>
                </div>
                <div class="border rounded-3 p-3 bg-white text-center mb-3">
                    <div class="small fw-semibold text-truncate mb-1">{{ $product->name }}</div>
                    <div class="mx-auto" style="max-width: 240px; height: 58px;">
                        {!! $barcodeSvg !!}
                    </div>
                    <div class="small font-monospace fw-bold mt-1">{{ $product->sku }} · ${{ number_format($product->sale_price, 0, ',', '.') }}</div>
                </div>
                <form method="GET" action="{{ route('products.labels.single', $product) }}" target="_blank" class="row g-2 align-items-end">
                    @if (!($currentBusiness?->isRestaurant() ?? false) && $product->has_variants && $product->variants->where('is_active', true)->isNotEmpty())
                        <div class="col-12">
                            <label for="singleLabelVariant" class="form-label small text-muted mb-1">Talla / Variante</label>
                            <select id="singleLabelVariant" name="variant_id" class="form-select form-select-sm font-monospace">
                                @foreach ($product->variants->where('is_active', true) as $vOpt)
                                    <option value="{{ $vOpt->id }}">Talla {{ $vOpt->size_label }} ({{ $vOpt->sku }})</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="col-4">
                        <label for="singleLabelCopies" class="form-label small text-muted mb-1">Copias</label>
                        <input type="number" id="singleLabelCopies" name="copies" class="form-control form-control-sm text-center font-monospace" value="1" min="1" max="100">
                    </div>
                    <div class="col-8">
                        <label for="singleLabelLayout" class="form-label small text-muted mb-1">Formato</label>
                        <select id="singleLabelLayout" name="layout" class="form-select form-select-sm">
                            <option value="thermal_50x25">Térmica 50x25 mm</option>
                            <option value="thermal_80mm">Térmica 80 mm</option>
                            <option value="letter_3col">Hoja Carta (3 cols)</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-outline-primary btn-sm rounded-pill w-100 fw-semibold">
                            <i class="bi bi-printer me-1"></i> Imprimir Etiqueta(s)
                        </button>
                    </div>
                </form>
            </div>
        @endif
    </div>
</div>
@endsection

@extends('layouts.app')

@section('title', 'Nueva Cotización')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h3 class="fw-bold mb-1">Nueva Cotización / Proforma</h3>
        <p class="text-muted small mb-0">Prepara una propuesta comercial sin descontar inventario ni afectar caja.</p>
    </div>
    <a href="{{ route('quotations.index') }}" class="btn btn-outline-secondary rounded-pill px-3">
        <i class="bi bi-arrow-left me-1"></i> Volver a Cotizaciones
    </a>
</div>

@if ($errors->any())
    <div class="alert alert-danger rounded-3 mb-4">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        <strong>Revisa los datos:</strong>
        <ul class="mb-0 mt-1">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ route('quotations.store') }}" id="quotationForm">
    @csrf
    <div class="row g-4">
        {{-- Panel izquierdo: Catálogo --}}
        <div class="col-lg-8">
            <div class="card card-custom p-4 mb-4">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 border-bottom pb-2">
                    <h5 class="fw-bold mb-0"><i class="bi bi-box-seam me-2 text-primary"></i>Productos a Cotizar</h5>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="text-muted small fw-semibold d-none d-sm-inline">Tarifa:</span>
                        <div class="btn-group btn-group-sm" role="group" aria-label="Selector global de tarifa cotización" id="quotationGlobalPriceTierToggle">
                            <button type="button" class="btn btn-primary fw-semibold px-3 active" data-tier="retail" style="min-height: 36px;">
                                Al Detal
                            </button>
                            <button type="button" class="btn btn-outline-primary fw-semibold px-3" data-tier="wholesale" style="min-height: 36px;">
                                <i class="bi bi-tags me-1"></i>Al por Mayor
                            </button>
                        </div>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-6 position-relative">
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0"><i class="bi bi-upc-scan text-muted"></i></span>
                            <input type="text" id="quotationProductSearch" class="form-control border-start-0"
                                   placeholder="Buscar por nombre o SKU..." autocomplete="off">
                        </div>
                        <div id="quotationSearchResults" class="list-group position-absolute w-100 shadow-lg border rounded-3 overflow-auto"
                             style="display:none; max-height:260px; z-index: 1050; top: 100%; left: 0; background: #fff;"></div>
                    </div>
                    <div class="col-md-6">
                        <select id="quotationProductDropdown" class="form-select">
                            <option value="">-- O selecciona del catálogo --</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}"
                                        data-id="{{ $product->id }}"
                                        data-name="{{ $product->name }}"
                                        data-sku="{{ $product->sku }}"
                                        data-price="{{ $product->sale_price }}"
                                        data-stock="{{ $product->stock }}"
                                        data-tax-rate="{{ $product->effectiveTaxRate($currentBusiness ?? null) }}">
                                    {{ $product->name }} — ${{ number_format($product->sale_price, 0, ',', '.') }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th>Producto</th>
                                <th class="text-center" style="width: 100px;">Stock Ref.</th>
                                <th class="text-center" style="width: 145px;">Cantidad</th>
                                <th class="text-end" style="width: 120px;">P. Unitario</th>
                                <th class="text-end" style="width: 130px;">Subtotal</th>
                                <th class="text-center" style="width: 50px;"></th>
                            </tr>
                        </thead>
                        <tbody id="quotationCartBody">
                            <tr id="quotationEmptyRow">
                                <td colspan="6" class="text-center text-muted py-4">
                                    <i class="bi bi-file-earmark-plus fs-3 d-block mb-1 opacity-50"></i>
                                    Agrega productos para armar la cotización
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Panel derecho: Cliente, Vigencia y Totales --}}
        <div class="col-lg-4">
            <div class="card card-custom p-4 mb-4">
                <h5 class="fw-bold mb-3 border-bottom pb-2"><i class="bi bi-person-lines-fill me-2 text-primary"></i>Datos de la Proforma</h5>

                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label for="valid_until" class="form-label small fw-semibold text-muted mb-0">Válida hasta <span class="text-danger">*</span></label>
                        <div class="d-flex gap-1">
                            <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 rounded-pill q-valid-chip" data-days="7" style="font-size: 0.72rem;">+7 días</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 rounded-pill q-valid-chip" data-days="15" style="font-size: 0.72rem;">+15 días</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 rounded-pill q-valid-chip" data-days="30" style="font-size: 0.72rem;">+30 días</button>
                        </div>
                    </div>
                    <input type="date" id="valid_until" name="valid_until" class="form-control form-control-sm"
                           min="{{ now('America/Bogota')->format('Y-m-d') }}"
                           value="{{ old('valid_until', now('America/Bogota')->addDays(15)->format('Y-m-d')) }}" required>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted mb-1">Cliente Registrado (Opcional)</label>
                    <input type="hidden" id="q_customer_id" name="customer_id" value="{{ old('customer_id', $selectedCustomer?->id ?? '') }}">
                    <div class="position-relative">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" id="q_customer_search" class="form-control" placeholder="Buscar o seleccionar cliente..." autocomplete="off">
                            <button type="button" id="q_clear_customer" class="btn btn-outline-secondary {{ old('customer_id') ? '' : 'd-none' }}" title="Limpiar cliente" aria-label="Limpiar cliente">
                                <i class="bi bi-x"></i>
                            </button>
                            <button type="button"
                                    id="btnOpenQuickCustomer"
                                    class="btn btn-outline-primary bg-white text-primary d-inline-flex align-items-center justify-content-center px-3 flex-shrink-0 btn-quick-customer-trigger btn-open-quick-customer"
                                    data-bs-toggle="modal"
                                    data-bs-target="#quickCustomerModal"
                                    title="Crear cliente rápido"
                                    aria-label="Crear cliente rápido">
                                <i class="bi bi-person-plus fs-5" style="line-height: 1;"></i>
                            </button>
                        </div>
                        <div id="q_customer_results" class="list-group position-absolute shadow w-100 mt-1 d-none customer-search-dropdown" style="z-index: 1060; max-height: 260px; overflow-y: auto; -webkit-overflow-scrolling: touch; overscroll-behavior: contain;"></div>
                    </div>
                    <small class="text-muted d-block mt-1" id="q_selected_customer_label">
                        {{ $selectedCustomer ? ('Seleccionado: ' . $selectedCustomer->name) : 'O escribe los datos del prospecto debajo:' }}
                    </small>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-12">
                        <label for="customer_name" class="form-label small text-muted mb-1">Nombre / Razón Social</label>
                        <input type="text" id="customer_name" name="customer_name" class="form-control form-control-sm"
                               placeholder="Ej: Ferretería La 14 o Consumidor Final" value="{{ old('customer_name', $selectedCustomer?->name ?? '') }}">
                    </div>
                    <div class="col-6">
                        <label for="customer_document" class="form-label small text-muted mb-1">Cédula / NIT</label>
                        <input type="text" id="customer_document" name="customer_document" class="form-control form-control-sm font-monospace"
                               value="{{ old('customer_document', $selectedCustomer?->document ?? '') }}">
                    </div>
                    <div class="col-6">
                        <label for="customer_phone" class="form-label small text-muted mb-1">WhatsApp / Teléfono</label>
                        <input type="text" id="customer_phone" name="customer_phone" class="form-control form-control-sm font-monospace"
                               placeholder="3151234567" value="{{ old('customer_phone', $selectedCustomer?->phone ?? '') }}">
                    </div>
                </div>

                <div class="border-top pt-3 mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="text-muted small">Subtotal</span>
                        <span class="fw-semibold font-monospace" id="qDisplaySubtotal">$0</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <label for="q_discount_percentage" class="text-muted small mb-0">Descuento (%)</label>
                        <input type="number" id="q_discount_percentage" name="discount_percentage"
                               class="form-control form-control-sm text-end font-monospace" style="width: 90px;"
                               min="0" max="100" step="0.5" value="{{ old('discount_percentage', 0) }}">
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-2 text-danger small">
                        <span>Descuento aplicado</span>
                        <span class="font-monospace" id="qDisplayDiscount">-$0</span>
                    </div>
                    @if ($businessTaxEnabled)
                        <div class="d-flex justify-content-between align-items-center mb-2 small">
                            <span class="text-muted">Base Gravable</span>
                            <span class="font-monospace" id="qDisplayBase">$0</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2 small">
                            <span class="text-muted">IVA Discriminado</span>
                            <span class="font-monospace text-primary" id="qDisplayIva">$0</span>
                        </div>
                    @endif
                    <hr>
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="fw-bold fs-5">Total Cotizado</span>
                        <span class="fw-bold fs-4 text-primary font-monospace" id="qDisplayTotal">$0</span>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="q_notes" class="form-label small text-muted mb-1">Condiciones comerciales / Notas</label>
                    <textarea id="q_notes" name="notes" rows="2" class="form-control form-control-sm"
                              placeholder="Ej: Tiempo de entrega 2 días hábiles, precios sujetos a disponibilidad...">{{ old('notes') }}</textarea>
                </div>

                <button type="submit" class="btn btn-primary rounded-pill w-100 fw-bold py-2" id="btnSubmitQuotation" disabled style="min-height: 44px;">
                    <i class="bi bi-check-circle me-1"></i> Guardar Cotización
                </button>
            </div>
        </div>
    </div>
</form>

@include('customers.partials.quick-create-modal')

@include('partials.customer-search-autocomplete-script')

<script>
document.addEventListener('DOMContentLoaded', function () {
    const catalog = @json($catalogProducts ?? []);
    const taxEnabled = @json((bool) ($businessTaxEnabled ?? false));
    const defaultTaxRate = @json((float) ($businessDefaultTaxRate ?? 19.0));
    const taxIncluded = @json((bool) ($businessTaxIncluded ?? true));

    const searchInput = document.getElementById('quotationProductSearch');
    const searchResults = document.getElementById('quotationSearchResults');
    const dropdown = document.getElementById('quotationProductDropdown');
    const cartBody = document.getElementById('quotationCartBody');
    const emptyRow = document.getElementById('quotationEmptyRow');
    const discountInput = document.getElementById('q_discount_percentage');
    const btnSubmit = document.getElementById('btnSubmitQuotation');
    const validUntilInput = document.getElementById('valid_until');

    let cart = [];
    let activeGlobalTier = 'retail';

    function getWholesalePrice(p) {
        const w = parseFloat(p && p.wholesale_price !== null && p.wholesale_price !== undefined ? p.wholesale_price : 0);
        return Number.isFinite(w) && w > 0 ? w : 0;
    }
    function getWholesaleMinQty(p) {
        const q = parseFloat(p && p.wholesale_min_qty !== null && p.wholesale_min_qty !== undefined ? p.wholesale_min_qty : 0);
        return Number.isFinite(q) && q >= 2 ? q : 0;
    }
    function resolveUnitPrice(item, tier) {
        const wp = getWholesalePrice(item);
        if (tier === 'wholesale' && wp > 0) return wp;
        return parseFloat(item.sale_price || 0) || 0;
    }
    function applyAutoWholesaleRule(item) {
        if (item.manual_price_override) return;
        const wp = getWholesalePrice(item);
        const minQ = getWholesaleMinQty(item);
        if (wp <= 0) {
            item.price_type = 'retail';
            item.unit_price = resolveUnitPrice(item, 'retail');
            item.auto_wholesale_applied = false;
            return;
        }
        if (activeGlobalTier === 'wholesale') {
            item.price_type = 'wholesale';
            item.unit_price = wp;
            item.auto_wholesale_applied = false;
            return;
        }
        if (minQ >= 2 && item.quantity >= minQ) {
            item.price_type = 'wholesale';
            item.unit_price = wp;
            item.auto_wholesale_applied = true;
        } else {
            item.price_type = 'retail';
            item.unit_price = resolveUnitPrice(item, 'retail');
            item.auto_wholesale_applied = false;
        }
    }

    const qTierButtons = document.querySelectorAll('#quotationGlobalPriceTierToggle button[data-tier]');
    qTierButtons.forEach(btn => {
        btn.addEventListener('click', function () {
            const tier = this.dataset.tier === 'wholesale' ? 'wholesale' : 'retail';
            activeGlobalTier = tier;
            qTierButtons.forEach(b => {
                const isSel = b.dataset.tier === tier;
                b.classList.toggle('btn-primary', isSel);
                b.classList.toggle('btn-outline-primary', !isSel);
                b.classList.toggle('active', isSel);
            });
            cart.forEach(item => {
                item.manual_price_override = false;
                item.auto_wholesale_applied = false;
                const wp = getWholesalePrice(item);
                if (tier === 'wholesale' && wp > 0) {
                    item.price_type = 'wholesale';
                    item.unit_price = wp;
                } else {
                    item.price_type = 'retail';
                    item.unit_price = resolveUnitPrice(item, 'retail');
                    applyAutoWholesaleRule(item);
                }
            });
            renderCart();
            if (searchResults.style.display === 'block' && searchInput.value.trim()) {
                searchInput.dispatchEvent(new Event('input'));
            }
        });
    });

    function esc(s) {
        return String(s || '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    }
    function fmtCop(n) {
        const val = parseFloat(n) || 0;
        const hasCents = Math.abs(val - Math.round(val)) > 0.001;
        return val.toLocaleString('es-CO', { minimumFractionDigits: hasCents ? 2 : 0, maximumFractionDigits: hasCents ? 2 : 0 });
    }
    function round2(n) { return Math.round((n + Number.EPSILON) * 100) / 100; }

    function addToQuotation(p, chosenVariant = null) {
        const prodId = parseInt(p.id, 10);

        let resolvedVariant = chosenVariant;
        if (p.has_variants && Array.isArray(p.variants) && p.variants.length > 0) {
            if (!resolvedVariant && p.matched_variant_id) {
                resolvedVariant = p.variants.find(v => parseInt(v.id, 10) === parseInt(p.matched_variant_id, 10)) || null;
            }
            if (!resolvedVariant) {
                searchResults.style.display = 'none';
                window.openVariantPickerModal(p, {
                    allowZeroStock: true,
                    subtitle: 'Elige la talla o variante para incluir en la cotización:',
                    onSelect: function (variantObj) {
                        addToQuotation(p, variantObj);
                    }
                });
                return;
            }
        }

        const variantId = resolvedVariant ? parseInt(resolvedVariant.id, 10) : null;
        const variantLabel = resolvedVariant ? (resolvedVariant.size_label || '') : null;
        const effectiveSku = resolvedVariant ? (resolvedVariant.sku || p.sku || '') : (p.sku || '');
        const effectiveStock = resolvedVariant ? parseFloat(resolvedVariant.stock || 0) : parseFloat(p.stock || 0);

        const existing = cart.find(c => c.product_id === prodId && (c.product_variant_id || null) === (variantId || null));
        if (existing) {
            existing.quantity += 1;
            applyAutoWholesaleRule(existing);
        } else {
            const retailPrice = parseFloat(p.sale_price ?? p.price ?? 0);
            const wholesalePrice = getWholesalePrice(p);
            const wholesaleMinQty = getWholesaleMinQty(p);
            const newItem = {
                product_id: prodId,
                product_variant_id: variantId,
                variant_label: variantLabel,
                name: p.name,
                sku: effectiveSku,
                stock: effectiveStock,
                sale_price: retailPrice,
                wholesale_price: wholesalePrice,
                wholesale_min_qty: wholesaleMinQty,
                price_type: (activeGlobalTier === 'wholesale' && wholesalePrice > 0) ? 'wholesale' : 'retail',
                manual_price_override: false,
                auto_wholesale_applied: false,
                unit_price: retailPrice,
                tax_rate: taxEnabled ? parseFloat(p.effective_tax_rate ?? p.tax_rate ?? defaultTaxRate) : 0,
                quantity: 1
            };
            applyAutoWholesaleRule(newItem);
            cart.push(newItem);
        }
        searchInput.value = '';
        searchResults.style.display = 'none';
        renderCart();
    }

    function updateTotals() {
        let subtotal = 0;
        cart.forEach(i => { subtotal += i.quantity * i.unit_price; });
        subtotal = round2(subtotal);

        const pct = Math.min(100, Math.max(0, parseFloat(discountInput.value) || 0));
        const discount = round2(subtotal * (pct / 100));

        let taxBase = 0;
        let taxIva = 0;
        let runningDisc = 0;
        cart.forEach((item, idx) => {
            const lineGross = round2(item.quantity * item.unit_price);
            let lineDisc = 0;
            if (discount > 0 && subtotal > 0) {
                if (idx === cart.length - 1) {
                    lineDisc = round2(Math.max(0, discount - runningDisc));
                } else {
                    lineDisc = round2(lineGross * (pct / 100));
                    runningDisc = round2(runningDisc + lineDisc);
                }
            }
            const lineNet = Math.max(0, round2(lineGross - lineDisc));
            let lineBase = lineNet;
            let lineTax = 0;
            if (taxEnabled) {
                const r = item.tax_rate || 0;
                if (taxIncluded) {
                    lineBase = r > 0 ? round2(lineNet / (1 + (r / 100))) : lineNet;
                    lineTax = round2(lineNet - lineBase);
                } else {
                    lineBase = lineNet;
                    lineTax = r > 0 ? round2(lineBase * (r / 100)) : 0;
                }
            }
            taxBase = round2(taxBase + lineBase);
            taxIva = round2(taxIva + lineTax);
        });

        const total = round2(taxBase + taxIva);
        document.getElementById('qDisplaySubtotal').textContent = '$' + fmtCop(subtotal);
        document.getElementById('qDisplayDiscount').textContent = '-$' + fmtCop(discount);
        document.getElementById('qDisplayTotal').textContent = '$' + fmtCop(total);
        if (taxEnabled) {
            const baseEl = document.getElementById('qDisplayBase');
            const ivaEl = document.getElementById('qDisplayIva');
            if (baseEl) baseEl.textContent = '$' + fmtCop(taxBase);
            if (ivaEl) ivaEl.textContent = '$' + fmtCop(taxIva);
        }
    }

    function renderCart() {
        cartBody.innerHTML = '';
        if (cart.length === 0) {
            cartBody.appendChild(emptyRow);
            btnSubmit.disabled = true;
            updateTotals();
            return;
        }
        btnSubmit.disabled = false;
        cart.forEach((item, idx) => {
            const wp = getWholesalePrice(item);
            const activeTier = (wp > 0 && item.price_type === 'wholesale') ? 'wholesale' : 'retail';
            const tierToggleHtml = wp > 0
                ? `<div class="btn-group btn-group-sm mt-1" role="group">
                       <button type="button" class="btn ${activeTier !== 'wholesale' ? 'btn-dark active' : 'btn-outline-secondary'} py-0 px-1.5 q-tier-btn" data-idx="${idx}" data-tier="retail" style="font-size:0.68rem;">Detal</button>
                       <button type="button" class="btn ${activeTier === 'wholesale' ? 'btn-warning text-dark fw-bold active' : 'btn-outline-secondary'} py-0 px-1.5 q-tier-btn" data-idx="${idx}" data-tier="wholesale" style="font-size:0.68rem;">Mayor</button>
                   </div>` +
                   (item.auto_wholesale_applied && activeTier === 'wholesale'
                       ? `<div class="text-success fw-semibold mt-1" style="font-size:0.68rem;">Mayor &ge;${item.wholesale_min_qty}</div>`
                       : '')
                : (activeGlobalTier === 'wholesale'
                    ? `<div><span class="badge bg-light text-muted border mt-1" style="font-size:0.66rem;">Solo detal</span></div>`
                    : '');

            const variantBadge = item.variant_label
                ? `<span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size:0.68rem;">Talla: ${esc(item.variant_label)}</span>`
                : '';
            const variantHidden = item.product_variant_id
                ? `<input type="hidden" name="items[${idx}][product_variant_id]" value="${item.product_variant_id}">`
                : '';

            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td>
                    <span class="fw-semibold">${esc(item.name)}</span>
                    ${variantBadge}
                    <small class="text-muted d-block font-monospace">${esc(item.sku)}</small>
                    <input type="hidden" name="items[${idx}][product_id]" value="${item.product_id}">
                    ${variantHidden}
                    <input type="hidden" name="items[${idx}][price_type]" value="${activeTier}">
                </td>
                <td class="text-center">
                    <span class="badge ${item.stock <= 0 ? 'bg-warning-subtle text-warning-emphasis border-warning-subtle' : 'bg-light text-dark'} border rounded-pill">${item.stock}</span>
                </td>
                <td class="text-center">
                    <div class="input-group input-group-sm justify-content-center mx-auto" style="max-width: 125px;">
                        <button type="button" class="btn btn-outline-secondary q-minus" data-idx="${idx}"><i class="bi bi-dash"></i></button>
                        <input type="number" name="items[${idx}][quantity]" value="${item.quantity}" min="1" class="form-control text-center font-monospace fw-bold q-qty" data-idx="${idx}">
                        <button type="button" class="btn btn-outline-secondary q-plus" data-idx="${idx}"><i class="bi bi-plus"></i></button>
                    </div>
                </td>
                <td class="text-end font-monospace">
                    <div>$${fmtCop(item.unit_price)}</div>
                    ${tierToggleHtml}
                </td>
                <td class="text-end font-monospace fw-semibold">$${fmtCop(item.quantity * item.unit_price)}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-outline-danger rounded-circle q-rem" data-idx="${idx}"><i class="bi bi-trash3"></i></button>
                </td>
            `;
            cartBody.appendChild(tr);
        });

        cartBody.querySelectorAll('.q-tier-btn').forEach(b => b.addEventListener('click', function () {
            const idx = parseInt(this.dataset.idx, 10);
            const item = cart[idx];
            if (!item) return;
            const tier = this.dataset.tier === 'wholesale' ? 'wholesale' : 'retail';
            if (tier === 'wholesale' && getWholesalePrice(item) <= 0) return;
            item.manual_price_override = true;
            item.auto_wholesale_applied = false;
            item.price_type = tier;
            item.unit_price = resolveUnitPrice(item, tier);
            renderCart();
        }));
        cartBody.querySelectorAll('.q-minus').forEach(b => b.addEventListener('click', function () {
            const idx = parseInt(this.dataset.idx, 10);
            if (cart[idx].quantity > 1) {
                cart[idx].quantity -= 1;
                applyAutoWholesaleRule(cart[idx]);
                renderCart();
            }
        }));
        cartBody.querySelectorAll('.q-plus').forEach(b => b.addEventListener('click', function () {
            const idx = parseInt(this.dataset.idx, 10);
            cart[idx].quantity += 1;
            applyAutoWholesaleRule(cart[idx]);
            renderCart();
        }));
        cartBody.querySelectorAll('.q-qty').forEach(inp => inp.addEventListener('change', function () {
            const idx = parseInt(this.dataset.idx, 10);
            cart[idx].quantity = Math.max(1, parseInt(this.value, 10) || 1);
            applyAutoWholesaleRule(cart[idx]);
            renderCart();
        }));
        cartBody.querySelectorAll('.q-rem').forEach(b => b.addEventListener('click', function () {
            cart.splice(parseInt(this.dataset.idx, 10), 1);
            renderCart();
        }));
        updateTotals();
    }

    searchInput.addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        searchResults.innerHTML = '';
        if (!q) { searchResults.style.display = 'none'; return; }
        const matches = [];
        for (const p of catalog) {
            const nameMatch = (p.name || '').toLowerCase().includes(q);
            const skuLower = (p.sku || '').toLowerCase();
            const skuMatch = skuLower.includes(q);
            if (p.has_variants && Array.isArray(p.variants)) {
                const exactVars = p.variants.filter(v => (v.sku || '').toLowerCase() === q);
                const partialVars = exactVars.length > 0
                    ? exactVars
                    : p.variants.filter(v =>
                        (v.sku || '').toLowerCase().includes(q)
                        || (v.size_label || '').toLowerCase() === q
                    );
                if (partialVars.length === 1 && skuLower !== q && !nameMatch && !skuMatch) {
                    const partialVar = partialVars[0];
                    matches.push({
                        ...p,
                        matched_variant_id: partialVar.id,
                        matched_variant_label: partialVar.size_label,
                        matched_variant_sku: partialVar.sku,
                    });
                    continue;
                }
                if (partialVars.length > 1) {
                    matches.push({
                        ...p,
                        matched_variant_id: null,
                        matched_variant_label: null,
                        matched_variant_sku: null,
                    });
                    continue;
                }
            }
            if (nameMatch || skuMatch) {
                matches.push(p);
            }
        }
        const topMatches = matches.slice(0, 12);
        if (topMatches.length === 0) {
            searchResults.innerHTML = '<div class="list-group-item text-muted small">Sin coincidencias</div>';
        } else {
            topMatches.forEach(p => {
                const wp = getWholesalePrice(p);
                const dispPrice = (activeGlobalTier === 'wholesale' && wp > 0) ? wp : p.sale_price;
                const badgeHtml = activeGlobalTier === 'wholesale'
                    ? (wp > 0
                        ? '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1" style="font-size:0.66rem;">Mayor</span>'
                        : '<span class="badge bg-light text-muted border ms-1" style="font-size:0.66rem;">Solo detal</span>')
                    : '';
                const varBadgeHtml = p.matched_variant_id
                    ? `<span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size:0.66rem;">Talla: ${esc(p.matched_variant_label)}</span>`
                    : (p.has_variants && Array.isArray(p.variants) && p.variants.length > 0
                        ? `<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle ms-1" style="font-size:0.66rem;">${p.variants.length} tallas</span>`
                        : '');
                const dispSku = p.matched_variant_sku || p.sku || '';
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2';
                btn.innerHTML = `<span><strong>${esc(p.name)}</strong>${varBadgeHtml} <small class="text-muted font-monospace ms-1">${esc(dispSku)}</small>${badgeHtml}</span><span class="fw-bold font-monospace text-primary">$${fmtCop(dispPrice)}</span>`;
                btn.addEventListener('click', () => addToQuotation(p));
                searchResults.appendChild(btn);
            });
        }
        searchResults.style.display = 'block';
    });

    searchInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            const q = this.value.trim().toLowerCase();
            if (!q) return;
            let exact = null;
            for (const p of catalog) {
                const parentSkuLower = (p.sku || '').toLowerCase();
                if (p.has_variants && Array.isArray(p.variants)) {
                    const vMatches = p.variants.filter(v => (v.sku || '').toLowerCase() === q);
                    if (vMatches.length === 1 && parentSkuLower !== q) {
                        const vMatch = vMatches[0];
                        exact = {
                            ...p,
                            matched_variant_id: vMatch.id,
                            matched_variant_label: vMatch.size_label,
                            matched_variant_sku: vMatch.sku,
                        };
                        break;
                    }
                    if (vMatches.length > 1 || parentSkuLower === q) {
                        exact = {
                            ...p,
                            matched_variant_id: null,
                            matched_variant_label: null,
                            matched_variant_sku: null,
                        };
                        break;
                    }
                }
                if (parentSkuLower === q) {
                    exact = p;
                    break;
                }
            }
            if (exact) {
                addToQuotation(exact);
            } else {
                const firstBtn = searchResults.querySelector('button.list-group-item-action');
                if (firstBtn) firstBtn.click();
            }
        }
    });

    dropdown.addEventListener('change', function () {
        const id = parseInt(this.value, 10);
        if (!id) return;
        const p = catalog.find(item => item.id === id);
        if (p) addToQuotation(p);
        this.selectedIndex = 0;
    });

    discountInput.addEventListener('input', updateTotals);

    document.querySelectorAll('.q-valid-chip').forEach(btn => {
        btn.addEventListener('click', function () {
            const days = parseInt(this.dataset.days, 10) || 15;
            const d = new Date();
            d.setDate(d.getDate() + days);
            validUntilInput.value = d.toISOString().split('T')[0];
        });
    });

    // Búsqueda rápida de clientes (desplegable automático + caché + teclado + creación rápida)
    const cSearch = document.getElementById('q_customer_search');
    const cResults = document.getElementById('q_customer_results');
    const cIdInput = document.getElementById('q_customer_id');
    const cClear = document.getElementById('q_clear_customer');
    const cLabel = document.getElementById('q_selected_customer_label');
    const cName = document.getElementById('customer_name');
    const cDoc = document.getElementById('customer_document');
    const cPhone = document.getElementById('customer_phone');
    let qCustomerController = null;

    function applyQuotationCustomer(c) {
        if (!c || !c.id) {
            return;
        }
        cIdInput.value = c.id;
        cName.value = c.name || '';
        cDoc.value = c.document || '';
        cPhone.value = c.phone || '';
        cLabel.textContent = 'Cliente vinculado: ' + c.name;
        cClear.classList.remove('d-none');
        if (cSearch) {
            cSearch.value = '';
        }
        if (qCustomerController) {
            qCustomerController.close();
        }
    }

    const qQuickCustomerController = window.initQuickCustomerModal({
        storeUrl: @json(route('customers.store')),
        onSuccess: function (data) {
            if (qCustomerController) {
                qCustomerController.invalidateCache();
            }
            applyQuotationCustomer(data);
        }
    });

    qCustomerController = (cSearch && cResults)
        ? window.initCustomerSearchAutocomplete({
            input: cSearch,
            resultsContainer: cResults,
            searchUrl: @json(route('customers.search')),
            onSelect: applyQuotationCustomer,
            onQuickCreate: function (queryText) {
                if (qQuickCustomerController) {
                    qQuickCustomerController.openWithPrefill(queryText);
                }
            }
        })
        : null;

    if (cClear) {
        cClear.addEventListener('click', () => {
            cIdInput.value = '';
            cName.value = '';
            cDoc.value = '';
            cPhone.value = '';
            if (cSearch) cSearch.value = '';
            cLabel.textContent = 'O escribe los datos del prospecto debajo:';
            cClear.classList.add('d-none');
            if (qCustomerController) qCustomerController.close();
        });
    }
});
</script>
@include('products.partials.variant-picker-modal')
@endsection

@extends('layouts.app')

@section('title', 'Registrar Compra a Proveedor')

@section('content')
<div class="container-fluid px-3 px-md-4 py-3">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
        <div>
            <div class="d-flex align-items-center gap-2">
                <a href="{{ route('purchases.index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-left me-1"></i> Volver
                </a>
                <h3 class="fw-bold mb-0">
                    <i class="bi bi-bag-plus text-primary me-2"></i>Registrar Compra a Proveedor
                </h3>
            </div>
            <p class="text-muted small mb-0 mt-1">
                Ingresa facturas de mercancía o insumos al Kardex, actualiza costos y gestiona pagos de contado o crédito.
            </p>
        </div>
    </div>

    <form method="POST" action="{{ route('purchases.store') }}" id="purchaseForm">
        @csrf
        <div class="row g-4">
            {{-- Columna Principal Izquierda: Proveedor, Política de Costos e Ítems --}}
            <div class="col-12 col-xl-8">
                {{-- Card 1: Encabezado de Factura --}}
                <div class="card border-0 shadow-sm rounded-4 mb-4">
                    <div class="card-header bg-white py-3 px-4 border-bottom">
                        <h5 class="fw-bold mb-0">1. Datos de la Factura y Política de Costos</h5>
                    </div>
                    <div class="card-body p-3 p-md-4">
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="supplier_id" class="form-label small fw-semibold text-secondary mb-1">
                                    Proveedor <span class="text-danger">*</span>
                                </label>
                                <div class="input-group">
                                    <select id="supplier_id" name="supplier_id" class="form-select @error('supplier_id') is-invalid @enderror" required>
                                        <option value="">Selecciona un proveedor...</option>
                                        @foreach($suppliers as $sup)
                                            <option value="{{ $sup->id }}" @selected(old('supplier_id', $selectedSupplierId) == $sup->id)>
                                                {{ $sup->name }}{{ $sup->identification_number ? ' (' . $sup->identification_number . ')' : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <button type="button" class="btn btn-outline-primary fw-semibold" data-bs-toggle="modal" data-bs-target="#quickSupplierModal" title="Crear proveedor rápido">
                                        <i class="bi bi-plus-lg"></i> Nuevo
                                    </button>
                                </div>
                                @error('supplier_id')
                                    <div class="text-danger small mt-1">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-3">
                                <label for="supplier_invoice_number" class="form-label small fw-semibold text-secondary mb-1">
                                    N° Factura del Proveedor
                                </label>
                                <input type="text" id="supplier_invoice_number" name="supplier_invoice_number"
                                       class="form-control font-monospace @error('supplier_invoice_number') is-invalid @enderror"
                                       value="{{ old('supplier_invoice_number') }}" maxlength="60" placeholder="Ej. FAC-99021">
                                @error('supplier_invoice_number')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-3">
                                <label for="purchase_date" class="form-label small fw-semibold text-secondary mb-1">
                                    Fecha y Hora Compra
                                </label>
                                <input type="datetime-local" id="purchase_date" name="purchase_date"
                                       class="form-control"
                                       value="{{ old('purchase_date', now('America/Bogota')->format('Y-m-d\TH:i')) }}">
                            </div>
                        </div>

                        <div>
                            <label class="form-label small fw-semibold text-secondary mb-2">
                                Política de Actualización de Costos en Inventario <span class="text-danger">*</span>
                            </label>
                            <div class="row g-2">
                                <div class="col-md-4">
                                    <input type="radio" class="btn-check cost-mode-radio" name="cost_update_mode" id="modeWeighted" value="weighted_average"
                                           @checked(old('cost_update_mode', 'weighted_average') === 'weighted_average')>
                                    <label class="btn btn-outline-primary w-100 text-start p-2 rounded-3 h-100" for="modeWeighted">
                                        <div class="fw-bold small"><i class="bi bi-calculator me-1"></i>Promedio Ponderado</div>
                                        <div class="text-muted" style="font-size: 0.74rem;">Equilibra costo existente + compra</div>
                                    </label>
                                </div>
                                <div class="col-md-4">
                                    <input type="radio" class="btn-check cost-mode-radio" name="cost_update_mode" id="modeLast" value="last_cost"
                                           @checked(old('cost_update_mode') === 'last_cost')>
                                    <label class="btn btn-outline-primary w-100 text-start p-2 rounded-3 h-100" for="modeLast">
                                        <div class="fw-bold small"><i class="bi bi-arrow-up-right-circle me-1"></i>Último Costo</div>
                                        <div class="text-muted" style="font-size: 0.74rem;">Reemplaza por costo de esta factura</div>
                                    </label>
                                </div>
                                <div class="col-md-4">
                                    <input type="radio" class="btn-check cost-mode-radio" name="cost_update_mode" id="modeKeep" value="keep_current"
                                           @checked(old('cost_update_mode') === 'keep_current')>
                                    <label class="btn btn-outline-secondary w-100 text-start p-2 rounded-3 h-100" for="modeKeep">
                                        <div class="fw-bold small"><i class="bi bi-lock me-1"></i>Mantener Costo Actual</div>
                                        <div class="text-muted" style="font-size: 0.74rem;">Solo suma stock al Kardex</div>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Card 2: Buscador y Tabla de Ítems --}}
                <div class="card border-0 shadow-sm rounded-4">
                    <div class="card-header bg-white py-3 px-4 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h5 class="fw-bold mb-0">2. Productos / Insumos Recibidos</h5>
                        <span class="badge bg-light text-secondary border" id="itemsCountBadge">0 ítems</span>
                    </div>
                    <div class="card-body p-3 p-md-4">
                        <div class="position-relative mb-3">
                            <label for="purchaseProductSearch" class="form-label small fw-semibold text-secondary mb-1">
                                Buscar Producto o Insumo (Nombre o SKU — incluye agotados en $0 stock)
                            </label>
                            <div class="input-group">
                                <span class="input-group-text bg-white"><i class="bi bi-search text-primary"></i></span>
                                <input type="text" id="purchaseProductSearch" class="form-control" autocomplete="off"
                                       placeholder="Escribe nombre o escanea SKU para agregar a la factura...">
                            </div>
                            <div id="purchaseSearchResults" class="list-group position-absolute w-100 shadow-lg mt-1 d-none" style="z-index: 1050; max-height: 280px; overflow-y: auto;"></div>
                        </div>

                        @error('items')
                            <div class="alert alert-danger small py-2">{{ $message }}</div>
                        @enderror

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 small" id="purchaseItemsTable">
                                <thead class="table-light text-secondary text-uppercase">
                                    <tr>
                                        <th style="min-width: 190px;">Producto / Insumo</th>
                                        <th style="width: 115px;">Cantidad</th>
                                        <th style="width: 145px;">Costo Unit. Neto</th>
                                        <th style="width: 90px;">IVA %</th>
                                        <th style="width: 155px;">PVP Venta / Margen</th>
                                        <th class="text-end" style="width: 120px;">Subtotal</th>
                                        <th class="text-end" style="width: 48px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="purchaseItemsBody">
                                    <tr id="emptyItemsRow">
                                        <td colspan="7" class="text-center py-4 text-muted">
                                            <i class="bi bi-box-seam fs-3 d-block mb-1 opacity-50"></i>
                                            Busca y selecciona arriba los productos o insumos recibidos en esta factura.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Columna Derecha: Totales y Pago Contado / Crédito --}}
            <div class="col-12 col-xl-4">
                <div class="card border-0 shadow-sm rounded-4 sticky-top" style="top: 1rem;">
                    <div class="card-header bg-white py-3 px-4 border-bottom">
                        <h5 class="fw-bold mb-0">3. Liquidación y Pago</h5>
                    </div>
                    <div class="card-body p-3 p-md-4">
                        {{-- Resumen Totales --}}
                        <div class="bg-light rounded-3 p-3 border mb-3 small">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">Subtotal Neto:</span>
                                <strong class="font-monospace" id="summarySubtotal">$0</strong>
                            </div>
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">IVA Facturado:</span>
                                <strong class="font-monospace" id="summaryIva">$0</strong>
                            </div>
                            <div class="d-flex justify-content-between border-top pt-2 mt-2 fs-5 fw-bold text-primary">
                                <span>Total Factura:</span>
                                <span class="font-monospace" id="summaryTotal">$0</span>
                            </div>
                        </div>

                        {{-- Modalidad Contado vs Crédito --}}
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary mb-2">Modalidad de Pago</label>
                            <div class="row g-2">
                                <div class="col-6">
                                    <input type="radio" class="btn-check" name="is_credit" id="payModeCash" value="0" @checked(! old('is_credit'))>
                                    <label class="btn btn-outline-success w-100 fw-semibold small py-2" for="payModeCash">
                                        <i class="bi bi-cash-coin me-1"></i>Contado
                                    </label>
                                </div>
                                <div class="col-6">
                                    <input type="radio" class="btn-check" name="is_credit" id="payModeCredit" value="1" @checked(old('is_credit'))>
                                    <label class="btn btn-outline-warning w-100 fw-semibold small py-2 text-dark" for="payModeCredit">
                                        <i class="bi bi-calendar-check me-1"></i>Crédito (CxP)
                                    </label>
                                </div>
                            </div>
                        </div>

                        {{-- Opciones exclusivas de Crédito --}}
                        <div id="creditOptionsPanel" class="d-none mb-3 p-3 bg-warning-subtle rounded-3 border border-warning-subtle">
                            <div class="mb-2">
                                <label for="due_date" class="form-label small fw-semibold text-dark mb-1">
                                    Fecha de Vencimiento (Opcional)
                                </label>
                                <input type="date" id="due_date" name="due_date" class="form-control form-control-sm" value="{{ old('due_date') }}">
                                <div class="d-flex flex-wrap gap-1 mt-2">
                                    <button type="button" class="btn btn-outline-dark btn-sm py-0 px-2 btn-due-chip" data-days="8">+8 días</button>
                                    <button type="button" class="btn btn-outline-dark btn-sm py-0 px-2 btn-due-chip" data-days="15">+15 días</button>
                                    <button type="button" class="btn btn-outline-dark btn-sm py-0 px-2 btn-due-chip" data-days="30">+30 días</button>
                                    <button type="button" class="btn btn-link btn-sm py-0 px-2 text-secondary text-decoration-none" id="btnClearDueDate">Sin fecha</button>
                                </div>
                            </div>

                            <div class="border-top border-warning-subtle pt-2 mt-2">
                                <label class="form-label small fw-semibold text-dark mb-1">¿Pago o abono inicial hoy?</label>
                                <div class="form-check small">
                                    <input class="form-check-input initial-pay-radio" type="radio" name="initial_payment_mode" id="initModeNone" value="none" checked>
                                    <label class="form-check-label" for="initModeNone">
                                        Sin abono inicial ($0 — Todo a Cuentas por Pagar)
                                    </label>
                                </div>
                                <div class="form-check small mt-1">
                                    <input class="form-check-input initial-pay-radio" type="radio" name="initial_payment_mode" id="initModePartial" value="partial">
                                    <label class="form-check-label" for="initModePartial">
                                        Registrar abono parcial hoy
                                    </label>
                                </div>
                            </div>
                        </div>

                        {{-- Constructor de Medios de Pago (Contado o Crédito con Abono Inicial) --}}
                        <div id="paymentLinesSection" class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-1">
                                <label class="form-label small fw-bold text-dark mb-0">
                                    <i class="bi bi-wallet2 text-primary me-1"></i>Medios de Pago
                                </label>
                                <div class="d-flex gap-1">
                                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 rounded-pill" id="btnCoverFullPurchase">
                                        Cubrir Total
                                    </button>
                                    <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2 rounded-pill" id="btnAddPurchasePayLine">
                                        + Método
                                    </button>
                                </div>
                            </div>

                            <div id="purchasePaymentLinesContainer"></div>

                            @error('payments')
                                <div class="text-danger small mt-1">{{ $message }}</div>
                            @enderror

                            <div class="p-2 rounded-3 border bg-light small mt-2">
                                <div class="d-flex justify-content-between">
                                    <span class="text-muted">Pagado Hoy:</span>
                                    <strong class="font-monospace" id="paymentEnteredDisplay">$0</strong>
                                </div>
                                <div class="d-flex justify-content-between mt-1">
                                    <span class="text-muted">Saldo Pendiente (CxP):</span>
                                    <strong class="font-monospace text-danger" id="paymentBalanceDisplay">$0</strong>
                                </div>
                                <div class="mt-1 fw-semibold text-center" id="paymentStatusMessage"></div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label small fw-semibold text-secondary mb-1">Observaciones (Opcional)</label>
                            <textarea id="notes" name="notes" rows="2" class="form-control form-control-sm" placeholder="Ej. Remisión recibida en bodega, descuento comercial...">{{ old('notes') }}</textarea>
                        </div>

                        <button type="submit" id="btnSubmitPurchase" class="btn btn-primary w-100 py-2 fw-bold rounded-3 shadow-sm">
                            <i class="bi bi-check-circle me-1"></i> Registrar Compra e Ingresar Stock
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>

{{-- Modal Rápido de Nuevo Proveedor --}}
<div class="modal fade" id="quickSupplierModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content rounded-4 border-0 shadow">
            <div class="modal-header border-bottom">
                <h5 class="modal-title fw-bold">
                    <i class="bi bi-truck text-primary me-2"></i>Nuevo Proveedor Rápido
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-4">
                <div id="quickSupplierErrors" class="alert alert-danger small d-none"></div>
                <div class="mb-3">
                    <label for="qs_name" class="form-label small fw-semibold">Razón Social / Nombre <span class="text-danger">*</span></label>
                    <input type="text" id="qs_name" class="form-control" maxlength="255" placeholder="Ej. Distribuidora El Valle S.A.S.">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label for="qs_nit" class="form-label small fw-semibold">NIT / Cédula</label>
                        <input type="text" id="qs_nit" class="form-control" maxlength="40">
                    </div>
                    <div class="col-6">
                        <label for="qs_phone" class="form-label small fw-semibold">Teléfono</label>
                        <input type="text" id="qs_phone" class="form-control" maxlength="40">
                    </div>
                </div>
                <div class="mb-0">
                    <label for="qs_contact" class="form-label small fw-semibold">Persona de Contacto</label>
                    <input type="text" id="qs_contact" class="form-control" maxlength="120">
                </div>
            </div>
            <div class="modal-footer border-top">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" id="btnSaveQuickSupplier" class="btn btn-primary fw-semibold">
                    <i class="bi bi-check-lg me-1"></i> Guardar Proveedor
                </button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const searchUrl = @json(route('api.purchases.products.search'));
    const quickSupplierUrl = @json(route('suppliers.store'));
    const csrfToken = @json(csrf_token());
    const initialCatalog = @json($initialProducts);

    const searchInput = document.getElementById('purchaseProductSearch');
    const resultsBox = document.getElementById('purchaseSearchResults');
    const itemsBody = document.getElementById('purchaseItemsBody');
    const itemsCountBadge = document.getElementById('itemsCountBadge');

    const summarySubtotalEl = document.getElementById('summarySubtotal');
    const summaryIvaEl = document.getElementById('summaryIva');
    const summaryTotalEl = document.getElementById('summaryTotal');

    const payModeCashRadio = document.getElementById('payModeCash');
    const payModeCreditRadio = document.getElementById('payModeCredit');
    const creditOptionsPanel = document.getElementById('creditOptionsPanel');
    const dueDateInput = document.getElementById('due_date');
    const paymentLinesSection = document.getElementById('paymentLinesSection');
    const payLinesContainer = document.getElementById('purchasePaymentLinesContainer');
    const btnAddPayLine = document.getElementById('btnAddPurchasePayLine');
    const btnCoverFull = document.getElementById('btnCoverFullPurchase');
    const paymentEnteredEl = document.getElementById('paymentEnteredDisplay');
    const paymentBalanceEl = document.getElementById('paymentBalanceDisplay');
    const paymentStatusMsgEl = document.getElementById('paymentStatusMessage');
    const btnSubmitPurchase = document.getElementById('btnSubmitPurchase');
    const purchaseForm = document.getElementById('purchaseForm');

    let items = [];
    let paymentLines = [{ method: 'cash', amount: '', reference: '' }];
    let currentGrandTotal = 0;
    let searchTimer = null;

    function round2(n) {
        const num = parseFloat(n);
        if (!Number.isFinite(num)) return 0;
        return Math.round((num + Number.EPSILON) * 100) / 100;
    }

    function fmtCop(val) {
        const num = round2(val);
        return '$' + num.toLocaleString('es-CO', {
            minimumFractionDigits: num % 1 !== 0 ? 2 : 0,
            maximumFractionDigits: 2
        });
    }

    function escHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function selectedCostMode() {
        const checked = document.querySelector('input[name="cost_update_mode"]:checked');
        return checked ? checked.value : 'weighted_average';
    }

    function isCreditSelected() {
        return payModeCreditRadio && payModeCreditRadio.checked;
    }

    function initialPaymentMode() {
        const checked = document.querySelector('input[name="initial_payment_mode"]:checked');
        return checked ? checked.value : 'none';
    }

    function calculateProjectedUnitCost(item) {
        const oldStock = Math.max(0, parseFloat(item.stock || 0));
        const oldUnitCost = Math.max(0, parseFloat(item.cost_per_unit || 0));
        const qty = Math.max(0, parseFloat(item.quantity || 0));
        const newCost = Math.max(0, parseFloat(item.unit_cost || 0));
        const mode = selectedCostMode();

        if (mode === 'last_cost') return newCost;
        if (mode === 'keep_current') return oldUnitCost;
        if (oldStock <= 0) return newCost;
        return (oldStock + qty) > 0
            ? ((oldStock * oldUnitCost) + (qty * newCost)) / (oldStock + qty)
            : newCost;
    }

    function calculateTotalsAndRefreshRows() {
        let subtotal = 0;
        let iva = 0;
        let total = 0;

        items.forEach((item, idx) => {
            const qty = Math.max(0, parseFloat(item.quantity || 0));
            const cost = Math.max(0, parseFloat(item.unit_cost || 0));
            const rate = parseFloat(item.tax_rate || 0);
            const base = round2(qty * cost);
            const tax = round2(base * (rate / 100));
            const lineTotal = round2(base + tax);

            subtotal = round2(subtotal + base);
            iva = round2(iva + tax);
            total = round2(total + lineTotal);

            const lineTotalCell = itemsBody.querySelector(`[data-line-total="${idx}"]`);
            if (lineTotalCell) {
                lineTotalCell.textContent = fmtCop(lineTotal);
            }

            const costPreviewEl = itemsBody.querySelector(`[data-cost-preview="${idx}"]`);
            if (costPreviewEl) {
                const proj = calculateProjectedUnitCost(item);
                costPreviewEl.textContent = `Nuevo costo: ${fmtCop(proj)} / ${item.unit_abbreviation}`;
            }

            const marginEl = itemsBody.querySelector(`[data-margin-preview="${idx}"]`);
            if (marginEl && !item.is_raw_material) {
                const refSale = (item.new_sale_price !== '' && item.new_sale_price !== null)
                    ? parseFloat(item.new_sale_price)
                    : parseFloat(item.sale_price || 0);
                const projCost = calculateProjectedUnitCost(item);
                if (refSale > 0) {
                    const marginPct = ((refSale - projCost) / refSale) * 100;
                    marginEl.textContent = `Margen: ${marginPct.toFixed(1)}% (PVP act: ${fmtCop(item.sale_price)})`;
                } else {
                    marginEl.textContent = `PVP actual: ${fmtCop(item.sale_price)}`;
                }
            }
        });

        currentGrandTotal = total;
        summarySubtotalEl.textContent = fmtCop(subtotal);
        summaryIvaEl.textContent = fmtCop(iva);
        summaryTotalEl.textContent = fmtCop(total);

        // En Contado con 1 sola línea, mantenerla sincronizada con el total automáticamente
        if (!isCreditSelected() && paymentLines.length === 1) {
            paymentLines[0].amount = total > 0 ? total : '';
            const firstPayInput = payLinesContainer.querySelector('.p-pay-amount[data-idx="0"]');
            if (firstPayInput) {
                firstPayInput.value = total > 0 ? total : '';
            }
        }

        updatePaymentStatus();
    }

    function renderItems() {
        itemsCountBadge.textContent = `${items.length} ítem(s)`;

        if (items.length === 0) {
            itemsBody.innerHTML = `
                <tr id="emptyItemsRow">
                    <td colspan="7" class="text-center py-4 text-muted">
                        <i class="bi bi-box-seam fs-3 d-block mb-1 opacity-50"></i>
                        Busca y selecciona arriba los productos o insumos recibidos en esta factura.
                    </td>
                </tr>`;
            calculateTotalsAndRefreshRows();
            return;
        }

        itemsBody.innerHTML = items.map((item, idx) => {
            const safeSalePrice = item.new_sale_price ?? '';
            return `
            <tr data-item-idx="${idx}">
                <td>
                    <input type="hidden" name="items[${idx}][product_id]" value="${item.id}">
                    <div class="fw-bold text-dark">${escHtml(item.name)}</div>
                    <div class="text-muted" style="font-size: 0.76rem;">
                        SKU: <span class="font-monospace">${escHtml(item.sku || '—')}</span> · Stock actual:
                        <strong>${item.stock} ${escHtml(item.unit_abbreviation)}</strong>
                    </div>
                </td>
                <td>
                    <div class="input-group input-group-sm">
                        <input type="number" name="items[${idx}][quantity]" step="0.001" min="0.001"
                               class="form-control font-monospace fw-bold item-qty-input"
                               data-idx="${idx}" value="${item.quantity}" required>
                        <span class="input-group-text">${escHtml(item.unit_abbreviation)}</span>
                    </div>
                </td>
                <td>
                    <input type="number" name="items[${idx}][unit_cost]" step="any" min="0"
                           class="form-control form-control-sm font-monospace fw-bold item-cost-input"
                           data-idx="${idx}" value="${item.unit_cost}" required>
                    <div class="text-primary mt-1" style="font-size: 0.73rem;" data-cost-preview="${idx}"></div>
                </td>
                <td>
                    <select name="items[${idx}][tax_rate]" class="form-select form-select-sm item-tax-select" data-idx="${idx}">
                        <option value="0" ${parseInt(item.tax_rate, 10) === 0 ? 'selected' : ''}>0%</option>
                        <option value="5" ${parseInt(item.tax_rate, 10) === 5 ? 'selected' : ''}>5%</option>
                        <option value="19" ${parseInt(item.tax_rate, 10) === 19 ? 'selected' : ''}>19%</option>
                    </select>
                </td>
                <td>
                    ${item.is_raw_material
                        ? `<span class="badge bg-secondary-subtle text-secondary border">Insumo (Receta)</span>`
                        : `<input type="number" name="items[${idx}][new_sale_price]" step="0.01" min="0.01"
                                  class="form-control form-control-sm font-monospace item-saleprice-input"
                                  data-idx="${idx}" value="${safeSalePrice}" placeholder="Mantener (${fmtCop(item.sale_price)})">
                           <div class="text-muted mt-1" style="font-size: 0.72rem;" data-margin-preview="${idx}"></div>`}
                </td>
                <td class="text-end fw-bold font-monospace" data-line-total="${idx}">$0</td>
                <td class="text-end">
                    <button type="button" class="btn btn-sm btn-link text-danger p-0 btn-remove-item" data-idx="${idx}" title="Quitar ítem">
                        <i class="bi bi-trash"></i>
                    </button>
                </td>
            </tr>`;
        }).join('');

        calculateTotalsAndRefreshRows();
    }

    function addProductToPurchase(prod) {
        const existingIdx = items.findIndex(i => parseInt(i.id, 10) === parseInt(prod.id, 10));
        if (existingIdx !== -1) {
            items[existingIdx].quantity = round2(parseFloat(items[existingIdx].quantity || 0) + 1);
            renderItems();
            return;
        }

        const defaultUnitCost = parseFloat(prod.cost_per_unit || prod.cost_price || 0);
        items.push({
            id: prod.id,
            name: prod.name,
            sku: prod.sku,
            is_raw_material: !!prod.is_raw_material,
            unit_abbreviation: prod.unit_abbreviation || 'und.',
            stock: parseFloat(prod.stock || 0),
            cost_per_unit: defaultUnitCost,
            sale_price: parseFloat(prod.sale_price || 0),
            quantity: 1,
            unit_cost: defaultUnitCost,
            tax_rate: parseInt(prod.effective_tax_rate ?? prod.tax_rate ?? 0, 10),
            new_sale_price: ''
        });
        renderItems();
    }

    function renderSearchDropdown(list) {
        if (!list || list.length === 0) {
            resultsBox.innerHTML = `<div class="list-group-item text-muted small">Sin coincidencias comprables.</div>`;
            resultsBox.classList.remove('d-none');
            return;
        }

        resultsBox.innerHTML = list.map((p, i) => `
            <button type="button" class="list-group-item list-group-item-action py-2 pick-product-btn" data-result-idx="${i}">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <strong class="small">${escHtml(p.name)}</strong>
                        <span class="badge bg-light text-dark border font-monospace ms-1">${escHtml(p.sku || 'S/N')}</span>
                        ${p.is_raw_material ? '<span class="badge bg-info-subtle text-info-emphasis ms-1">Insumo</span>' : ''}
                    </div>
                    <div class="text-end small">
                        <span class="text-muted">Stock: <strong>${p.stock} ${escHtml(p.unit_abbreviation)}</strong></span>
                        <span class="ms-2 text-primary font-monospace">Costo: ${fmtCop(p.cost_per_unit || p.cost_price)}</span>
                    </div>
                </div>
            </button>`).join('');
        resultsBox._results = list;
        resultsBox.classList.remove('d-none');
    }

    async function performSearch(term) {
        if (!term) {
            renderSearchDropdown(initialCatalog);
            return;
        }
        try {
            const resp = await fetch(`${searchUrl}?q=${encodeURIComponent(term)}`, {
                headers: { 'Accept': 'application/json' }
            });
            if (!resp.ok) return;
            const data = await resp.json();
            renderSearchDropdown(data);
        } catch (err) {
            // Ignorar errores transitorios de red
        }
    }

    searchInput.addEventListener('focus', function () {
        performSearch(searchInput.value.trim());
    });

    searchInput.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            performSearch(searchInput.value.trim());
        }, 180);
    });

    searchInput.addEventListener('keydown', async function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            const q = searchInput.value.trim();
            if (!q) return;
            const resp = await fetch(`${searchUrl}?q=${encodeURIComponent(q)}`, { headers: { 'Accept': 'application/json' } });
            if (!resp.ok) return;
            const data = await resp.json();
            if (data.length === 1 || (data.length > 0 && String(data[0].sku || '').toLowerCase() === q.toLowerCase())) {
                addProductToPurchase(data[0]);
                searchInput.value = '';
                resultsBox.classList.add('d-none');
            } else {
                renderSearchDropdown(data);
            }
        }
    });

    resultsBox.addEventListener('click', function (e) {
        const btn = e.target.closest('.pick-product-btn');
        if (!btn) return;
        const idx = parseInt(btn.dataset.resultIdx, 10);
        const prod = resultsBox._results?.[idx];
        if (prod) {
            addProductToPurchase(prod);
            searchInput.value = '';
            resultsBox.classList.add('d-none');
        }
    });

    document.addEventListener('click', function (e) {
        if (!searchInput.contains(e.target) && !resultsBox.contains(e.target)) {
            resultsBox.classList.add('d-none');
        }
    });

    itemsBody.addEventListener('input', function (e) {
        const idx = parseInt(e.target.dataset.idx, 10);
        if (!Number.isInteger(idx) || !items[idx]) return;

        if (e.target.classList.contains('item-qty-input')) {
            items[idx].quantity = e.target.value;
        } else if (e.target.classList.contains('item-cost-input')) {
            items[idx].unit_cost = e.target.value;
        } else if (e.target.classList.contains('item-saleprice-input')) {
            items[idx].new_sale_price = e.target.value;
        }
        calculateTotalsAndRefreshRows();
    });

    itemsBody.addEventListener('change', function (e) {
        const idx = parseInt(e.target.dataset.idx, 10);
        if (!Number.isInteger(idx) || !items[idx]) return;
        if (e.target.classList.contains('item-tax-select')) {
            items[idx].tax_rate = e.target.value;
            calculateTotalsAndRefreshRows();
        }
    });

    itemsBody.addEventListener('click', function (e) {
        const btn = e.target.closest('.btn-remove-item');
        if (!btn) return;
        const idx = parseInt(btn.dataset.idx, 10);
        items.splice(idx, 1);
        renderItems();
    });

    document.querySelectorAll('.cost-mode-radio').forEach(r => {
        r.addEventListener('change', calculateTotalsAndRefreshRows);
    });

    // === Gestión de Pagos (Contado / Crédito + Multi-método) ===
    function updatePaymentStatus() {
        const isCredit = isCreditSelected();
        const showLines = !isCredit || initialPaymentMode() === 'partial';

        let entered = 0;
        if (showLines) {
            entered = round2(paymentLines.reduce((sum, l) => sum + round2(l.amount), 0));
        }

        const balance = Math.max(0, round2(currentGrandTotal - entered));
        paymentEnteredEl.textContent = fmtCop(entered);
        paymentBalanceEl.textContent = fmtCop(balance);

        if (items.length === 0 || currentGrandTotal <= 0) {
            paymentStatusMsgEl.className = 'mt-1 fw-semibold text-center text-muted';
            paymentStatusMsgEl.textContent = 'Agrega productos válidos para liquidar';
            btnSubmitPurchase.disabled = true;
            return;
        }

        if (!isCredit) {
            const hasPositiveAll = paymentLines.length > 0 && paymentLines.every(l => round2(l.amount) > 0);
            const diff = round2(currentGrandTotal - entered);
            if (Math.abs(diff) <= 0.01 && hasPositiveAll) {
                paymentStatusMsgEl.className = 'mt-1 fw-semibold text-center text-success';
                paymentStatusMsgEl.textContent = `Pago de contado cubierto (${fmtCop(currentGrandTotal)})`;
                btnSubmitPurchase.disabled = false;
            } else if (diff > 0.01) {
                paymentStatusMsgEl.className = 'mt-1 fw-semibold text-center text-warning-emphasis';
                paymentStatusMsgEl.textContent = `Faltan ${fmtCop(diff)} para cubrir el contado`;
                btnSubmitPurchase.disabled = true;
            } else {
                paymentStatusMsgEl.className = 'mt-1 fw-semibold text-center text-danger';
                paymentStatusMsgEl.textContent = `Sobrepasa el total en ${fmtCop(Math.abs(diff))}`;
                btnSubmitPurchase.disabled = true;
            }
        } else if (initialPaymentMode() === 'none') {
            paymentStatusMsgEl.className = 'mt-1 fw-semibold text-center text-warning-emphasis';
            paymentStatusMsgEl.textContent = `Se cargarán ${fmtCop(currentGrandTotal)} completos a CxP`;
            btnSubmitPurchase.disabled = false;
        } else {
            const hasPositiveAll = paymentLines.length > 0 && paymentLines.every(l => round2(l.amount) > 0);
            if (!hasPositiveAll || entered <= 0) {
                paymentStatusMsgEl.className = 'mt-1 fw-semibold text-center text-danger';
                paymentStatusMsgEl.textContent = 'Ingresa un abono inicial mayor a $0';
                btnSubmitPurchase.disabled = true;
            } else if ((entered - currentGrandTotal) > 0.01) {
                paymentStatusMsgEl.className = 'mt-1 fw-semibold text-center text-danger';
                paymentStatusMsgEl.textContent = 'El abono inicial supera el total de la factura';
                btnSubmitPurchase.disabled = true;
            } else {
                paymentStatusMsgEl.className = 'mt-1 fw-semibold text-center text-success';
                paymentStatusMsgEl.textContent = `Abono ${fmtCop(entered)} · Saldo CxP ${fmtCop(balance)}`;
                btnSubmitPurchase.disabled = false;
            }
        }
    }

    function renderPaymentLines() {
        const isCredit = isCreditSelected();
        const showLines = !isCredit || initialPaymentMode() === 'partial';

        creditOptionsPanel.classList.toggle('d-none', !isCredit);
        paymentLinesSection.classList.toggle('d-none', !showLines);

        if (!showLines) {
            payLinesContainer.innerHTML = '';
            updatePaymentStatus();
            return;
        }

        if (paymentLines.length === 0) {
            paymentLines = [{ method: 'cash', amount: isCredit ? '' : (currentGrandTotal || ''), reference: '' }];
        }

        const hasCash = paymentLines.some(l => l.method === 'cash');
        payLinesContainer.innerHTML = paymentLines.map((l, idx) => {
            const isCash = l.method === 'cash';
            const cashDisabled = (!isCash && hasCash) ? 'disabled' : '';
            const safeAmount = (l.amount === '' || l.amount === null || l.amount === undefined) ? '' : l.amount;
            const safeRef = escHtml(l.reference ?? '');

            return `
            <div class="card border shadow-none rounded-3 p-2 mb-2 bg-white">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="badge bg-light text-secondary border">Pago #${idx + 1}</span>
                    ${paymentLines.length > 1
                        ? `<button type="button" class="btn btn-sm btn-link text-danger p-0 text-decoration-none btn-remove-p-pay" data-idx="${idx}">Quitar</button>`
                        : ''}
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <select name="payments[${idx}][method]" class="form-select form-select-sm p-pay-method" data-idx="${idx}" required>
                            <option value="cash" ${l.method === 'cash' ? 'selected' : ''} ${cashDisabled}>Efectivo</option>
                            <option value="transfer" ${l.method === 'transfer' ? 'selected' : ''}>Transferencia / Nequi</option>
                            <option value="card" ${l.method === 'card' ? 'selected' : ''}>Tarjeta</option>
                            <option value="other" ${l.method === 'other' ? 'selected' : ''}>Otro</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <input type="number" name="payments[${idx}][amount]" step="0.01" min="0.01"
                               class="form-control form-control-sm font-monospace fw-bold p-pay-amount"
                               data-idx="${idx}" value="${safeAmount}" placeholder="Monto" required>
                    </div>
                    ${!isCash ? `
                    <div class="col-12">
                        <input type="text" name="payments[${idx}][reference]" maxlength="60"
                               class="form-control form-control-sm p-pay-ref" data-idx="${idx}"
                               value="${safeRef}" placeholder="N° comprobante / banco / Nequi (Opcional)">
                    </div>` : ''}
                </div>
            </div>`;
        }).join('');

        btnAddPayLine.disabled = paymentLines.length >= 5;
        updatePaymentStatus();
    }

    payLinesContainer.addEventListener('change', function (e) {
        if (!e.target.classList.contains('p-pay-method')) return;
        const idx = parseInt(e.target.dataset.idx, 10);
        paymentLines[idx].method = e.target.value;
        if (e.target.value === 'cash') paymentLines[idx].reference = '';
        renderPaymentLines();
    });

    payLinesContainer.addEventListener('input', function (e) {
        const idx = parseInt(e.target.dataset.idx, 10);
        if (e.target.classList.contains('p-pay-amount')) {
            paymentLines[idx].amount = e.target.value;
            updatePaymentStatus();
        } else if (e.target.classList.contains('p-pay-ref')) {
            paymentLines[idx].reference = e.target.value;
        }
    });

    payLinesContainer.addEventListener('click', function (e) {
        const btn = e.target.closest('.btn-remove-p-pay');
        if (!btn || paymentLines.length <= 1) return;
        paymentLines.splice(parseInt(btn.dataset.idx, 10), 1);
        renderPaymentLines();
    });

    btnAddPayLine.addEventListener('click', function () {
        if (paymentLines.length >= 5) return;
        const entered = round2(paymentLines.reduce((sum, l) => sum + round2(l.amount), 0));
        const remaining = Math.max(0, round2(currentGrandTotal - entered));
        const hasCash = paymentLines.some(l => l.method === 'cash');
        paymentLines.push({
            method: hasCash ? 'transfer' : 'cash',
            amount: (!isCreditSelected() && remaining > 0) ? remaining : '',
            reference: ''
        });
        renderPaymentLines();
    });

    btnCoverFull.addEventListener('click', function () {
        if (currentGrandTotal <= 0) return;
        paymentLines = [{ method: paymentLines[0]?.method || 'cash', amount: currentGrandTotal, reference: paymentLines[0]?.reference || '' }];
        renderPaymentLines();
    });

    [payModeCashRadio, payModeCreditRadio].forEach(r => {
        r.addEventListener('change', function () {
            if (!isCreditSelected() && paymentLines.length === 1) {
                paymentLines[0].amount = currentGrandTotal > 0 ? currentGrandTotal : '';
            }
            renderPaymentLines();
        });
    });

    document.querySelectorAll('.initial-pay-radio').forEach(r => {
        r.addEventListener('change', renderPaymentLines);
    });

    document.querySelectorAll('.btn-due-chip').forEach(btn => {
        btn.addEventListener('click', function () {
            const days = parseInt(btn.dataset.days, 10);
            const now = new Date();
            now.setDate(now.getDate() + days);
            const yyyy = now.getFullYear();
            const mm = String(now.getMonth() + 1).padStart(2, '0');
            const dd = String(now.getDate()).padStart(2, '0');
            dueDateInput.value = `${yyyy}-${mm}-${dd}`;
        });
    });

    document.getElementById('btnClearDueDate').addEventListener('click', function () {
        dueDateInput.value = '';
    });

    purchaseForm.addEventListener('submit', function () {
        if (btnSubmitPurchase.disabled) return;
        btnSubmitPurchase.disabled = true;
        btnSubmitPurchase.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Registrando compra...';
    });

    // === Modal Proveedor Rápido ===
    const quickModalEl = document.getElementById('quickSupplierModal');
    const btnSaveQuickSup = document.getElementById('btnSaveQuickSupplier');
    const qsErrorsBox = document.getElementById('quickSupplierErrors');
    const supplierSelect = document.getElementById('supplier_id');

    btnSaveQuickSup.addEventListener('click', async function () {
        qsErrorsBox.classList.add('d-none');
        const nameVal = document.getElementById('qs_name').value.trim();
        if (!nameVal) {
            qsErrorsBox.textContent = 'El nombre o razón social del proveedor es obligatorio.';
            qsErrorsBox.classList.remove('d-none');
            return;
        }

        btnSaveQuickSup.disabled = true;
        try {
            const resp = await fetch(quickSupplierUrl, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({
                    name: nameVal,
                    identification_number: document.getElementById('qs_nit').value.trim() || null,
                    phone: document.getElementById('qs_phone').value.trim() || null,
                    contact_name: document.getElementById('qs_contact').value.trim() || null,
                    is_active: 1
                })
            });

            const json = await resp.json();
            if (!resp.ok) {
                qsErrorsBox.textContent = json.message || 'No se pudo registrar el proveedor.';
                qsErrorsBox.classList.remove('d-none');
                return;
            }

            if (json.supplier) {
                const opt = document.createElement('option');
                opt.value = json.supplier.id;
                opt.textContent = json.supplier.name + (json.supplier.identification_number ? ` (${json.supplier.identification_number})` : '');
                opt.selected = true;
                supplierSelect.appendChild(opt);
                supplierSelect.value = json.supplier.id;
            }

            document.getElementById('qs_name').value = '';
            document.getElementById('qs_nit').value = '';
            document.getElementById('qs_phone').value = '';
            document.getElementById('qs_contact').value = '';
            const modalInstance = bootstrap.Modal.getInstance(quickModalEl);
            if (modalInstance) modalInstance.hide();
        } catch (err) {
            qsErrorsBox.textContent = 'Error de conexión al guardar el proveedor.';
            qsErrorsBox.classList.remove('d-none');
        } finally {
            btnSaveQuickSup.disabled = false;
        }
    });

    renderItems();
    renderPaymentLines();
});
</script>
@endsection

@extends('layouts.app')

@section('title', 'Devolución / Cambio — ' . $sale->invoice_number)

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h3 class="fw-bold mb-1"><i class="bi bi-arrow-return-left text-primary me-2"></i>Devolución / Cambio de Mercancía</h3>
        <p class="text-muted small mb-0">
            Factura origen: <strong class="font-monospace text-primary">{{ $sale->invoice_number }}</strong>
            · Cliente: <strong>{{ $sale->display_customer_name }}</strong>
            @if ($sale->is_credit && (float) ($sale->balance ?? 0) > 0)
                · <span class="text-danger fw-semibold">Saldo Cartera: ${{ number_format($sale->balance, 0, ',', '.') }}</span>
            @endif
        </p>
    </div>
    <a href="{{ route('sales.show', $sale) }}" class="btn btn-outline-secondary rounded-pill px-3">
        <i class="bi bi-arrow-left me-1"></i> Volver a la Factura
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

<form method="POST" action="{{ route('sales.returns.store', $sale) }}" id="saleReturnForm">
    @csrf
    <div class="row g-4">
        <div class="col-lg-8">
            {{-- Modalidad y motivo --}}
            <div class="card card-custom p-4 mb-4">
                <div class="row g-3 align-items-end">
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold text-muted d-block">Modalidad</label>
                        <input type="hidden" name="type" id="return_type_input" value="{{ old('type', 'return') }}">
                        <div class="btn-group w-100">
                            <button type="button" class="btn btn-sm py-2 fw-semibold {{ old('type', 'return') === 'return' ? 'btn-primary' : 'btn-outline-primary' }}" id="btnTypeReturn">
                                <i class="bi bi-arrow-return-left me-1"></i> Devolución (Nota Crédito)
                            </button>
                            <button type="button" class="btn btn-sm py-2 fw-semibold {{ old('type') === 'exchange' ? 'btn-info text-white' : 'btn-outline-info' }}" id="btnTypeExchange">
                                <i class="bi bi-arrow-left-right me-1"></i> Cambio de Producto
                            </button>
                        </div>
                    </div>
                    <div class="col-md-7">
                        <label for="return_reason" class="form-label small fw-semibold text-muted">Motivo <span class="text-danger">*</span></label>
                        <input type="text" id="return_reason" name="reason" class="form-control" required
                               placeholder="Ej: Talla incorrecta, defecto de fábrica, cambio por preferencia..."
                               value="{{ old('reason') }}">
                    </div>
                </div>
            </div>

            {{-- Productos de la factura original --}}
            <div class="card card-custom p-4 mb-4">
                <h5 class="fw-bold mb-3 border-bottom pb-2">1. Productos de la Factura a Devolver</h5>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead class="table-light small text-uppercase text-muted">
                            <tr>
                                <th>Producto</th>
                                <th class="text-center">Comprado</th>
                                <th class="text-center">Devuelto</th>
                                <th class="text-center">Disponible</th>
                                <th class="text-center" style="width: 130px;">Cant. Devolver</th>
                                <th class="text-center">Reintegrar Stock</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($returnableJson as $idx => $rItem)
                                <tr>
                                    <td>
                                        <span class="fw-semibold">{{ $rItem['name'] }}</span>
                                        <small class="text-muted d-block font-monospace">{{ $rItem['sku'] }} · Vlr neto/u: ${{ number_format($rItem['net_unit_value'], 0, ',', '.') }}</small>
                                        <input type="hidden" name="items[{{ $idx }}][sale_detail_id]" value="{{ $rItem['sale_detail_id'] }}">
                                    </td>
                                    <td class="text-center font-monospace">{{ $rItem['original_qty'] }}</td>
                                    <td class="text-center font-monospace text-muted">{{ $rItem['returned_qty'] }}</td>
                                    <td class="text-center">
                                        <span class="badge bg-light text-dark border font-monospace">{{ $rItem['remaining_qty'] }}</span>
                                    </td>
                                    <td class="text-center">
                                        <input type="number"
                                               name="items[{{ $idx }}][quantity]"
                                               class="form-control form-control-sm text-center font-monospace fw-bold return-qty-input"
                                               min="0"
                                               max="{{ $rItem['remaining_qty'] }}"
                                               step="1"
                                               data-unit-value="{{ $rItem['net_unit_value'] }}"
                                               value="{{ old("items.{$idx}.quantity", 0) }}"
                                               {{ $rItem['remaining_qty'] <= 0 ? 'disabled' : '' }}>
                                    </td>
                                    <td class="text-center">
                                        <div class="form-check form-switch d-inline-block">
                                            <input class="form-check-input" type="checkbox" name="items[{{ $idx }}][restock_inventory]" value="1" checked {{ $rItem['remaining_qty'] <= 0 ? 'disabled' : '' }}>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Sección de Cambio: Productos Nuevos --}}
            <div class="card card-custom p-4 {{ old('type') === 'exchange' ? '' : 'd-none' }}" id="exchangeSectionCard">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 border-bottom pb-2">
                    <h5 class="fw-bold mb-0 text-info-emphasis">2. Productos Nuevos Entregados al Cliente</h5>
                    <select id="exchangeAddProductSelect" class="form-select form-select-sm" style="max-width: 320px;">
                        <option value="">+ Agregar producto de reemplazo...</option>
                        @foreach ($catalogProducts as $cProd)
                            @if ($cProd['stock'] > 0)
                                <option value="{{ $cProd['id'] }}">{{ $cProd['name'] }} — ${{ number_format($cProd['sale_price'], 0, ',', '.') }} ({{ $cProd['stock'] }} disp.)</option>
                            @endif
                        @endforeach
                    </select>
                </div>

                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead class="table-light small text-uppercase text-muted">
                            <tr>
                                <th>Producto Nuevo</th>
                                <th class="text-center">Stock</th>
                                <th class="text-center" style="width: 130px;">Cantidad</th>
                                <th class="text-end">P. Unitario</th>
                                <th class="text-end">Subtotal</th>
                                <th class="text-center" style="width: 50px;"></th>
                            </tr>
                        </thead>
                        <tbody id="exchangeItemsBody">
                            <tr id="exchangeEmptyRow">
                                <td colspan="6" class="text-center text-muted py-3 small">Agrega el producto nuevo que se lleva el cliente.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Resumen de liquidación --}}
        <div class="col-lg-4">
            <div class="card card-custom p-4">
                <h5 class="fw-bold mb-3 border-bottom pb-2"><i class="bi bi-calculator me-2 text-primary"></i>Liquidación</h5>

                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted small">Valor Devuelto</span>
                    <span class="fw-bold font-monospace text-danger" id="dispReturnedTotal">$0</span>
                </div>
                <div class="d-flex justify-content-between mb-2 d-none" id="dispExchangeRow">
                    <span class="text-muted small">Valor Cambio Entregado</span>
                    <span class="fw-bold font-monospace text-info" id="dispExchangeTotal">$0</span>
                </div>

                @if ($sale->is_credit && (float) ($sale->balance ?? 0) > 0)
                    <div class="d-flex justify-content-between mb-2 text-primary small">
                        <span>Cruce contra Saldo Cartera</span>
                        <span class="fw-bold font-monospace" id="dispCreditOffset">$0</span>
                    </div>
                @endif

                <hr>

                <div class="p-3 rounded-3 bg-light mb-3 text-center" id="settlementBanner">
                    <span class="small text-muted d-block" id="settlementLabel">Resultado Neto</span>
                    <strong class="fs-4 font-monospace" id="settlementAmount">$0</strong>
                </div>

                <div id="refundMethodGroup" class="mb-3 d-none">
                    <label for="refund_method" class="form-label small fw-semibold text-muted">Método de Reembolso al Cliente</label>
                    <select id="refund_method" name="refund_method" class="form-select form-select-sm">
                        <option value="cash">Efectivo (Sale de Caja Menor)</option>
                        <option value="transfer">Transferencia / Nequi / Daviplata</option>
                        <option value="card">Reverso Tarjeta</option>
                        <option value="other">Otro</option>
                    </select>
                </div>

                <div id="additionalPaymentGroup" class="mb-3 d-none">
                    <label for="additional_payment_method" class="form-label small fw-semibold text-muted">Método de Pago Excedente</label>
                    <select id="additional_payment_method" name="additional_payment_method" class="form-select form-select-sm mb-2">
                        <option value="cash">Efectivo</option>
                        <option value="transfer">Transferencia / Nequi / Daviplata</option>
                        <option value="card">Tarjeta</option>
                        <option value="other">Otro</option>
                    </select>
                    <div id="additionalCashBox">
                        <label for="additional_cash_received" class="form-label small text-muted mb-1">Efectivo Recibido</label>
                        <input type="number" id="additional_cash_received" name="additional_cash_received" class="form-control form-control-sm font-monospace" min="0" step="100">
                    </div>
                </div>

                <div class="mb-3">
                    <label for="return_notes" class="form-label small text-muted mb-1">Observaciones (Opcional)</label>
                    <textarea id="return_notes" name="notes" rows="2" class="form-control form-control-sm">{{ old('notes') }}</textarea>
                </div>

                <button type="submit" class="btn btn-primary rounded-pill w-100 fw-bold py-2" id="btnSubmitReturn" style="min-height: 44px;">
                    <i class="bi bi-check-circle me-1"></i> Emitir Nota Crédito
                </button>
            </div>
        </div>
    </div>
</form>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const saleBalance = @json($sale->is_credit ? (float) ($sale->balance ?? 0) : 0.0);
    const catalog = @json($catalogProducts ?? []);
    const typeInput = document.getElementById('return_type_input');
    const btnReturn = document.getElementById('btnTypeReturn');
    const btnExchange = document.getElementById('btnTypeExchange');
    const exchangeCard = document.getElementById('exchangeSectionCard');
    const exSelect = document.getElementById('exchangeAddProductSelect');
    const exBody = document.getElementById('exchangeItemsBody');
    const exEmpty = document.getElementById('exchangeEmptyRow');
    const qtyInputs = Array.from(document.querySelectorAll('.return-qty-input'));

    let exchangeRows = [];

    function esc(s) { return String(s || '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m])); }
    function fmtCop(n) {
        const v = Math.round((parseFloat(n) || 0) * 100) / 100;
        const c = Math.abs(v - Math.round(v)) > 0.001;
        return v.toLocaleString('es-CO', { minimumFractionDigits: c ? 2 : 0, maximumFractionDigits: c ? 2 : 0 });
    }

    function recalc() {
        let returnedTotal = 0;
        qtyInputs.forEach(inp => {
            const q = Math.max(0, parseFloat(inp.value) || 0);
            const u = parseFloat(inp.dataset.unitValue) || 0;
            returnedTotal += q * u;
        });
        returnedTotal = Math.round(returnedTotal * 100) / 100;

        const isEx = typeInput.value === 'exchange';
        let exchangeTotal = 0;
        if (isEx) {
            exchangeRows.forEach(r => { exchangeTotal += r.quantity * r.sale_price; });
            exchangeTotal = Math.round(exchangeTotal * 100) / 100;
        }

        document.getElementById('dispReturnedTotal').textContent = '$' + fmtCop(returnedTotal);
        document.getElementById('dispExchangeRow').classList.toggle('d-none', !isEx);
        document.getElementById('dispExchangeTotal').textContent = '$' + fmtCop(exchangeTotal);

        const diff = Math.round((exchangeTotal - returnedTotal) * 100) / 100;
        const refundGroup = document.getElementById('refundMethodGroup');
        const addGroup = document.getElementById('additionalPaymentGroup');
        const creditOffsetEl = document.getElementById('dispCreditOffset');
        const sLabel = document.getElementById('settlementLabel');
        const sAmt = document.getElementById('settlementAmount');

        refundGroup.classList.add('d-none');
        addGroup.classList.add('d-none');
        if (creditOffsetEl) creditOffsetEl.textContent = '$0';

        if (returnedTotal <= 0) {
            sLabel.textContent = 'Selecciona cantidades a devolver';
            sAmt.textContent = '$0';
            sAmt.className = 'fs-4 font-monospace text-muted';
            return;
        }

        if (diff < 0) {
            const fav = Math.abs(diff);
            const offset = saleBalance > 0 ? Math.min(saleBalance, fav) : 0;
            const refund = Math.max(0, Math.round((fav - offset) * 100) / 100);
            if (creditOffsetEl) creditOffsetEl.textContent = '$' + fmtCop(offset);
            if (refund > 0) {
                refundGroup.classList.remove('d-none');
                sLabel.textContent = 'A Reembolsar al Cliente';
                sAmt.textContent = '$' + fmtCop(refund);
                sAmt.className = 'fs-4 font-monospace text-danger';
            } else {
                sLabel.textContent = 'Abonado a Saldo de Cartera';
                sAmt.textContent = '$' + fmtCop(offset);
                sAmt.className = 'fs-4 font-monospace text-primary';
            }
        } else if (diff > 0) {
            addGroup.classList.remove('d-none');
            sLabel.textContent = 'Excedente a Pagar por el Cliente';
            sAmt.textContent = '$' + fmtCop(diff);
            sAmt.className = 'fs-4 font-monospace text-success';
        } else {
            sLabel.textContent = 'Cambio Mano a Mano (Saldo $0)';
            sAmt.textContent = '$0';
            sAmt.className = 'fs-4 font-monospace text-dark';
        }
    }

    function renderExchange() {
        exBody.innerHTML = '';
        if (exchangeRows.length === 0) {
            exBody.appendChild(exEmpty);
            recalc();
            return;
        }
        exchangeRows.forEach((row, idx) => {
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td>
                    <span class="fw-semibold">${esc(row.name)}</span>
                    <small class="text-muted d-block font-monospace">${esc(row.sku)}</small>
                    <input type="hidden" name="exchange_items[${idx}][product_id]" value="${row.id}">
                </td>
                <td class="text-center font-monospace">${row.stock}</td>
                <td class="text-center">
                    <input type="number" name="exchange_items[${idx}][quantity]" value="${row.quantity}" min="1" max="${row.stock}"
                           class="form-control form-control-sm text-center font-monospace ex-qty" data-idx="${idx}">
                </td>
                <td class="text-end font-monospace">$${fmtCop(row.sale_price)}</td>
                <td class="text-end font-monospace fw-semibold">$${fmtCop(row.quantity * row.sale_price)}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-outline-danger rounded-circle ex-rem" data-idx="${idx}"><i class="bi bi-trash3"></i></button>
                </td>
            `;
            exBody.appendChild(tr);
        });
        exBody.querySelectorAll('.ex-qty').forEach(inp => inp.addEventListener('change', function () {
            const i = parseInt(this.dataset.idx, 10);
            exchangeRows[i].quantity = Math.max(1, Math.min(exchangeRows[i].stock, parseInt(this.value, 10) || 1));
            renderExchange();
        }));
        exBody.querySelectorAll('.ex-rem').forEach(b => b.addEventListener('click', function () {
            exchangeRows.splice(parseInt(this.dataset.idx, 10), 1);
            renderExchange();
        }));
        recalc();
    }

    btnReturn.addEventListener('click', () => {
        typeInput.value = 'return';
        btnReturn.className = 'btn btn-sm py-2 fw-semibold btn-primary';
        btnExchange.className = 'btn btn-sm py-2 fw-semibold btn-outline-info';
        exchangeCard.classList.add('d-none');
        recalc();
    });

    btnExchange.addEventListener('click', () => {
        typeInput.value = 'exchange';
        btnReturn.className = 'btn btn-sm py-2 fw-semibold btn-outline-primary';
        btnExchange.className = 'btn btn-sm py-2 fw-semibold btn-info text-white';
        exchangeCard.classList.remove('d-none');
        recalc();
    });

    if (exSelect) {
        exSelect.addEventListener('change', function () {
            const id = parseInt(this.value, 10);
            if (!id) return;
            const prod = catalog.find(p => p.id === id);
            if (prod) {
                const ex = exchangeRows.find(r => r.id === id);
                if (ex) { ex.quantity = Math.min(prod.stock, ex.quantity + 1); }
                else { exchangeRows.push({ ...prod, quantity: 1 }); }
                renderExchange();
            }
            this.selectedIndex = 0;
        });
    }

    qtyInputs.forEach(inp => inp.addEventListener('input', recalc));
    recalc();
});
</script>
@endsection

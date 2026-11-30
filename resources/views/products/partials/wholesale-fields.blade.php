@php
    $rawWholesale = old('wholesale_price', $product?->wholesale_price);
    $formattedWholesale = ($rawWholesale !== null && $rawWholesale !== '')
        ? (is_numeric($rawWholesale) ? number_format((float) $rawWholesale, 0, ',', '.') : $rawWholesale)
        : '';

    $rawMinQty = old('wholesale_min_qty', $product?->wholesale_min_qty);
    $formattedMinQty = '';
    if ($rawMinQty !== null && $rawMinQty !== '') {
        if (is_numeric($rawMinQty)) {
            $numMin = (float) $rawMinQty;
            $formattedMinQty = fmod($numMin, 1.0) == 0.0
                ? (string) (int) $numMin
                : rtrim(rtrim(number_format($numMin, 3, '.', ''), '0'), '.');
        } else {
            $formattedMinQty = (string) $rawMinQty;
        }
    }
@endphp

<div class="bg-light bg-opacity-75 border rounded-3 p-3 mb-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
        <span class="small fw-bold" style="color: #1B2A49;">
            <i class="bi bi-tags me-1 text-primary"></i>Tarifa al por Mayor <span class="text-muted fw-normal">(Opcional)</span>
        </span>
        <span id="wholesale_margin_badge" class="badge bg-white text-secondary border fw-normal">Sin tarifa mayorista</span>
    </div>

    <div class="row g-3 align-items-start">
        <div class="col-md-6">
            <label for="wholesale_price_retail" class="form-label small fw-semibold text-secondary">Precio al por Mayor (COP)</label>
            <div class="input-group">
                <span class="input-group-text">$</span>
                <input type="text"
                       inputmode="numeric"
                       data-cop-money="true"
                       class="form-control @error('wholesale_price') is-invalid @enderror"
                       id="wholesale_price_retail"
                       name="wholesale_price"
                       value="{{ $formattedWholesale }}"
                       placeholder="Ej. 38.000 (Opcional)">
            </div>
            @error('wholesale_price')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
            <small id="wholesale_price_feedback" class="text-muted d-block mt-1" style="font-size: 0.74rem;">
                Debe ser menor o igual al precio al detal.
            </small>
        </div>

        <div class="col-md-6">
            <label for="wholesale_min_qty" class="form-label small fw-semibold text-secondary">
                Cant. Mínima Sugerida <span class="text-muted">(Opcional)</span>
            </label>
            <div class="input-group">
                <input type="number"
                       min="2"
                       step="any"
                       class="form-control @error('wholesale_min_qty') is-invalid @enderror"
                       id="wholesale_min_qty"
                       name="wholesale_min_qty"
                       value="{{ $formattedMinQty }}"
                       placeholder="Ej. 6 o 12">
                <span class="input-group-text small text-muted">und</span>
            </div>
            @error('wholesale_min_qty')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
            <small class="text-muted d-block mt-1" style="font-size: 0.74rem;">
                Al alcanzar esta cantidad en caja, se aplica tarifa mayorista automáticamente; siempre podrás cambiarla manualmente.
            </small>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const costInput = document.getElementById('cost_price_retail');
    const saleInput = document.getElementById('sale_price_retail');
    const wholesaleInput = document.getElementById('wholesale_price_retail');
    const badgeEl = document.getElementById('wholesale_margin_badge');
    const feedbackEl = document.getElementById('wholesale_price_feedback');

    if (!wholesaleInput || !badgeEl || !feedbackEl) return;

    function parseCopValue(raw) {
        if (raw === null || raw === undefined) return 0;
        let s = String(raw).replace(/[$ ]/g, '').trim();
        if (!s) return 0;
        if (/^\d+(\.\d{1,2})$/.test(s) && !/\.\d{3}/.test(s)) {
            return parseFloat(s) || 0;
        }
        if (/^\d+(,\d{1,2})$/.test(s)) {
            return parseFloat(s.replace(',', '.')) || 0;
        }
        s = s.replace(/\./g, '').replace(',', '.');
        s = s.replace(/[^0-9.]/g, '');
        return parseFloat(s) || 0;
    }

    function fmtCop(num) {
        return Math.round(num).toLocaleString('es-CO');
    }

    function updateWholesalePreview() {
        const cost = parseCopValue(costInput ? costInput.value : 0);
        const retail = parseCopValue(saleInput ? saleInput.value : 0);
        const wholesale = parseCopValue(wholesaleInput.value);

        if (wholesale <= 0) {
            badgeEl.className = 'badge bg-white text-secondary border fw-normal';
            badgeEl.textContent = 'Sin tarifa mayorista';
            feedbackEl.className = 'text-muted d-block mt-1';
            feedbackEl.textContent = 'Debe ser menor o igual al precio al detal.';
            return;
        }

        const margin = wholesale - cost;
        const marginPct = wholesale > 0 ? ((margin / wholesale) * 100) : 0;

        if (retail > 0 && wholesale > retail) {
            badgeEl.className = 'badge bg-danger-subtle text-danger border border-danger-subtle fw-semibold';
            badgeEl.textContent = 'Supera precio al detal';
            feedbackEl.className = 'text-danger fw-semibold d-block mt-1';
            feedbackEl.textContent = 'El precio al por mayor no puede ser superior al precio de venta al detal.';
            return;
        }

        if (cost > 0 && wholesale < cost) {
            badgeEl.className = 'badge bg-warning-subtle text-warning-emphasis border border-warning-subtle fw-semibold';
            badgeEl.textContent = `Margen Mayorista: ${marginPct.toFixed(1)}%`;
            feedbackEl.className = 'text-warning-emphasis fw-semibold d-block mt-1';
            feedbackEl.textContent = `Atención: el valor ($${fmtCop(wholesale)}) queda por debajo del costo de compra ($${fmtCop(cost)}).`;
            return;
        }

        badgeEl.className = 'badge bg-success-subtle text-success border border-success-subtle fw-semibold';
        badgeEl.textContent = `Margen Mayorista: ${marginPct.toFixed(1)}%`;

        if (retail > 0) {
            const savings = Math.max(0, retail - wholesale);
            const savingsPct = retail > 0 ? ((savings / retail) * 100) : 0;
            feedbackEl.className = 'text-success d-block mt-1';
            feedbackEl.textContent = `Descuento frente al detal: $${fmtCop(savings)} (${savingsPct.toFixed(1)}% menos).`;
        } else {
            feedbackEl.className = 'text-muted d-block mt-1';
            feedbackEl.textContent = 'Tarifa mayorista válida.';
        }
    }

    [costInput, saleInput, wholesaleInput].forEach(el => {
        if (el) el.addEventListener('input', updateWholesalePreview);
    });
    updateWholesalePreview();
});
</script>

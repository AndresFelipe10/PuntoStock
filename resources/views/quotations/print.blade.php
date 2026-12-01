<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cotización {{ $quotation->quotation_number }} | {{ config('app.name') }}</title>
    @include('partials.brand-head')
    <style>
        @page { size: letter; margin: 15mm 20mm; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; font-size: 14px; color: #1a1a1a; line-height: 1.5; background: #fff; }
        .invoice-container { max-width: 800px; margin: 0 auto; padding: 20px; }
        .invoice-header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #1B2A49; padding-bottom: 18px; margin-bottom: 24px; }
        .business-info h1 { font-size: 24px; color: #1B2A49; margin-bottom: 4px; }
        .business-info p { color: #555; font-size: 13px; line-height: 1.6; }
        .invoice-meta { text-align: right; }
        .invoice-meta h2 { font-size: 24px; color: #4f46e5; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 6px; }
        .invoice-meta p { font-size: 13px; color: #555; }
        .invoice-meta .invoice-number { font-size: 17px; font-weight: 700; color: #1a1a1a; font-family: 'Courier New', monospace; }
        .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 24px; }
        .info-box { background: #f8f9fa; border-radius: 8px; padding: 15px; }
        .info-box h3 { font-size: 12px; text-transform: uppercase; letter-spacing: 1px; color: #888; margin-bottom: 8px; }
        .info-box p { font-size: 14px; margin-bottom: 3px; }
        .info-box .value { font-weight: 600; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 24px; }
        thead { background: #1B2A49; color: #fff; }
        th { padding: 10px 12px; text-align: left; font-size: 13px; text-transform: uppercase; letter-spacing: 0.5px; }
        th.text-center, td.text-center { text-align: center; }
        th.text-end, td.text-end { text-align: right; }
        td { padding: 10px 12px; border-bottom: 1px solid #e9ecef; font-size: 14px; }
        tbody tr:nth-child(even) { background: #f8f9fa; }
        .totals-section { display: flex; justify-content: flex-end; margin-bottom: 26px; }
        .totals-box { width: 320px; }
        .totals-row { display: flex; justify-content: space-between; padding: 6px 0; font-size: 14px; }
        .totals-row.total { font-size: 19px; font-weight: 700; border-top: 2px solid #1a1a1a; padding-top: 10px; margin-top: 6px; }
        .invoice-footer { border-top: 1px solid #dee2e6; padding-top: 15px; text-align: center; font-size: 12px; color: #666; }
        .no-print { text-align: center; margin-bottom: 20px; }
        .no-print button { padding: 10px 26px; font-size: 14px; background: #1B2A49; color: #fff; border: none; border-radius: 8px; cursor: pointer; margin: 0 5px; }
        .no-print button.secondary { background: #6c757d; }
        .wholesale-print-tag {
            display: inline-block;
            margin-left: 6px;
            padding: 1px 6px;
            font-size: 9.5px;
            font-weight: 700;
            letter-spacing: 0.3px;
            text-transform: uppercase;
            color: #1f2937;
            background: #f8fafc;
            border: 1px solid #94a3b8;
            border-radius: 3px;
            vertical-align: middle;
        }
        @media print {
            .no-print { display: none !important; }
            body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .wholesale-print-tag {
                color: #000000 !important;
                border-color: #000000 !important;
                background: transparent !important;
            }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <button onclick="window.print()">🖨️ Imprimir Cotización</button>
        <button class="secondary" onclick="window.close()">Cerrar</button>
    </div>

    @php
        $showVatBreakdown = ((float) ($quotation->tax_iva ?? 0) > 0) || ($business?->isVatResponsible() ?? false);
        $fmtCop = fn ($val) => number_format((float) $val, fmod((float) $val, 1.0) != 0.0 ? 2 : 0, ',', '.');
    @endphp

    <div class="invoice-container">
        <div class="invoice-header">
            <div class="business-info">
                <h1>{{ $business->name }}</h1>
                @if ($business->nit)<p><strong>NIT:</strong> {{ $business->nit }}</p>@endif
                @if ($business->address)<p>{{ $business->address }}</p>@endif
                @if ($business->phone)<p>Tel: {{ $business->phone }}</p>@endif
                @if ($business->email)<p>{{ $business->email }}</p>@endif
            </div>
            <div class="invoice-meta">
                <h2>Cotización / Proforma</h2>
                <p class="invoice-number">{{ $quotation->quotation_number }}</p>
                <p>Emisión: {{ $quotation->quotation_date->format('d/m/Y H:i') }}</p>
                <p><strong>Válida hasta:</strong> {{ $quotation->valid_until->format('d/m/Y') }}</p>
            </div>
        </div>

        <div class="info-grid">
            <div class="info-box">
                <h3>Cliente</h3>
                <p class="value">{{ $quotation->display_customer_name }}</p>
                <p>{{ $quotation->display_customer_document ? ('Doc/NIT: ' . $quotation->display_customer_document) : 'Sin documento' }}</p>
                @if ($quotation->customer_phone)
                    <p>Tel: {{ $quotation->customer_phone }}</p>
                @endif
            </div>
            <div class="info-box">
                <h3>Condiciones</h3>
                <p><strong>Asesor:</strong> {{ $quotation->user?->name ?? 'N/A' }}</p>
                <p><strong>Estado:</strong> {{ $quotation->displayStatus() === 'converted' ? 'Convertida' : ($quotation->displayStatus() === 'expired' ? 'Vencida' : ($quotation->displayStatus() === 'cancelled' ? 'Anulada' : 'Vigente')) }}</p>
                @if ($quotation->notes)
                    <p><strong>Notas:</strong> {{ $quotation->notes }}</p>
                @endif
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>Producto</th>
                    <th class="text-center">Cantidad</th>
                    <th class="text-end">P. Unitario</th>
                    @if ($showVatBreakdown)<th class="text-center">IVA</th>@endif
                    <th class="text-end">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($quotation->items as $item)
                    <tr>
                        <td>
                            <strong>{{ $item->product_name }}</strong>
                            @if ($item->display_variant_label)
                                <span style="display:inline-block; border:1px solid #000; padding:0 4px; font-size:9px; font-weight:700; border-radius:2px; margin-left:4px; color:#000;">Talla: {{ $item->display_variant_label }}</span>
                            @endif
                            @if ($item->isWholesale())
                                <span class="wholesale-print-tag">Por Mayor</span>
                            @endif
                            @if ($item->product_sku)<br><small style="color:#666; font-family: monospace;">{{ $item->product_sku }}</small>@endif
                        </td>
                        <td class="text-center">{{ $item->quantity }}</td>
                        <td class="text-end">${{ number_format($item->unit_price, 0, ',', '.') }}</td>
                        @if ($showVatBreakdown)<td class="text-center">{{ (int) round((float) $item->tax_rate) }}%</td>@endif
                        <td class="text-end">${{ number_format($item->subtotal, 0, ',', '.') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="totals-section">
            <div class="totals-box">
                <div class="totals-row">
                    <span>Subtotal</span>
                    <span>${{ $fmtCop($quotation->subtotal) }}</span>
                </div>
                @if ((float) $quotation->discount > 0)
                    <div class="totals-row" style="color: #dc3545;">
                        <span>Descuento ({{ number_format($quotation->discount_percentage, 1) }}%)</span>
                        <span>-${{ $fmtCop($quotation->discount) }}</span>
                    </div>
                @endif
                @if ($showVatBreakdown)
                    <div class="totals-row">
                        <span>Base Gravable</span>
                        <span>${{ $fmtCop($quotation->tax_base) }}</span>
                    </div>
                    <div class="totals-row">
                        <span>IVA</span>
                        <span>${{ $fmtCop($quotation->tax_iva) }}</span>
                    </div>
                @endif
                <div class="totals-row total">
                    <span>Total Cotizado</span>
                    <span>${{ $fmtCop($quotation->total) }}</span>
                </div>
            </div>
        </div>

        <div class="invoice-footer">
            <p><strong>Este documento es una cotización informativa y no constituye factura de venta ni reserva de inventario.</strong></p>
            <p>{{ $business->name }} · Generado con {{ config('app.name', 'PuntoStock') }}</p>
        </div>
    </div>
</body>
</html>

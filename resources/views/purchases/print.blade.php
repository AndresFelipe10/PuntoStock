<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Compra {{ $purchase->purchase_number }} | {{ config('app.name') }}</title>
    @include('partials.brand-head')
    <style>
        @page { size: letter; margin: 15mm 20mm; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; font-size: 13px; color: #1a1a1a; line-height: 1.45; background: #fff; }
        .doc-container { max-width: 800px; margin: 0 auto; padding: 20px; }
        .doc-header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #1B2A49; padding-bottom: 16px; margin-bottom: 20px; }
        .business-info h1 { font-size: 22px; color: #1B2A49; margin-bottom: 4px; }
        .business-info p { color: #555; font-size: 12px; line-height: 1.5; }
        .doc-meta { text-align: right; }
        .doc-meta h2 { font-size: 20px; color: #1B2A49; text-transform: uppercase; letter-spacing: 0.8px; margin-bottom: 4px; }
        .doc-meta .doc-number { font-size: 17px; font-weight: 700; color: #1a1a1a; font-family: 'Courier New', monospace; }
        .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px; }
        .info-box { background: #f8f9fa; border-radius: 8px; padding: 14px; }
        .info-box h3 { font-size: 11px; text-transform: uppercase; letter-spacing: 1px; color: #6c757d; margin-bottom: 6px; }
        .info-box p { font-size: 13px; margin-bottom: 2px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
        thead { background: #1B2A49; color: #fff; }
        th { padding: 8px 10px; text-align: left; font-size: 12px; text-transform: uppercase; }
        th.text-center, td.text-center { text-align: center; }
        th.text-end, td.text-end { text-align: right; }
        td { padding: 8px 10px; border-bottom: 1px solid #e9ecef; font-size: 13px; }
        tbody tr:nth-child(even) { background: #f8f9fa; }
        .totals-section { display: flex; justify-content: flex-end; margin-bottom: 22px; }
        .totals-box { width: 320px; }
        .totals-row { display: flex; justify-content: space-between; padding: 5px 0; font-size: 13px; }
        .totals-row.total { font-size: 17px; font-weight: 700; border-top: 2px solid #1a1a1a; padding-top: 8px; margin-top: 4px; }
        .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 36px; text-align: center; font-size: 12px; color: #555; }
        .sig-line { border-top: 1px solid #333; padding-top: 6px; }
        .no-print { text-align: center; margin-bottom: 18px; }
        .no-print button { padding: 9px 24px; font-size: 14px; background: #1B2A49; color: #fff; border: none; border-radius: 8px; cursor: pointer; margin: 0 5px; }
        .no-print button.secondary { background: #6c757d; }
        @media print {
            .no-print { display: none !important; }
            body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <button onclick="window.print()">🖨️ Imprimir Comprobante</button>
        <button class="secondary" onclick="window.close()">Cerrar</button>
    </div>

    @php
        $fmtCop = fn ($val) => number_format((float) $val, fmod((float) $val, 1.0) != 0.0 ? 2 : 0, ',', '.');
    @endphp

    <div class="doc-container">
        <div class="doc-header">
            <div class="business-info">
                <h1>{{ $business->name }}</h1>
                @if ($business->nit)<p><strong>NIT:</strong> {{ $business->nit }}</p>@endif
                @if ($business->address)<p>{{ $business->address }}</p>@endif
                @if ($business->phone)<p>Tel: {{ $business->phone }}</p>@endif
            </div>
            <div class="doc-meta">
                <h2>Ingreso de Compra</h2>
                <p class="doc-number">{{ $purchase->purchase_number }}</p>
                <p>Fecha: {{ $purchase->purchase_date->format('d/m/Y H:i') }}</p>
                <p>Estado: <strong>{{ mb_strtoupper($purchase->payment_status_label, 'UTF-8') }}</strong></p>
            </div>
        </div>

        <div class="info-grid">
            <div class="info-box">
                <h3>Datos del Proveedor</h3>
                <p><strong>{{ $purchase->supplier?->name ?? 'Proveedor' }}</strong></p>
                @if ($purchase->supplier?->identification_number)<p>NIT / CC: {{ $purchase->supplier->identification_number }}</p>@endif
                @if ($purchase->supplier?->phone)<p>Tel: {{ $purchase->supplier->phone }}</p>@endif
                @if ($purchase->supplier?->address)<p>{{ $purchase->supplier->address }}</p>@endif
            </div>
            <div class="info-box">
                <h3>Referencia Comercial</h3>
                <p><strong>Factura Proveedor:</strong> {{ $purchase->supplier_invoice_number ?: 'S/N' }}</p>
                <p><strong>Modalidad:</strong> {{ $purchase->is_credit ? 'Crédito / CxP' : 'Contado' }}</p>
                @if ($purchase->is_credit && $purchase->due_date)
                    <p><strong>Vencimiento:</strong> {{ $purchase->due_date->format('d/m/Y') }}</p>
                @endif
                <p><strong>Política de Costos:</strong> {{ $purchase->cost_update_mode_label }}</p>
                <p><strong>Responsable:</strong> {{ $purchase->user?->name ?? 'Admin' }}</p>
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>Producto / Insumo</th>
                    <th class="text-end">Cantidad</th>
                    <th class="text-end">Costo Unit.</th>
                    <th class="text-center">IVA</th>
                    <th class="text-end">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($purchase->items as $item)
                    @php
                        $unitAbbr = match ($item->base_unit) {
                            'gram' => 'g',
                            'milliliter' => 'ml',
                            default => 'und.',
                        };
                    @endphp
                    <tr>
                        <td>
                            <strong>{{ $item->product_name }}</strong>
                            @if ($item->display_variant_label)
                                <span style="display:inline-block; border:1px solid #000; padding:0 4px; font-size:9px; font-weight:700; border-radius:2px; margin-left:4px; color:#000;">Talla: {{ $item->display_variant_label }}</span>
                            @endif
                            @if ($item->product_sku)<div style="font-size: 11px; color: #666;">SKU: {{ $item->product_sku }}</div>@endif
                        </td>
                        <td class="text-end">{{ \App\Models\Product::formatQuantityValue($item->quantity) }} {{ $unitAbbr }}</td>
                        <td class="text-end">${{ $fmtCop($item->unit_cost) }}</td>
                        <td class="text-center">{{ (int) round((float) $item->tax_rate) }}%</td>
                        <td class="text-end"><strong>${{ $fmtCop($item->total_amount) }}</strong></td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="totals-section">
            <div class="totals-box">
                <div class="totals-row"><span>Subtotal Neto:</span><span>${{ $fmtCop($purchase->subtotal) }}</span></div>
                <div class="totals-row"><span>IVA Facturado:</span><span>${{ $fmtCop($purchase->tax_iva) }}</span></div>
                <div class="totals-row total"><span>Total Compra:</span><span>${{ $fmtCop($purchase->total) }}</span></div>
                <div class="totals-row"><span>Total Pagado:</span><span>${{ $fmtCop($purchase->paid_amount) }}</span></div>
                <div class="totals-row"><span><strong>Saldo Pendiente:</strong></span><span><strong>${{ $fmtCop($purchase->balance) }}</strong></span></div>
            </div>
        </div>

        @if($purchase->payments->isNotEmpty())
            <h3 style="font-size: 13px; text-transform: uppercase; color: #1B2A49; margin-bottom: 8px;">Pagos Aplicados</h3>
            <table>
                <thead>
                    <tr>
                        <th>Comprobante</th>
                        <th>Fecha</th>
                        <th>Medios de Pago</th>
                        <th class="text-end">Valor</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($purchase->payments as $pay)
                        <tr>
                            <td><strong>{{ $pay->receipt_number }}</strong></td>
                            <td>{{ $pay->payment_date->format('d/m/Y H:i') }}</td>
                            <td>{{ $pay->paymentSummaryLabel() }}</td>
                            <td class="text-end"><strong>${{ $fmtCop($pay->amount) }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @if(filled($purchase->notes))
            <p style="margin-bottom: 16px;"><strong>Observaciones:</strong> {{ $purchase->notes }}</p>
        @endif

        <div class="signatures">
            <div class="sig-line">Entrega Mercancía (Proveedor)</div>
            <div class="sig-line">Recibe a Satisfacción ({{ $purchase->user?->name ?? 'Admin' }})</div>
        </div>
    </div>
</body>
</html>

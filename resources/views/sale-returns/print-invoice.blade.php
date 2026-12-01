<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nota Crédito {{ $saleReturn->return_number }} | {{ config('app.name') }}</title>
    @include('partials.brand-head')
    <style>
        @page { size: letter; margin: 15mm 20mm; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; font-size: 14px; color: #1a1a1a; line-height: 1.5; background: #fff; }
        .invoice-container { max-width: 800px; margin: 0 auto; padding: 20px; }
        .invoice-header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #dc3545; padding-bottom: 18px; margin-bottom: 24px; }
        .business-info h1 { font-size: 24px; color: #1B2A49; margin-bottom: 4px; }
        .business-info p { color: #555; font-size: 13px; line-height: 1.6; }
        .invoice-meta { text-align: right; }
        .invoice-meta h2 { font-size: 22px; color: #dc3545; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 6px; }
        .invoice-meta .invoice-number { font-size: 17px; font-weight: 700; color: #1a1a1a; font-family: 'Courier New', monospace; }
        .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 24px; }
        .info-box { background: #f8f9fa; border-radius: 8px; padding: 15px; }
        .info-box h3 { font-size: 12px; text-transform: uppercase; letter-spacing: 1px; color: #888; margin-bottom: 8px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
        thead { background: #1B2A49; color: #fff; }
        th { padding: 10px 12px; text-align: left; font-size: 13px; text-transform: uppercase; }
        th.text-center, td.text-center { text-align: center; }
        th.text-end, td.text-end { text-align: right; }
        td { padding: 10px 12px; border-bottom: 1px solid #e9ecef; font-size: 14px; }
        .totals-section { display: flex; justify-content: flex-end; margin-bottom: 24px; }
        .totals-box { width: 340px; }
        .totals-row { display: flex; justify-content: space-between; padding: 6px 0; font-size: 14px; }
        .totals-row.total { font-size: 18px; font-weight: 700; border-top: 2px solid #1a1a1a; padding-top: 10px; margin-top: 6px; }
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
        <button onclick="window.print()">🖨️ Imprimir Nota Crédito (Carta)</button>
        <button class="secondary" onclick="window.close()">Cerrar</button>
    </div>

    <div class="invoice-container">
        <div class="invoice-header">
            <div class="business-info">
                <h1>{{ $business->name }}</h1>
                @if ($business->nit)<p><strong>NIT:</strong> {{ $business->nit }}</p>@endif
                @if ($business->address)<p>{{ $business->address }}</p>@endif
                @if ($business->phone)<p>Tel: {{ $business->phone }}</p>@endif
            </div>
            <div class="invoice-meta">
                <h2>{{ $saleReturn->type === 'exchange' ? 'Nota Crédito / Cambio' : 'Nota Crédito (Devolución)' }}</h2>
                <p class="invoice-number">{{ $saleReturn->return_number }}</p>
                <p>Fecha: {{ $saleReturn->return_date->format('d/m/Y H:i') }}</p>
                <p><strong>Factura Referencia:</strong> {{ $saleReturn->sale->invoice_number }}</p>
            </div>
        </div>

        <div class="info-grid">
            <div class="info-box">
                <h3>Cliente</h3>
                <p><strong>{{ $saleReturn->sale->display_customer_name }}</strong></p>
                <p>{{ $saleReturn->sale->display_customer_document ? ('Doc/NIT: ' . $saleReturn->sale->display_customer_document) : 'Sin documento' }}</p>
            </div>
            <div class="info-box">
                <h3>Detalle Operativo</h3>
                <p><strong>Motivo:</strong> {{ $saleReturn->reason }}</p>
                <p><strong>Autorizado por:</strong> {{ $saleReturn->user?->name ?? 'Administrador' }}</p>
                @if ($saleReturn->notes)<p><strong>Notas:</strong> {{ $saleReturn->notes }}</p>@endif
            </div>
        </div>

        <h3 style="margin-bottom: 8px; font-size: 14px; text-transform: uppercase; color: #555;">Productos Devueltos</h3>
        <table>
            <thead>
                <tr>
                    <th>Producto</th>
                    <th class="text-center">Cantidad</th>
                    <th class="text-center">IVA</th>
                    <th class="text-end">Base</th>
                    <th class="text-end">Total Devuelto</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($saleReturn->items as $item)
                    <tr>
                        <td>
                            {{ $item->product?->name ?? 'Producto' }}
                            @if ($item->display_variant_label)
                                <span style="display:inline-block; border:1px solid #000; padding:0 4px; font-size:9px; font-weight:700; border-radius:2px; margin-left:4px; color:#000;">Talla: {{ $item->display_variant_label }}</span>
                            @endif
                            @if ($item->isWholesale())
                                <span class="wholesale-print-tag">Por Mayor</span>
                            @endif
                        </td>
                        <td class="text-center">{{ $item->quantity }}</td>
                        <td class="text-center">{{ (int) round((float) $item->tax_rate) }}%</td>
                        <td class="text-end">${{ number_format($item->base_amount, 2, ',', '.') }}</td>
                        <td class="text-end">${{ number_format($item->total_amount, 2, ',', '.') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if ($saleReturn->type === 'exchange' && $saleReturn->exchangeItems->isNotEmpty())
            <h3 style="margin-bottom: 8px; font-size: 14px; text-transform: uppercase; color: #555;">Productos Entregados en Cambio</h3>
            <table>
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th class="text-center">Cantidad</th>
                        <th class="text-center">IVA</th>
                        <th class="text-end">P. Unitario</th>
                        <th class="text-end">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($saleReturn->exchangeItems as $ex)
                        <tr>
                            <td>
                                {{ $ex->product?->name ?? 'Producto' }}
                                @if ($ex->display_variant_label)
                                    <span style="display:inline-block; border:1px solid #000; padding:0 4px; font-size:9px; font-weight:700; border-radius:2px; margin-left:4px; color:#000;">Talla: {{ $ex->display_variant_label }}</span>
                                @endif
                                @if ($ex->isWholesale())
                                    <span class="wholesale-print-tag">Por Mayor</span>
                                @endif
                            </td>
                            <td class="text-center">{{ $ex->quantity }}</td>
                            <td class="text-center">{{ (int) round((float) $ex->tax_rate) }}%</td>
                            <td class="text-end">${{ number_format($ex->unit_price, 0, ',', '.') }}</td>
                            <td class="text-end">${{ number_format($ex->total_amount, 2, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        <div class="totals-section">
            <div class="totals-box">
                <div class="totals-row"><span>Base Devuelta</span><span>${{ number_format($saleReturn->returned_base, 2, ',', '.') }}</span></div>
                <div class="totals-row"><span>IVA Devuelto</span><span>${{ number_format($saleReturn->returned_tax_iva, 2, ',', '.') }}</span></div>
                <div class="totals-row"><span>Total Devuelto</span><span>${{ number_format($saleReturn->returned_total, 2, ',', '.') }}</span></div>
                @if ($saleReturn->type === 'exchange')
                    <div class="totals-row"><span>Total Entregado (Cambio)</span><span>${{ number_format($saleReturn->exchange_total, 2, ',', '.') }}</span></div>
                @endif
                @if ((float) $saleReturn->credit_offset_amount > 0)
                    <div class="totals-row"><span>Cruce a Saldo Cartera</span><span>${{ number_format($saleReturn->credit_offset_amount, 2, ',', '.') }}</span></div>
                @endif
                @if ((float) $saleReturn->refund_amount > 0)
                    <div class="totals-row total"><span>Reembolso ({{ $saleReturn->refund_method_label }})</span><span>${{ number_format($saleReturn->refund_amount, 2, ',', '.') }}</span></div>
                @elseif ((float) $saleReturn->additional_payment_amount > 0)
                    <div class="totals-row total"><span>Excedente Cobrado ({{ $saleReturn->additionalPaymentSummaryLabel() }})</span><span>${{ number_format($saleReturn->additional_payment_amount, 2, ',', '.') }}</span></div>
                    @if ($saleReturn->payments->isNotEmpty())
                        @foreach ($saleReturn->payments as $rp)
                            <div class="totals-row" style="font-size: 12px; color: #555; padding-top: 3px;">
                                <span>
                                    &bull; {{ $rp->method_label }}@if ($rp->reference) (Ref: {{ $rp->reference }})@endif
                                </span>
                                <span>${{ number_format($rp->amount, 2, ',', '.') }}</span>
                            </div>
                            @if ($rp->method?->value === 'cash' && (float) $rp->cash_received > 0)
                                <div class="totals-row" style="font-size: 11px; color: #666;">
                                    <span>&nbsp;&nbsp;Recibido / Cambio</span>
                                    <span>${{ number_format($rp->cash_received, 2, ',', '.') }} / ${{ number_format($rp->change_given ?? 0, 2, ',', '.') }}</span>
                                </div>
                            @endif
                        @endforeach
                    @elseif ((float) $saleReturn->additional_cash_received > 0)
                        <div class="totals-row" style="font-size: 12px; color: #555; padding-top: 3px;">
                            <span>Efectivo Recibido / Cambio</span>
                            <span>${{ number_format($saleReturn->additional_cash_received, 2, ',', '.') }} / ${{ number_format($saleReturn->additional_change_given ?? 0, 2, ',', '.') }}</span>
                        </div>
                    @endif
                @else
                    <div class="totals-row total"><span>Diferencia en Caja</span><span>$0</span></div>
                @endif
            </div>
        </div>
    </div>
</body>
</html>

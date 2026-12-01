<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nota Crédito {{ $saleReturn->return_number }} | {{ config('app.name') }}</title>
    @include('partials.brand-head')
    <style>
        @page { size: 80mm auto; margin: 0; }
        * { box-sizing: border-box; margin: 0; padding: 0; color: #000000 !important; -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
        body { font-family: 'Courier New', Courier, Consolas, monospace !important; font-size: 12px !important; line-height: 1.35 !important; font-weight: 600 !important; background: #fff; width: 80mm; max-width: 302px; margin: 0 auto; padding: 5mm 3mm; }
        .receipt-header { text-align: center; border-bottom: 1.5px dashed #000; padding-bottom: 8px; margin-bottom: 8px; }
        .business-name { font-size: 16px; font-weight: 900; text-transform: uppercase; }
        .business-detail { font-size: 11px; }
        .receipt-title { text-align: center; font-size: 13px; font-weight: 900; text-transform: uppercase; border-bottom: 1.5px dashed #000; padding-bottom: 6px; margin-bottom: 8px; }
        .receipt-info { border-bottom: 1.5px dashed #000; padding-bottom: 8px; margin-bottom: 8px; }
        .row { display: flex; justify-content: space-between; margin-bottom: 2px; }
        .section-head { font-weight: 900; border-bottom: 1px solid #000; margin: 6px 0 4px; padding-bottom: 2px; }
        .item-line { margin-bottom: 4px; }
        .totals { border-top: 1.5px dashed #000; margin-top: 8px; padding-top: 8px; }
        .total-row { font-size: 15px; font-weight: 900; border-top: 1.5px solid #000; padding-top: 4px; margin-top: 4px; }
        .receipt-footer { border-top: 1.5px dashed #000; margin-top: 10px; padding-top: 8px; text-align: center; font-size: 11px; }
        .no-print { text-align: center; margin-bottom: 10px; width: 80mm; max-width: 302px; }
        .no-print button { padding: 8px 18px; font-size: 12px; background: #1B2A49; color: #fff !important; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; }
        @media print { .no-print { display: none !important; } body { padding: 2mm; } }
    </style>
</head>
<body>
    <div class="no-print">
        <button onclick="window.print()">🧾 Imprimir Nota Crédito</button>
        <button onclick="window.close()">Cerrar</button>
    </div>

    <div class="receipt-header">
        <div class="business-name">{{ $business->name }}</div>
        @if ($business->nit)<div class="business-detail">NIT: {{ $business->nit }}</div>@endif
        @if ($business->address)<div class="business-detail">{{ $business->address }}</div>@endif
        @if ($business->phone)<div class="business-detail">Tel: {{ $business->phone }}</div>@endif
    </div>

    <div class="receipt-title">
        {{ $saleReturn->type === 'exchange' ? 'COMPROBANTE DE CAMBIO / NC' : 'NOTA CRÉDITO / DEVOLUCIÓN' }}
    </div>

    <div class="receipt-info">
        <div class="row"><span>Consecutivo:</span><span><strong>{{ $saleReturn->return_number }}</strong></span></div>
        <div class="row"><span>Fecha:</span><span>{{ $saleReturn->return_date->format('d/m/Y H:i') }}</span></div>
        <div class="row"><span>Factura Ref.:</span><span><strong>{{ $saleReturn->sale->invoice_number }}</strong></span></div>
        <div class="row"><span>Cliente:</span><span>{{ $saleReturn->sale->display_customer_name }}</span></div>
        <div class="row"><span>Responsable:</span><span>{{ $saleReturn->user?->name ?? 'Admin' }}</span></div>
        <div style="margin-top: 4px; font-size: 11px;"><strong>Motivo:</strong> {{ $saleReturn->reason }}</div>
    </div>

    <div class="section-head">PRODUCTOS DEVUELTOS</div>
    @foreach ($saleReturn->items as $item)
        <div class="item-line">
            <div><strong>{{ $item->product?->name ?? 'Producto' }}</strong>@if($item->display_variant_label) <strong>(Talla: {{ $item->display_variant_label }})</strong>@endif @if($item->isWholesale())<strong>(Mayor)</strong>@endif</div>
            <div class="row">
                <span>{{ $item->quantity }} u. (IVA {{ (int) round((float) $item->tax_rate) }}%)</span>
                <span>${{ number_format($item->total_amount, 0, ',', '.') }}</span>
            </div>
        </div>
    @endforeach

    @if ($saleReturn->type === 'exchange' && $saleReturn->exchangeItems->isNotEmpty())
        <div class="section-head">PRODUCTOS ENTREGADOS (CAMBIO)</div>
        @foreach ($saleReturn->exchangeItems as $ex)
            <div class="item-line">
                <div><strong>{{ $ex->product?->name ?? 'Producto' }}</strong>@if($ex->display_variant_label) <strong>(Talla: {{ $ex->display_variant_label }})</strong>@endif @if($ex->isWholesale())<strong>(Mayor)</strong>@endif</div>
                <div class="row">
                    <span>{{ $ex->quantity }} x ${{ number_format($ex->unit_price, 0, ',', '.') }}</span>
                    <span>${{ number_format($ex->total_amount, 0, ',', '.') }}</span>
                </div>
            </div>
        @endforeach
    @endif

    <div class="totals">
        <div class="row"><span>Total Devuelto:</span><span>${{ number_format($saleReturn->returned_total, 0, ',', '.') }}</span></div>
        @if ((float) $saleReturn->returned_tax_iva > 0)
            <div class="row"><span>IVA Devuelto:</span><span>${{ number_format($saleReturn->returned_tax_iva, 0, ',', '.') }}</span></div>
        @endif
        @if ($saleReturn->type === 'exchange')
            <div class="row"><span>Total Cambio:</span><span>${{ number_format($saleReturn->exchange_total, 0, ',', '.') }}</span></div>
        @endif
        @if ((float) $saleReturn->credit_offset_amount > 0)
            <div class="row"><span>Abonado a Cartera:</span><span>${{ number_format($saleReturn->credit_offset_amount, 0, ',', '.') }}</span></div>
        @endif
        @if ((float) $saleReturn->refund_amount > 0)
            <div class="row total-row"><span>REEMBOLSADO ({{ strtoupper($saleReturn->refund_method_label ?? '') }}):</span><span>${{ number_format($saleReturn->refund_amount, 0, ',', '.') }}</span></div>
        @elseif ((float) $saleReturn->additional_payment_amount > 0)
            <div class="row total-row"><span>COBRADO ({{ strtoupper($saleReturn->additional_payment_method_label ?? '') }}):</span><span>${{ number_format($saleReturn->additional_payment_amount, 0, ',', '.') }}</span></div>
            @if ($saleReturn->payments && $saleReturn->payments->isNotEmpty())
                <div style="margin-top: 4px; font-size: 11px;">
                    @foreach ($saleReturn->payments as $rp)
                        <div class="row">
                            <span>{{ $rp->method_label }}{{ $rp->reference ? " ({$rp->reference})" : '' }}:</span>
                            <span>${{ number_format($rp->amount, 0, ',', '.') }}</span>
                        </div>
                        @if (($rp->method instanceof \App\Enums\PaymentMethod ? $rp->method->value : $rp->method) === 'cash' && $rp->cash_received !== null)
                            <div class="row" style="font-size: 10px;">
                                <span>  Recibido: ${{ number_format($rp->cash_received, 0, ',', '.') }}</span>
                                <span>Cambio: ${{ number_format($rp->change_given ?? 0, 0, ',', '.') }}</span>
                            </div>
                        @endif
                    @endforeach
                </div>
            @elseif ($saleReturn->additional_payment_method === 'cash' && $saleReturn->additional_cash_received !== null)
                <div class="row" style="font-size: 10px;">
                    <span>  Recibido: ${{ number_format($saleReturn->additional_cash_received, 0, ',', '.') }}</span>
                    <span>Cambio: ${{ number_format($saleReturn->additional_change_given ?? 0, 0, ',', '.') }}</span>
                </div>
            @endif
        @else
            <div class="row total-row"><span>DIFERENCIA CAJA:</span><span>$0</span></div>
        @endif
    </div>

    <div class="receipt-footer">
        <div>{{ $business->name }}</div>
        <div>{{ now('America/Bogota')->format('d/m/Y H:i') }}</div>
    </div>
</body>
</html>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comprobante {{ $payment->receipt_number }} | {{ config('app.name') }}</title>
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
        .row { display: flex; justify-content: space-between; margin-bottom: 2px; gap: 4px; }
        .section-head { font-weight: 900; border-bottom: 1px solid #000; margin: 6px 0 4px; padding-bottom: 2px; }
        .totals { border-top: 1.5px dashed #000; margin-top: 8px; padding-top: 8px; }
        .total-row { font-size: 15px; font-weight: 900; border-top: 1.5px solid #000; padding-top: 4px; margin-top: 4px; }
        .signature-box { margin-top: 22px; text-align: center; font-size: 11px; border-top: 1px solid #000; padding-top: 4px; }
        .receipt-footer { border-top: 1.5px dashed #000; margin-top: 10px; padding-top: 8px; text-align: center; font-size: 11px; }
        .no-print { text-align: center; margin-bottom: 10px; width: 80mm; max-width: 302px; }
        .no-print button { padding: 8px 16px; font-size: 12px; background: #1B2A49; color: #fff !important; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; }
        @media print { .no-print { display: none !important; } body { padding: 2mm; } }
    </style>
</head>
<body>
    @php
        $fmtCop = fn ($val) => number_format((float) $val, fmod((float) $val, 1.0) != 0.0 ? 2 : 0, ',', '.');
    @endphp
    <div class="no-print">
        <button onclick="window.print()">🧾 Imprimir Recibo 80 mm</button>
        <button onclick="window.close()">Cerrar</button>
    </div>

    <div class="receipt-header">
        <div class="business-name">{{ $business->name }}</div>
        @if ($business->nit)<div class="business-detail">NIT: {{ $business->nit }}</div>@endif
        @if ($business->address)<div class="business-detail">{{ $business->address }}</div>@endif
        @if ($business->phone)<div class="business-detail">Tel: {{ $business->phone }}</div>@endif
    </div>

    <div class="receipt-title">COMPROBANTE DE EGRESO / PROVEEDOR</div>

    <div class="receipt-info">
        <div class="row"><span>Recibo:</span><span><strong>{{ $payment->receipt_number }}</strong></span></div>
        <div class="row"><span>Fecha:</span><span>{{ $payment->payment_date->format('d/m/Y H:i') }}</span></div>
        <div class="row"><span>Compra Ref.:</span><span><strong>{{ $purchase?->purchase_number ?? '—' }}</strong></span></div>
        <div class="row"><span>Fact. Prov.:</span><span>{{ $purchase?->supplier_invoice_number ?: 'S/N' }}</span></div>
        <div class="row"><span>Proveedor:</span><span>{{ $payment->supplier?->name ?? '—' }}</span></div>
        @if($payment->supplier?->identification_number)
            <div class="row"><span>NIT / CC:</span><span>{{ $payment->supplier->identification_number }}</span></div>
        @endif
        <div class="row"><span>Responsable:</span><span>{{ $payment->user?->name ?? 'Admin' }}</span></div>
        <div class="row"><span>Estado:</span><span>{{ $payment->status === 'cancelled' ? 'ANULADO' : 'VÁLIDO' }}</span></div>
    </div>

    <div class="section-head">DESGLOSE DE PAGO</div>
    @if($payment->lines->isNotEmpty())
        @foreach($payment->lines as $line)
            <div style="margin-bottom: 3px;">
                <div class="row">
                    <span>{{ $line->method_label }}</span>
                    <span><strong>${{ $fmtCop($line->amount) }}</strong></span>
                </div>
                @if(filled($line->reference))
                    <div style="font-size: 11px;">Ref: {{ $line->reference }}</div>
                @endif
            </div>
        @endforeach
    @else
        <div class="row">
            <span>{{ $payment->method_label }}</span>
            <span><strong>${{ $fmtCop($payment->amount) }}</strong></span>
        </div>
        @if(filled($payment->reference))
            <div style="font-size: 11px;">Ref: {{ $payment->reference }}</div>
        @endif
    @endif

    <div class="totals">
        <div class="row total-row"><span>VALOR PAGADO:</span><span>${{ $fmtCop($payment->amount) }}</span></div>
        @if($purchase)
            <div class="row" style="margin-top: 6px;"><span>Total Compra:</span><span>${{ $fmtCop($purchase->total) }}</span></div>
            <div class="row"><span>Saldo Compra:</span><span><strong>${{ $fmtCop($purchase->balance) }}</strong></span></div>
        @endif
    </div>

    @if(filled($payment->notes))
        <div style="margin-top: 8px; font-size: 11px;"><strong>Obs:</strong> {{ $payment->notes }}</div>
    @endif

    <div class="signature-box">
        Recibí conforme (Firma y Sello Proveedor)
    </div>

    <div class="receipt-footer">
        Generado por {{ config('app.name') }}
    </div>
</body>
</html>

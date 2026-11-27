<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comprobante de Abono {{ $payment->receipt_number }} | {{ config('app.name') }}</title>
    @include('partials.brand-head')
    <style>
        @page {
            size: 80mm auto;
            margin: 0;
        }
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            color: #000000 !important;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
            text-shadow: none !important;
        }
        body {
            font-family: 'Courier New', Courier, Consolas, monospace !important;
            font-size: 13px !important;
            color: #000000 !important;
            line-height: 1.35 !important;
            font-weight: 600 !important;
            background: #fff;
            width: 80mm;
            max-width: 302px;
            margin: 0 auto;
            padding: 5mm 3mm;
        }
        .receipt-header {
            text-align: center;
            border-bottom: 1.5px dashed #000;
            padding-bottom: 8px;
            margin-bottom: 8px;
        }
        .receipt-header .business-name {
            font-size: 17px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        .receipt-header .business-detail {
            font-size: 11px;
            font-weight: 600;
        }
        .receipt-title {
            text-align: center;
            font-size: 14px;
            font-weight: 900;
            text-transform: uppercase;
            border-bottom: 1.5px dashed #000;
            padding-bottom: 6px;
            margin-bottom: 8px;
        }
        .receipt-info {
            border-bottom: 1.5px dashed #000;
            padding-bottom: 8px;
            margin-bottom: 8px;
            font-size: 12px;
        }
        .row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 2px;
        }
        .totals {
            border-bottom: 1.5px dashed #000;
            padding-bottom: 8px;
            margin-bottom: 8px;
        }
        .total-row {
            font-size: 16px;
            font-weight: 900;
            border-top: 1.5px solid #000;
            border-bottom: 1.5px solid #000;
            padding: 5px 0;
            margin: 5px 0;
        }
        .receipt-footer {
            margin-top: 10px;
            text-align: center;
            font-size: 11px;
        }
        .receipt-footer .thanks {
            font-size: 14px;
            font-weight: 900;
            margin-bottom: 4px;
        }
        .no-print {
            text-align: center;
            margin-bottom: 10px;
            width: 80mm;
            max-width: 302px;
        }
        .no-print button {
            padding: 8px 20px;
            font-size: 12px;
            background: #1B2A49;
            color: #fff !important;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            margin: 2px;
            font-weight: bold;
        }
        @media print {
            .no-print { display: none !important; }
            body { padding: 2mm; }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <button onclick="window.print()">🧾 Imprimir recibo de abono</button>
        <button onclick="window.close()">Cerrar</button>
    </div>

    <div class="receipt-header">
        <div class="business-name">{{ $business->name }}</div>
        @if($business->nit)
            <div class="business-detail">NIT: {{ $business->nit }}</div>
        @endif
        @if($business->address)
            <div class="business-detail">{{ $business->address }}</div>
        @endif
        @if($business->phone)
            <div class="business-detail">Tel: {{ $business->phone }}</div>
        @endif
    </div>

    <div class="receipt-title">
        COMPROBANTE DE ABONO
        @if($payment->status === 'cancelled')
            <div style="font-size: 12px; margin-top: 2px;">[ ANULADO ]</div>
        @endif
    </div>

    <div class="receipt-info">
        <div class="row">
            <span>Recibo No:</span>
            <span><strong>{{ $payment->receipt_number }}</strong></span>
        </div>
        <div class="row">
            <span>Fecha:</span>
            <span>{{ $payment->payment_date->format('d/m/Y H:i') }}</span>
        </div>
        <div class="row">
            <span>Cajero:</span>
            <span>{{ $payment->user?->name ?? 'N/A' }}</span>
        </div>
        <div class="row">
            <span>Cliente:</span>
            <span>{{ $sale->display_customer_name }}</span>
        </div>
        @php
            $receiptDoc = ($payment->customer_id || $sale->customer_id)
                ? ($payment->customer?->document ?? $sale->display_customer_document)
                : $sale->display_customer_document;
        @endphp
        <div class="row">
            <span>Doc/NIT:</span>
            <span>{{ $receiptDoc ?: '—' }}</span>
        </div>
        <div class="row">
            <span>Factura Abonada:</span>
            <span><strong>{{ $sale->invoice_number }}</strong></span>
        </div>
    </div>

    <div class="totals">
        <div class="row">
            <span>Saldo Anterior:</span>
            <span>${{ number_format($previousBalance, 0, ',', '.') }}</span>
        </div>
        <div class="row total-row">
            <span>VALOR ABONADO:</span>
            <span>${{ number_format($payment->amount, 0, ',', '.') }}</span>
        </div>
        @if($payment->lines && $payment->lines->count() > 1)
            <div class="row" style="font-weight: 900; margin-top: 2px;">
                <span>DETALLE DE PAGO (MIXTO):</span>
                <span></span>
            </div>
            <div style="margin-top: 2px; font-size: 11px;">
                @foreach($payment->lines as $line)
                    @php
                        $lineMethod = $line->method instanceof \App\Enums\PaymentMethod ? $line->method->value : (string) $line->method;
                    @endphp
                    <div class="row">
                        <span>{{ $line->method_label }}{{ $line->reference ? ' (' . $line->reference . ')' : '' }}:</span>
                        <span>${{ number_format($line->amount, 0, ',', '.') }}</span>
                    </div>
                    @if($lineMethod === 'cash' && $line->cash_received !== null)
                        <div class="row" style="font-size: 10px;">
                            <span>  Efectivo Recibido:</span>
                            <span>${{ number_format($line->cash_received, 0, ',', '.') }}</span>
                        </div>
                        <div class="row" style="font-size: 10px;">
                            <span>  Cambio / Vuelto:</span>
                            <span>${{ number_format($line->change_given ?? 0, 0, ',', '.') }}</span>
                        </div>
                    @endif
                @endforeach
            </div>
        @else
            <div class="row">
                <span>Método de Pago:</span>
                <span>{{ $payment->paymentSummaryLabel() }}</span>
            </div>
            @if(($payment->method instanceof \App\Enums\PaymentMethod ? $payment->method->value : $payment->method) === 'cash' && $payment->cash_received !== null)
                <div class="row" style="font-size: 11px;">
                    <span>  Efectivo Recibido:</span>
                    <span>${{ number_format($payment->cash_received, 0, ',', '.') }}</span>
                </div>
                <div class="row" style="font-size: 11px;">
                    <span>  Cambio / Vuelto:</span>
                    <span>${{ number_format($payment->change_given ?? 0, 0, ',', '.') }}</span>
                </div>
            @endif
        @endif
        <div class="row" style="font-size: 14px; font-weight: 900; margin-top: 6px; padding-top: 4px; border-top: 1px dashed #000;">
            @if((float) $sale->balance <= 0)
                <span>ESTADO:</span>
                <span>FACTURA SALDADA ($0)</span>
            @else
                <span>SALDO RESTANTE:</span>
                <span>${{ number_format($sale->balance, 0, ',', '.') }}</span>
            @endif
        </div>
        @if(!empty($payment->notes))
            <div style="margin-top: 5px; font-size: 11px; border-top: 1px dotted #000; padding-top: 4px;">
                <strong>Nota:</strong> {{ $payment->notes }}
            </div>
        @endif
    </div>

    <div class="receipt-footer">
        <div class="thanks">¡Gracias por su abono!</div>
        <div>{{ $business->name }}</div>
        <div>{{ now('America/Bogota')->format('d/m/Y H:i') }}</div>
        <div style="margin-top: 8px; font-size: 10px;">{{ config('sales.legal_disclaimer') }}</div>
    </div>

    <script>
        window.addEventListener('load', function() {
            setTimeout(function() { window.print(); }, 500);
        });
    </script>
</body>
</html>

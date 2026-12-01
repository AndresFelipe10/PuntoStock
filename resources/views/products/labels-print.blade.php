<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Etiquetas SKU | {{ $business->name }}</title>
    @include('partials.brand-head')
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            color: #000000 !important;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            background: #f3f4f6;
            padding: 12px;
        }
        .no-print {
            text-align: center;
            margin-bottom: 14px;
        }
        .no-print button, .no-print a {
            display: inline-block;
            padding: 8px 18px;
            font-size: 13px;
            font-weight: 700;
            border-radius: 6px;
            border: none;
            cursor: pointer;
            text-decoration: none;
            margin: 0 4px;
        }
        .btn-print { background: #1B2A49; color: #ffffff !important; }
        .btn-back { background: #e5e7eb; color: #111827 !important; }

        /* Layouts de papel */
        .labels-sheet {
            background: #ffffff;
            margin: 0 auto;
        }
        .layout-thermal_50x25 {
            width: 50mm;
        }
        .layout-thermal_50x25 .label-card {
            width: 50mm;
            height: 25mm;
            padding: 1.5mm 2mm;
            page-break-after: always;
            break-after: page;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            align-items: center;
            text-align: center;
            border-bottom: 1px dashed #d1d5db;
        }
        .layout-thermal_50x25 .label-card:last-child {
            page-break-after: auto;
            break-after: auto;
        }

        .layout-thermal_80mm {
            width: 80mm;
        }
        .layout-thermal_80mm .label-card {
            width: 80mm;
            padding: 3mm 4mm;
            border-bottom: 1px dashed #000;
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .layout-letter_3col {
            width: 196mm;
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 4mm;
            padding: 6mm;
        }
        .layout-letter_3col .label-card {
            border: 1px dashed #9ca3af;
            border-radius: 4px;
            padding: 3mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            align-items: center;
            text-align: center;
            min-height: 28mm;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .label-business {
            font-size: 8px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            max-width: 100%;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .label-name {
            font-size: 10px;
            font-weight: 800;
            line-height: 1.1;
            max-width: 100%;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .label-barcode {
            width: 100%;
            height: 11mm;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 1px 0;
        }
        .layout-thermal_80mm .label-barcode {
            height: 15mm;
        }
        .label-barcode svg {
            max-width: 100%;
            max-height: 100%;
        }
        .label-meta {
            width: 100%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 9px;
            font-weight: 800;
            font-family: 'Courier New', Courier, monospace;
        }
        .label-meta.centered {
            justify-content: center;
        }

        @media print {
            body { background: #fff; padding: 0; }
            .no-print { display: none !important; }
            .layout-thermal_50x25 .label-card { border-bottom: none; }
        }
    </style>
    @if ($layout === 'thermal_50x25')
        <style>@page { size: 50mm 25mm; margin: 0; }</style>
    @elseif ($layout === 'thermal_80mm')
        <style>@page { size: 80mm auto; margin: 0; }</style>
    @else
        <style>@page { size: letter; margin: 8mm; }</style>
    @endif
</head>
<body>
    <div class="no-print">
        <button type="button" class="btn-print" onclick="window.print()">🖨️ Imprimir ({{ count($labels) }} etiqueta{{ count($labels) === 1 ? '' : 's' }})</button>
        <a href="{{ route('products.labels.index') }}" class="btn-back">Volver al Constructor</a>
    </div>

    <div class="labels-sheet layout-{{ $layout }}">
        @foreach ($labels as $item)
            @php
                $product = $item['product'];
                $variant = $item['variant'] ?? null;
                $skuText = $item['sku'] ?? ($variant?->sku ?: $product->sku);
            @endphp
            <div class="label-card">
                @if ($showBusinessName)
                    <div class="label-business">{{ $business->name }}</div>
                @endif
                <div class="label-name">
                    {{ $product->name }}@if($variant) <span style="font-weight: 700;">— Talla: {{ $variant->size_label }}</span>@endif
                </div>
                <div class="label-barcode">{!! $item['svg'] !!}</div>
                @if ($showSku || $showPrice)
                    <div class="label-meta {{ ($showSku && $showPrice) ? '' : 'centered' }}">
                        @if ($showSku)
                            <span>{{ $skuText }}</span>
                        @endif
                        @if ($showPrice)
                            <span>${{ number_format($product->sale_price, 0, ',', '.') }}</span>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>
</body>
</html>

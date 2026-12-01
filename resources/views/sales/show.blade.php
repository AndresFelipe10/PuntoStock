@extends('layouts.app')

@section('title', 'Venta ' . $sale->invoice_number)

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div class="d-flex align-items-center gap-3">
        @if($sale->restaurant_order_id)
            <a href="{{ route('restaurant.orders.show', $sale->restaurant_order_id) }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3" title="Volver a la comanda de restaurante">
                <i class="bi bi-arrow-left me-1"></i> Volver a Comanda
            </a>
        @else
            <a href="{{ route('sales.index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                <i class="bi bi-arrow-left me-1"></i> Volver
            </a>
        @endif
        <div>
            <h3 class="fw-bold mb-0">Comprobante de Venta</h3>
            <span class="font-monospace text-primary fw-bold">{{ $sale->invoice_number }}</span>
            @if($sale->is_credit)
                @php $cBadge = $sale->creditBadgeStatus(); @endphp
                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-2">
                    <i class="bi bi-journal-check me-1"></i>VENTA A CRÉDITO
                </span>
                <span class="badge {{ $cBadge === 'paid' ? 'bg-success-subtle text-success border-success-subtle' : ($cBadge === 'overdue' ? 'bg-danger-subtle text-danger border-danger-subtle' : ($cBadge === 'due_soon' ? 'bg-warning-subtle text-warning-emphasis border-warning-subtle' : 'bg-info-subtle text-info-emphasis border-info-subtle')) }} border ms-1">
                    @if($cBadge === 'paid') Saldada
                    @elseif($cBadge === 'overdue') Vencida
                    @elseif($sale->payment_status === 'partial') Abono Parcial
                    @else Pendiente
                    @endif
                </span>
            @endif
            @if($sale->order_type && $sale->order_type !== 'retail')
                <span class="badge bg-light text-dark border ms-2">
                    <i class="bi bi-egg-fried me-1 text-warning"></i>
                    @if($sale->order_type === 'table') Salón / Mesa @elseif($sale->order_type === 'delivery') Domicilio @else Para Llevar @endif
                </span>
            @endif
        </div>
    </div>

    <div class="d-flex align-items-center gap-2 flex-wrap">
        @if ($sale->status === 'completed')
            @if ($sale->is_credit && (float) ($sale->balance ?? 0) > 0)
                @php
                    $waSaleMsg = app(\App\Services\Sales\CreditService::class)->buildWhatsAppReminderMessageForSale($sale, $sale->business);
                    $waSaleUrl = $sale->customer?->whatsappReminderUrl($waSaleMsg);
                @endphp
                <button type="button"
                        class="btn btn-primary btn-sm rounded-pill px-3 fw-semibold btn-open-abono"
                        data-bs-toggle="modal"
                        data-bs-target="#registerAbonoModal"
                        data-action="{{ route('receivables.payments.store', $sale) }}"
                        data-invoice="{{ $sale->invoice_number }}"
                        data-customer="{{ $sale->display_customer_name }}"
                        data-balance="{{ (float) $sale->balance }}">
                    <i class="bi bi-cash-coin me-1"></i> Registrar Abono
                </button>
                @if ($waSaleUrl)
                    <a href="{{ $waSaleUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-outline-success btn-sm rounded-pill px-3" title="Enviar recordatorio por WhatsApp">
                        <i class="bi bi-whatsapp me-1"></i> WhatsApp
                    </a>
                @else
                    <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3 opacity-50" disabled title="Agrega un teléfono válido al cliente para enviar por WhatsApp">
                        <i class="bi bi-whatsapp me-1"></i> WhatsApp
                    </button>
                @endif
            @endif
            <a href="{{ route('sales.print.invoice', $sale) }}" target="_blank"
               class="btn btn-outline-primary btn-sm rounded-pill px-3" title="Imprimir comprobante tamaño carta/A4">
                <i class="bi bi-printer me-1"></i> Imprimir comprobante (carta)
            </a>
            <a href="{{ route('sales.print.receipt', $sale) }}" target="_blank"
               class="btn btn-outline-secondary btn-sm rounded-pill px-3" title="Imprimir comprobante para impresora térmica">
                <i class="bi bi-receipt me-1"></i> Imprimir comprobante (ticket)
            </a>
            <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3 py-2">
                <i class="bi bi-check-circle-fill me-1"></i> Completada
            </span>
            @if (!($sale->business?->isRestaurant() ?? false) && !empty($hasReturnableItems) && auth()->user()?->isCurrentAdmin())
                <a href="{{ route('sales.returns.create', $sale) }}" class="btn btn-outline-warning text-dark btn-sm rounded-pill px-3 fw-semibold">
                    <i class="bi bi-arrow-return-left me-1"></i> Devolución / Cambio
                </a>
            @endif
            @can('delete', $sale)
                <button type="button" class="btn btn-outline-danger btn-sm rounded-pill px-3"
                        data-bs-toggle="modal" data-bs-target="#cancelSaleModal">
                    <i class="bi bi-x-circle me-1"></i> Anular Venta
                </button>
            @endcan
        @else
            <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-3 py-2">
                <i class="bi bi-x-circle-fill me-1"></i> Anulada
            </span>
        @endif
    </div>
</div>

<div class="row justify-content-center">
    <div class="col-lg-9">
        {{-- Cabecera --}}
        <div class="card card-custom p-4 mb-4">
            <div class="row g-3">
                <div class="col-sm-6 col-md-3">
                    <span class="text-muted small d-block">Fecha</span>
                    <span class="fw-semibold">{{ $sale->sale_date->format('d/m/Y H:i') }}</span>
                </div>
                <div class="col-sm-6 col-md-3">
                    <span class="text-muted small d-block">Cliente</span>
                    <span class="fw-semibold">
                        @if ($sale->customer && ($sale->customer->document ?? $sale->customer->identification_number) !== '222222222222')
                            <a href="{{ route('customers.show', $sale->customer) }}" class="text-decoration-none">
                                {{ $sale->display_customer_name }}
                            </a>
                        @else
                            <span>{{ $sale->display_customer_name }}</span>
                        @endif
                    </span>
                    @if ($sale->display_customer_document)
                        <span class="text-muted small d-block font-monospace">Doc: {{ $sale->display_customer_document }}</span>
                    @elseif ($sale->customer_id)
                        <span class="text-muted small d-block">Sin documento</span>
                    @endif
                </div>
                <div class="col-sm-6 col-md-3">
                    <span class="text-muted small d-block">Vendedor</span>
                    <span class="fw-semibold">{{ $sale->user->name }}</span>
                </div>
                <div class="col-sm-6 col-md-3">
                    <span class="text-muted small d-block">Método de Pago</span>
                    <span class="fw-semibold">
                        @switch($sale->payment_method)
                            @case('cash') <i class="bi bi-cash text-success me-1"></i> Efectivo @break
                            @case('transfer') <i class="bi bi-bank text-info me-1"></i> Transferencia @break
                            @case('card') <i class="bi bi-credit-card text-primary me-1"></i> Tarjeta @break
                            @case('mixed') <i class="bi bi-wallet2 text-warning me-1"></i> Pago Mixto @break
                            @case('credit') <i class="bi bi-journal-check text-warning me-1"></i> Crédito @break
                            @default <i class="bi bi-three-dots text-secondary me-1"></i> Otro
                        @endswitch
                    </span>
                    @if ($sale->is_credit && $sale->due_date)
                        <span class="text-muted small d-block">Vence: <strong>{{ $sale->due_date->format('d/m/Y') }}</strong></span>
                    @endif
                </div>
            </div>

            @if ($sale->notes)
                <div class="mt-3 pt-3 border-top">
                    <span class="text-muted small d-block">Notas</span>
                    <span>{{ $sale->notes }}</span>
                </div>
            @endif
        </div>

        {{-- Detalle de productos --}}
        @php
            $showVatBreakdown = ((float) ($sale->tax_iva ?? 0) > 0) || ($sale->business?->isVatResponsible() ?? false);
            $fmtCop = fn($val) => number_format((float) $val, fmod((float) $val, 1.0) != 0.0 ? 2 : 0, ',', '.');
        @endphp
        <div class="card card-custom mb-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light">
                        <tr>
                            <th class="ps-4">Producto</th>
                            <th class="text-center">Cantidad</th>
                            <th class="text-end">P. Unitario</th>
                            @if ($showVatBreakdown)
                                <th class="text-center">IVA</th>
                            @endif
                            <th class="text-end pe-4">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sale->details as $detail)
                            <tr>
                                <td class="ps-4">
                                    <span class="fw-semibold">{{ $detail->product->name }}</span>
                                    @if ($detail->display_variant_label)
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size: 0.7rem;">Talla: {{ $detail->display_variant_label }}</span>
                                    @endif
                                    @if ($detail->isWholesale())
                                        <span class="badge bg-light text-dark border ms-1" style="font-size: 0.7rem;">Por Mayor</span>
                                    @endif
                                    @php $displaySku = $detail->product_sku ?: ($detail->variant?->sku ?: $detail->product->sku); @endphp
                                    @if ($displaySku)
                                        <small class="text-muted font-monospace ms-2">{{ $displaySku }}</small>
                                    @endif
                                </td>
                                <td class="text-center">{{ $detail->quantity }}</td>
                                <td class="text-end">${{ number_format($detail->unit_price, 0, ',', '.') }}</td>
                                @if ($showVatBreakdown)
                                    @php $dRate = (int) round((float) ($detail->tax_rate ?? 0)); @endphp
                                    <td class="text-center">
                                        <span class="badge bg-light text-secondary border rounded-pill">{{ $dRate === 0 ? 'Exento 0%' : $dRate . '%' }}</span>
                                    </td>
                                @endif
                                <td class="text-end pe-4 fw-semibold">${{ number_format($detail->subtotal, 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        @if (session('last_credit_payment_id'))
            <div class="alert alert-info border border-info-subtle d-flex justify-content-between align-items-center flex-wrap gap-2 rounded-3 mb-4">
                <div>
                    <i class="bi bi-printer-fill me-2"></i>
                    Abono registrado. Puedes imprimir el recibo térmico ahora:
                </div>
                <a href="{{ route('receivables.payments.print-receipt', session('last_credit_payment_id')) }}" target="_blank" class="btn btn-info btn-sm text-white fw-semibold rounded-pill px-3">
                    <i class="bi bi-receipt me-1"></i> Imprimir Recibo (80 mm)
                </a>
            </div>
        @endif

        @if (session('last_sale_return_id'))
            <div class="alert alert-warning border border-warning-subtle d-flex justify-content-between align-items-center flex-wrap gap-2 rounded-3 mb-4">
                <div>
                    <i class="bi bi-printer-fill me-2"></i>
                    Nota Crédito registrada. Puedes imprimir el comprobante ahora:
                </div>
                <div class="d-flex gap-2">
                    <a href="{{ route('sale-returns.print-receipt', session('last_sale_return_id')) }}" target="_blank" class="btn btn-dark btn-sm fw-semibold rounded-pill px-3">
                        <i class="bi bi-receipt me-1"></i> Ticket 80 mm
                    </a>
                    <a href="{{ route('sale-returns.print-invoice', session('last_sale_return_id')) }}" target="_blank" class="btn btn-outline-dark btn-sm fw-semibold rounded-pill px-3">
                        <i class="bi bi-printer me-1"></i> Formato Carta
                    </a>
                </div>
            </div>
        @endif

        {{-- Métodos de Pago Aplicados --}}
        @if ($sale->payments->isNotEmpty())
            <div class="card card-custom p-4 mb-4">
                <h6 class="fw-bold mb-3"><i class="bi bi-wallet2 text-primary me-2"></i>{{ $sale->is_credit ? 'Abono Inicial Aplicado' : 'Distribución de Pagos' }}</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">Método</th>
                                <th>Referencia</th>
                                <th class="text-end">Monto Aplicado</th>
                                <th class="text-end">Efectivo Recibido</th>
                                <th class="text-end pe-3">Vuelto / Cambio</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sale->payments as $payment)
                                <tr>
                                    <td class="ps-3">
                                        <span class="fw-semibold">
                                            @switch($payment->method instanceof \App\Enums\PaymentMethod ? $payment->method->value : $payment->method)
                                                @case('cash') <i class="bi bi-cash text-success me-1"></i> Efectivo @break
                                                @case('transfer') <i class="bi bi-bank text-info me-1"></i> Transferencia @break
                                                @case('card') <i class="bi bi-credit-card text-primary me-1"></i> Tarjeta @break
                                                @default <i class="bi bi-three-dots text-secondary me-1"></i> Otro
                                            @endswitch
                                        </span>
                                    </td>
                                    <td>
                                        <span class="text-muted small">{{ $payment->reference ?: '—' }}</span>
                                    </td>
                                    <td class="text-end fw-semibold">${{ number_format($payment->amount, 0, ',', '.') }}</td>
                                    <td class="text-end text-muted">
                                        {{ $payment->cash_received !== null ? '$' . number_format($payment->cash_received, 0, ',', '.') : '—' }}
                                    </td>
                                    <td class="text-end pe-3 text-muted">
                                        {{ $payment->change_given !== null ? '$' . number_format($payment->change_given, 0, ',', '.') : '—' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- Totales --}}
        <div class="card card-custom p-4">
            <div class="row justify-content-end">
                <div class="col-md-5">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Subtotal</span>
                        <span class="fw-semibold">${{ number_format($sale->subtotal, 0, ',', '.') }}</span>
                    </div>
                    @if ($sale->discount > 0)
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">Descuento</span>
                            <span class="fw-semibold text-danger">
                                {{ number_format($sale->discount_percentage, 1) }}% (-${{ number_format($sale->discount, 0, ',', '.') }})
                            </span>
                        </div>
                    @endif
                    @if ($sale->delivery_fee > 0)
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">Domicilio / Flete</span>
                            <span class="fw-semibold text-dark">
                                ${{ number_format($sale->delivery_fee, 0, ',', '.') }}
                            </span>
                        </div>
                    @endif
                    @if (($sale->service_fee ?? 0) > 0)
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">Servicio / Propina</span>
                            <span class="fw-semibold text-dark">
                                ${{ number_format($sale->service_fee, 0, ',', '.') }}
                            </span>
                        </div>
                    @endif
                    @if (($sale->tax_inc ?? 0) > 0)
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">Impuesto al Consumo (INC 8%)</span>
                            <span class="fw-semibold text-dark">
                                ${{ number_format($sale->tax_inc, 0, ',', '.') }}
                            </span>
                        </div>
                    @endif
                    @if ($showVatBreakdown)
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">Base Gravable</span>
                            <span class="fw-semibold text-dark">
                                ${{ $fmtCop($sale->tax_base ?? 0) }}
                            </span>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">IVA</span>
                            <span class="fw-semibold text-primary">
                                ${{ $fmtCop($sale->tax_iva ?? 0) }}
                            </span>
                        </div>
                    @endif
                    <hr>
                    <div class="d-flex justify-content-between">
                        <span class="fw-bold fs-5">{{ $showVatBreakdown ? 'Total a Pagar' : 'Total' }}</span>
                        <span class="fw-bold fs-5 text-primary">${{ $fmtCop($sale->total) }}</span>
                    </div>
                    @if ($sale->is_credit)
                        <div class="mt-2 pt-2 border-top">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">Total Abonado</span>
                                <span class="fw-semibold text-success font-monospace">${{ $fmtCop($sale->paid_amount ?? 0) }}</span>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span class="fw-bold text-dark">Saldo Pendiente</span>
                                <span class="fw-bold font-monospace fs-5 {{ (float) ($sale->balance ?? 0) > 0 ? 'text-danger' : 'text-success' }}">${{ $fmtCop($sale->balance ?? 0) }}</span>
                            </div>
                        </div>
                    @endif
                    @if ($showVatBreakdown)
                        @php $ivaBreakdown = $sale->ivaBreakdownByRate(); @endphp
                        @if (!empty($ivaBreakdown))
                            <div class="mt-3 pt-3 border-top">
                                <div class="small fw-bold text-uppercase text-muted mb-2">Resumen Tributario (IVA)</div>
                                <table class="table table-sm table-bordered mb-0 small">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Tarifa</th>
                                            <th class="text-end">Base</th>
                                            <th class="text-end">IVA</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($ivaBreakdown as $vatRow)
                                            <tr>
                                                <td class="fw-semibold">{{ $vatRow['label'] }}</td>
                                                <td class="text-end font-monospace">${{ $fmtCop($vatRow['base_amount']) }}</td>
                                                <td class="text-end font-monospace">${{ $fmtCop($vatRow['tax_amount']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    @endif
                </div>
            </div>
        </div>

        @if ($sale->is_credit)
            {{-- Historial de Abonos de la Factura --}}
            <div class="card card-custom p-4 mt-4">
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <h6 class="fw-bold mb-0"><i class="bi bi-journal-check text-success me-2"></i>Historial de Abonos de esta Factura</h6>
                    @if ($sale->customer)
                        <a href="{{ route('receivables.customer', $sale->customer) }}" class="btn btn-sm btn-outline-primary rounded-pill px-3">
                            Ver Cartera del Cliente
                        </a>
                    @endif
                </div>
                @if ($sale->creditPayments->isNotEmpty())
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="bg-light">
                                <tr>
                                    <th class="ps-3">Recibo</th>
                                    <th>Fecha</th>
                                    <th>Método</th>
                                    <th>Cajero</th>
                                    <th class="text-end">Valor</th>
                                    <th class="text-center">Estado</th>
                                    <th class="text-end pe-3">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($sale->creditPayments as $cp)
                                    <tr>
                                        <td class="ps-3 font-monospace fw-semibold">{{ $cp->receipt_number }}</td>
                                        <td class="small">{{ $cp->payment_date->format('d/m/Y H:i') }}</td>
                                        <td class="small">
                                            {{ $cp->paymentSummaryLabel() }}
                                        </td>
                                        <td class="small">{{ $cp->user?->name ?? 'N/A' }}</td>
                                        <td class="text-end font-monospace fw-bold {{ $cp->status === 'cancelled' ? 'text-muted text-decoration-line-through' : 'text-success' }}">
                                            ${{ number_format($cp->amount, 0, ',', '.') }}
                                        </td>
                                        <td class="text-center">
                                            @if ($cp->status === 'completed')
                                                <span class="badge bg-success-subtle text-success rounded-pill">Aplicado</span>
                                            @else
                                                <span class="badge bg-danger-subtle text-danger rounded-pill">Anulado</span>
                                            @endif
                                        </td>
                                        <td class="text-end pe-3">
                                            <div class="d-inline-flex gap-1">
                                                <a href="{{ route('receivables.payments.print-receipt', $cp) }}" target="_blank" class="btn btn-sm btn-outline-secondary rounded-pill" title="Imprimir recibo 80 mm">
                                                    <i class="bi bi-printer"></i>
                                                </a>
                                                @if ($cp->status === 'completed' && auth()->user()->isCurrentAdmin())
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline-danger rounded-pill btn-open-cancel-abono"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#cancelAbonoModal"
                                                            data-action="{{ route('receivables.payments.destroy', $cp) }}"
                                                            data-receipt="{{ $cp->receipt_number }}"
                                                            data-amount="${{ number_format($cp->amount, 0, ',', '.') }}"
                                                            title="Anular abono">
                                                        <i class="bi bi-x-circle"></i>
                                                    </button>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-muted small mb-0">No se han registrado abonos posteriores a la creación de esta factura.</p>
                @endif
            </div>
        @endif

        @if ($sale->returns && $sale->returns->isNotEmpty())
            {{-- Historial de Devoluciones y Cambios (Notas Crédito) --}}
            <div class="card card-custom p-4 mt-4">
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <h6 class="fw-bold mb-0"><i class="bi bi-arrow-return-left text-danger me-2"></i>Historial de Devoluciones y Cambios (Notas Crédito)</h6>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">Nota Crédito</th>
                                <th>Fecha</th>
                                <th>Tipo</th>
                                <th>Motivo</th>
                                <th class="text-end">Devuelto</th>
                                <th class="text-end">Liquidación</th>
                                <th class="text-end pe-3">Imprimir</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sale->returns as $ret)
                                <tr>
                                    <td class="ps-3 font-monospace fw-bold text-danger">{{ $ret->return_number }}</td>
                                    <td class="small">{{ $ret->return_date->format('d/m/Y H:i') }}</td>
                                    <td class="small">
                                        <span class="badge {{ $ret->type === 'exchange' ? 'bg-info-subtle text-info-emphasis' : 'bg-danger-subtle text-danger' }} border rounded-pill">
                                            {{ $ret->type === 'exchange' ? 'Cambio' : 'Devolución' }}
                                        </span>
                                    </td>
                                    <td class="small text-muted">{{ $ret->reason }}</td>
                                    <td class="text-end font-monospace">${{ number_format($ret->returned_total, 0, ',', '.') }}</td>
                                    <td class="text-end font-monospace small">
                                        @if ((float) $ret->refund_amount > 0)
                                            <span class="text-danger">-${{ number_format($ret->refund_amount, 0, ',', '.') }} ({{ $ret->refund_method_label }})</span>
                                        @elseif ((float) $ret->additional_payment_amount > 0)
                                            <span class="text-success">+${{ number_format($ret->additional_payment_amount, 0, ',', '.') }} ({{ $ret->additionalPaymentSummaryLabel() }})</span>
                                            @if ($ret->payments && $ret->payments->isNotEmpty())
                                                <div class="text-muted" style="font-size: 0.72rem;">
                                                    @foreach ($ret->payments as $rp)
                                                        <div>
                                                            {{ $rp->method_label }}{{ $rp->reference ? " ({$rp->reference})" : '' }}: ${{ number_format($rp->amount, 0, ',', '.') }}
                                                            @if (($rp->method instanceof \App\Enums\PaymentMethod ? $rp->method->value : $rp->method) === 'cash' && $rp->cash_received !== null)
                                                                (Rec. ${{ number_format($rp->cash_received, 0, ',', '.') }} / Cambio ${{ number_format($rp->change_given ?? 0, 0, ',', '.') }})
                                                            @endif
                                                        </div>
                                                    @endforeach
                                                </div>
                                            @endif
                                        @elseif ((float) $ret->credit_offset_amount > 0)
                                            <span class="text-primary">Cartera -${{ number_format($ret->credit_offset_amount, 0, ',', '.') }}</span>
                                        @else
                                            <span class="text-muted">$0</span>
                                        @endif
                                    </td>
                                    <td class="text-end pe-3">
                                        <div class="d-inline-flex gap-1">
                                            <a href="{{ route('sale-returns.print-receipt', $ret) }}" target="_blank" class="btn btn-sm btn-outline-secondary rounded-pill" title="Ticket 80 mm">
                                                <i class="bi bi-receipt"></i>
                                            </a>
                                            <a href="{{ route('sale-returns.print-invoice', $ret) }}" target="_blank" class="btn btn-sm btn-outline-primary rounded-pill" title="Nota Crédito Carta">
                                                <i class="bi bi-printer"></i>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</div>

@if ($sale->is_credit && $sale->status === 'completed' && (float) ($sale->balance ?? 0) > 0)
    @include('receivables.partials.abono-modal')
@endif
@if ($sale->is_credit && auth()->user()?->isCurrentAdmin())
    @include('receivables.partials.cancel-abono-modal')
@endif

@can('delete', $sale)
{{-- Modal Corporativo de Anulación de Venta --}}
<div class="modal fade" id="cancelSaleModal" tabindex="-1" aria-labelledby="cancelSaleModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4 overflow-hidden">
            <div class="modal-header bg-danger text-white py-3 px-4">
                <h5 class="modal-title fw-bold d-flex align-items-center" id="cancelSaleModalLabel">
                    <i class="bi bi-x-circle-fill me-2 fs-5"></i> Anular Venta
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 text-center">
                <div class="text-danger mb-3">
                    <i class="bi bi-exclamation-triangle-fill display-4"></i>
                </div>
                <h5 class="fw-bold text-dark mb-2">¿Estás seguro de anular esta venta?</h5>
                <div class="alert alert-light border rounded-3 p-3 text-start small mb-3">
                    <div class="mb-1">
                        <span class="text-muted">Comprobante:</span>
                        <strong class="text-dark">{{ $sale->invoice_number }}</strong>
                    </div>
                    <div class="mb-1">
                        <span class="text-muted">Total:</span>
                        <strong class="text-dark">${{ number_format($sale->total, 0, ',', '.') }}</strong>
                    </div>
                    <div>
                        <span class="text-muted">Cliente:</span>
                        <strong class="text-dark">{{ $sale->display_customer_name }}</strong>
                    </div>
                </div>
                <div class="alert alert-warning border-0 small mb-0 text-start">
                    <i class="bi bi-info-circle me-1"></i>
                    El stock de los productos vendidos será reintegrado automáticamente al inventario. Esta acción no se puede deshacer.
                </div>
            </div>
            <div class="modal-footer bg-light px-4 py-3 justify-content-end gap-2 border-0">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">
                    Cancelar
                </button>
                <form method="POST" action="{{ route('sales.destroy', $sale) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold">
                        <i class="bi bi-x-circle me-1"></i> Sí, Anular Venta
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
@endcan
@endsection

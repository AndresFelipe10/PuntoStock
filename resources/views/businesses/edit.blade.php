@extends('layouts.app')

@section('title', 'Mi Negocio')

@section('content')
<div class="row justify-content-center">
    <div class="col-lg-7">
        <div class="card card-custom p-4 p-md-5 bg-white">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h3 class="fw-bold mb-1">Mi Negocio</h3>
                    <p class="text-muted small mb-0">Gestiona los datos comerciales de tu emprendimiento.</p>
                </div>
                <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-left me-1"></i> Dashboard
                </a>
            </div>

            @if ($errors->any())
                <div class="alert alert-danger mb-4 py-2 px-3 small rounded-3">
                    <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle-fill me-1"></i> Corrige los siguientes errores:</div>
                    <ul class="mb-0 ps-3">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('businesses.update') }}" novalidate>
                @csrf
                @method('PUT')

                <div class="mb-3">
                    <label for="name" class="form-label small fw-semibold text-secondary">Nombre comercial del negocio <span class="text-danger">*</span></label>
                    <input type="text" 
                           class="form-control @error('name') is-invalid @enderror" 
                           id="name" 
                           name="name" 
                           value="{{ old('name', $business->name) }}" 
                           required 
                           autofocus>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label for="nit" class="form-label small fw-semibold text-secondary">NIT / Identificación Tributaria</label>
                        <input type="text" 
                               class="form-control @error('nit') is-invalid @enderror" 
                               id="nit" 
                               name="nit" 
                               value="{{ old('nit', $business->nit) }}">
                    </div>

                    <div class="col-md-6">
                        <label for="phone" class="form-label small fw-semibold text-secondary">Teléfono / WhatsApp</label>
                        <input type="text" 
                               class="form-control @error('phone') is-invalid @enderror" 
                               id="phone" 
                               name="phone" 
                               value="{{ old('phone', $business->phone) }}">
                    </div>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label for="email" class="form-label small fw-semibold text-secondary">Correo Electrónico</label>
                        <input type="email" 
                               class="form-control @error('email') is-invalid @enderror" 
                               id="email" 
                               name="email" 
                               value="{{ old('email', $business->email) }}">
                    </div>

                    <div class="col-md-6">
                        <label for="address" class="form-label small fw-semibold text-secondary">Dirección</label>
                        <input type="text" 
                               class="form-control @error('address') is-invalid @enderror" 
                               id="address" 
                               name="address" 
                               value="{{ old('address', $business->address) }}">
                    </div>
                </div>

                @if ($business->isRetail())
                    @php
                        $vatEnabled = (bool) old('tax_enabled', $business->tax_enabled);
                        $currentDefaultRate = (int) round((float) old('default_tax_rate', $business->default_tax_rate ?? 19));
                        $currentTaxIncluded = (bool) old('tax_included', $business->tax_included ?? true);
                    @endphp
                    <div class="card border border-primary-subtle rounded-3 p-3 mb-4 bg-white shadow-sm">
                        <div class="d-flex align-items-center justify-content-between gap-3">
                            <div>
                                <div class="fw-bold text-dark mb-1">
                                    <i class="bi bi-percent text-primary me-1"></i> Configuración Tributaria (IVA)
                                </div>
                                <label class="form-check-label fw-semibold text-secondary small d-block mb-1" for="tax_enabled" style="cursor: pointer;">
                                    Responsable de IVA / Discriminar IVA en ventas
                                </label>
                                <div class="text-muted small">
                                    Actívalo si tu comercio declara IVA. Si eres No Responsable de IVA, mantenlo desactivado.
                                </div>
                            </div>
                            <div class="form-check form-switch m-0 flex-shrink-0">
                                <input type="hidden" name="tax_enabled" value="0">
                                <input class="form-check-input" type="checkbox" role="switch" id="tax_enabled" name="tax_enabled" value="1" {{ $vatEnabled ? 'checked' : '' }} style="width: 2.8em; height: 1.5em; cursor: pointer;">
                            </div>
                        </div>

                        <div id="vat_config_panel" class="mt-3 pt-3 border-top {{ $vatEnabled ? '' : 'd-none' }}">
                            <div class="row g-3 mb-3">
                                <div class="col-12 col-md-6">
                                    <label for="default_tax_rate" class="form-label small fw-semibold text-secondary">Tarifa de IVA por defecto</label>
                                    <select class="form-select @error('default_tax_rate') is-invalid @enderror" id="default_tax_rate" name="default_tax_rate">
                                        <option value="19" {{ $currentDefaultRate === 19 ? 'selected' : '' }}>19% — Tarifa General</option>
                                        <option value="5" {{ $currentDefaultRate === 5 ? 'selected' : '' }}>5% — Tarifa Reducida</option>
                                        <option value="0" {{ $currentDefaultRate === 0 ? 'selected' : '' }}>0% — Exento / Excluido</option>
                                    </select>
                                    @error('default_tax_rate')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>

                            <div>
                                <label class="form-label small fw-semibold text-secondary d-block mb-2">Modo de precios del catálogo</label>
                                <div class="row g-2">
                                    <div class="col-12 col-md-6">
                                        <label class="border rounded-3 p-3 bg-light bg-opacity-50 d-flex align-items-start gap-2 h-100" for="tax_included_1" style="cursor: pointer;">
                                            <input class="form-check-input mt-1 flex-shrink-0" type="radio" name="tax_included" id="tax_included_1" value="1" {{ $currentTaxIncluded ? 'checked' : '' }}>
                                            <span>
                                                <strong class="d-block small text-dark">IVA incluido en el precio de venta (Recomendado)</strong>
                                                <small class="text-muted d-block mt-1">Ej: precio $100.000 &rarr; Base $84.034 + IVA $15.966 = $100.000.</small>
                                            </span>
                                        </label>
                                    </div>
                                    <div class="col-12 col-md-6">
                                        <label class="border rounded-3 p-3 bg-light bg-opacity-50 d-flex align-items-start gap-2 h-100" for="tax_included_0" style="cursor: pointer;">
                                            <input class="form-check-input mt-1 flex-shrink-0" type="radio" name="tax_included" id="tax_included_0" value="0" {{ !$currentTaxIncluded ? 'checked' : '' }}>
                                            <span>
                                                <strong class="d-block small text-dark">Precio base + IVA adicional</strong>
                                                <small class="text-muted d-block mt-1">Ej: precio $100.000 &rarr; Base $100.000 + IVA $19.000 = $119.000.</small>
                                            </span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @endif

                <div class="card border border-light-subtle rounded-3 p-3 mb-4 bg-light bg-opacity-50">
                    <div class="form-check form-switch d-flex align-items-center justify-content-between p-0 mb-0">
                        <div>
                            <label class="form-check-label fw-bold text-dark mb-1 d-block" for="nightly_report_enabled" style="cursor: pointer;">
                                <i class="bi bi-moon-stars-fill text-primary me-1"></i> Resumen Nocturno Automatizado (Asistente IA)
                            </label>
                            <div class="text-muted small">
                                Recibe todos los días a las 11:30 PM un resumen ejecutivo por correo electrónico con las ventas del día, recaudos y alertas de inventario crítico.
                            </div>
                        </div>
                        <input type="hidden" name="nightly_report_enabled" value="0">
                        <input class="form-check-input ms-3" type="checkbox" role="switch" id="nightly_report_enabled" name="nightly_report_enabled" value="1" {{ old('nightly_report_enabled', $business->nightly_report_enabled) ? 'checked' : '' }} style="width: 2.8em; height: 1.5em; cursor: pointer;">
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary px-4 rounded-3">Cancelar</a>
                    <button type="submit" class="btn btn-primary px-4 rounded-3 fw-semibold">
                        <i class="bi bi-save me-1"></i> Guardar Cambios
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

@if ($business->isRetail())
<script>
document.addEventListener('DOMContentLoaded', function () {
    const taxSwitch = document.getElementById('tax_enabled');
    const vatPanel = document.getElementById('vat_config_panel');
    if (taxSwitch && vatPanel) {
        taxSwitch.addEventListener('change', function () {
            if (this.checked) {
                vatPanel.classList.remove('d-none');
            } else {
                vatPanel.classList.add('d-none');
            }
        });
    }
});
</script>
@endif
@endsection

@php
    $withAddress = $withAddress ?? false;
@endphp

{{-- Modal Estandarizado de Creación Rápida de Cliente --}}
<div class="modal fade" id="quickCustomerModal" tabindex="-1" aria-labelledby="quickCustomerModalLabel" aria-hidden="true" style="z-index: 1065;">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content rounded-4 border-0 shadow">
            <div class="modal-header border-bottom">
                <h5 class="modal-title fw-bold" id="quickCustomerModalLabel">
                    <i class="bi bi-person-plus text-primary me-2"></i>Crear Cliente Rápido
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body p-4">
                <div id="quickCustomerErrors" class="alert alert-danger d-none small mb-3" role="alert"></div>

                <div class="mb-3">
                    <label for="quick_customer_name" class="form-label small fw-semibold text-muted">Nombre o Razón Social <span class="text-danger">*</span></label>
                    <input type="text" id="quick_customer_name" class="form-control" placeholder="Nombre completo o razón social" minlength="2" maxlength="100" autocomplete="off" required>
                    <div class="form-text small">Debe contener letras (no se permiten únicamente números).</div>
                </div>

                <div class="mb-3">
                    <label for="quick_customer_document" class="form-label small fw-semibold text-muted">Cédula o NIT <span class="text-muted">(opcional)</span></label>
                    <input type="text" id="quick_customer_document" class="form-control font-monospace" placeholder="Ej: 1144001234 o 900123456-1" minlength="5" maxlength="15" inputmode="numeric" autocomplete="off">
                    <div class="form-text small">Solo dígitos (5-15) y guión opcional con dígito de verificación.</div>
                </div>

                <div class="mb-3">
                    <label for="quick_customer_phone" class="form-label small fw-semibold text-muted">Teléfono / WhatsApp <span class="text-muted">(opcional)</span></label>
                    <input type="tel" id="quick_customer_phone" class="form-control font-monospace" placeholder="Ej: 3151234567" minlength="7" maxlength="15" inputmode="tel" autocomplete="off">
                    <div class="form-text small">Solo números y símbolos telefónicos (+, -).</div>
                </div>

                @if ($withAddress)
                    <div class="mb-3">
                        <label for="quick_customer_address" class="form-label small fw-semibold text-muted">Dirección <span class="text-muted">(opcional)</span></label>
                        <input type="text" id="quick_customer_address" class="form-control" placeholder="Ej: Cra 100 # 15-20, Apto 302" minlength="5" maxlength="150" autocomplete="off">
                    </div>
                @endif

                <div class="mb-3">
                    <label for="quick_customer_email" class="form-label small fw-semibold text-muted">Correo Electrónico <span class="text-muted">(opcional)</span></label>
                    <input type="email" id="quick_customer_email" class="form-control" placeholder="cliente@ejemplo.com" autocomplete="off">
                </div>
            </div>
            <div class="modal-footer border-top bg-light">
                <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" data-bs-dismiss="modal" style="min-height: 38px;">Cancelar</button>
                <button type="button" id="btn_save_quick_customer" class="btn btn-primary btn-sm rounded-pill px-4 fw-semibold" style="min-height: 38px;">
                    <i class="bi bi-save me-1"></i> Guardar Cliente
                </button>
            </div>
        </div>
    </div>
</div>

@once
<script>
(function () {
    if (window.initQuickCustomerModal) {
        return;
    }

    window.initQuickCustomerModal = function (options) {
        const opts = options || {};
        const storeUrl = opts.storeUrl || @json(route('customers.store'));
        const onSuccess = typeof opts.onSuccess === 'function' ? opts.onSuccess : function () {};

        const modalEl = document.getElementById('quickCustomerModal');
        const saveBtn = document.getElementById('btn_save_quick_customer');
        const errorsBox = document.getElementById('quickCustomerErrors');
        const nameInput = document.getElementById('quick_customer_name');
        const docInput = document.getElementById('quick_customer_document');
        const phoneInput = document.getElementById('quick_customer_phone');
        const addressInput = document.getElementById('quick_customer_address');
        const emailInput = document.getElementById('quick_customer_email');

        if (!modalEl || !saveBtn || modalEl.dataset.quickModalBound === '1') {
            return null;
        }
        modalEl.dataset.quickModalBound = '1';

        const defaultSaveHtml = saveBtn.innerHTML;
        const fieldMap = {
            name: nameInput,
            document: docInput,
            phone: phoneInput,
            address: addressInput,
            email: emailInput
        };

        function clearErrors() {
            if (errorsBox) {
                errorsBox.classList.add('d-none');
                errorsBox.innerHTML = '';
            }
            Object.values(fieldMap).forEach(function (inputEl) {
                if (inputEl) {
                    inputEl.classList.remove('is-invalid');
                }
            });
        }

        function resetInputs() {
            Object.values(fieldMap).forEach(function (inputEl) {
                if (inputEl) {
                    inputEl.value = '';
                }
            });
        }

        function renderErrors(data) {
            if (!errorsBox) {
                return;
            }
            const ul = document.createElement('ul');
            ul.className = 'mb-0 ps-3';

            if (data && data.errors && typeof data.errors === 'object') {
                Object.entries(data.errors).forEach(function (entry) {
                    const fieldKey = entry[0];
                    const errArr = Array.isArray(entry[1]) ? entry[1] : [String(entry[1])];
                    if (fieldMap[fieldKey]) {
                        fieldMap[fieldKey].classList.add('is-invalid');
                    }
                    errArr.forEach(function (errText) {
                        const li = document.createElement('li');
                        li.textContent = errText;
                        ul.appendChild(li);
                    });
                });
            } else if (data && data.message) {
                const li = document.createElement('li');
                li.textContent = data.message;
                ul.appendChild(li);
            } else {
                const li = document.createElement('li');
                li.textContent = 'No fue posible guardar el cliente. Verifica los datos ingresados.';
                ul.appendChild(li);
            }

            errorsBox.innerHTML = '';
            errorsBox.appendChild(ul);
            errorsBox.classList.remove('d-none');
        }

        if (docInput) {
            docInput.addEventListener('input', function () {
                let val = this.value.replace(/[^0-9-]/g, '');
                const parts = val.split('-');
                if (parts.length > 2) {
                    val = parts[0] + '-' + parts.slice(1).join('');
                }
                this.value = val;
            });
        }

        if (phoneInput) {
            phoneInput.addEventListener('input', function () {
                this.value = this.value.replace(/[^\d\s+\-()]/g, '');
            });
        }

        Object.values(fieldMap).forEach(function (inputEl) {
            if (!inputEl) {
                return;
            }
            inputEl.addEventListener('input', function () {
                this.classList.remove('is-invalid');
            });
            inputEl.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.keyCode === 13) {
                    e.preventDefault();
                    saveBtn.click();
                }
            });
        });

        modalEl.addEventListener('show.bs.modal', function () {
            clearErrors();
        });

        modalEl.addEventListener('shown.bs.modal', function () {
            if (nameInput) {
                nameInput.focus();
            }
        });

        saveBtn.addEventListener('click', function () {
            if (saveBtn.disabled) {
                return;
            }

            clearErrors();

            const docVal = (docInput ? docInput.value : '').trim();
            const nameVal = (nameInput ? nameInput.value : '').trim();
            const phoneVal = (phoneInput ? phoneInput.value : '').trim();
            const addressVal = (addressInput ? addressInput.value : '').trim();
            const emailVal = (emailInput ? emailInput.value : '').trim();

            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                || document.querySelector('input[name="_token"]')?.value
                || opts.csrfToken
                || @json(csrf_token());

            const payload = {
                document: docVal || null,
                name: nameVal,
                phone: phoneVal || null,
                email: emailVal || null,
                is_active: true
            };
            if (addressInput) {
                payload.address = addressVal || null;
            }

            saveBtn.disabled = true;
            saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Guardando...';

            fetch(storeUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify(payload)
            })
            .then(async function (response) {
                let data = {};
                try {
                    data = await response.json();
                } catch (_) {
                    data = {};
                }

                saveBtn.disabled = false;
                saveBtn.innerHTML = defaultSaveHtml;

                if (!response.ok) {
                    renderErrors(data);
                    return;
                }

                resetInputs();
                clearErrors();

                if (typeof bootstrap !== 'undefined') {
                    const modalInstance = bootstrap.Modal.getOrCreateInstance(modalEl);
                    if (modalInstance) {
                        modalInstance.hide();
                    }
                }

                onSuccess(data);
            })
            .catch(function () {
                saveBtn.disabled = false;
                saveBtn.innerHTML = defaultSaveHtml;
                if (errorsBox) {
                    const p = document.createElement('p');
                    p.className = 'mb-0';
                    p.textContent = 'Ocurrió un error al procesar la solicitud. Intente nuevamente.';
                    errorsBox.innerHTML = '';
                    errorsBox.appendChild(p);
                    errorsBox.classList.remove('d-none');
                }
            });
        });

        return {
            clearErrors: clearErrors,
            resetInputs: resetInputs,
            openWithPrefill: function (queryText) {
                resetInputs();
                clearErrors();
                if (queryText) {
                    if (/^[0-9-]+$/.test(queryText) && docInput) {
                        docInput.value = queryText;
                    } else if (nameInput) {
                        nameInput.value = queryText;
                    }
                }
                if (typeof bootstrap !== 'undefined') {
                    bootstrap.Modal.getOrCreateInstance(modalEl).show();
                }
            }
        };
    };
})();
</script>
@endonce

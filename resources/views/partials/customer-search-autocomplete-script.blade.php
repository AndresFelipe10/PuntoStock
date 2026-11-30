@once
<style>
    .customer-search-dropdown {
        z-index: 1060 !important;
        max-height: 260px;
        overflow-y: auto;
        -webkit-overflow-scrolling: touch;
        overscroll-behavior: contain;
        background-color: #ffffff;
    }

    .customer-search-dropdown .customer-result-item {
        min-height: 44px;
        padding: 10px 12px;
        touch-action: manipulation;
        transition: background-color 0.12s ease;
    }

    .customer-search-dropdown .customer-result-item.active {
        background-color: #1B2A49 !important;
        border-color: #1B2A49 !important;
        color: #ffffff !important;
    }

    .customer-search-dropdown .customer-result-item.active .customer-item-name,
    .customer-search-dropdown .customer-result-item.active .customer-item-meta,
    .customer-search-dropdown .customer-result-item.active .text-dark,
    .customer-search-dropdown .customer-result-item.active .text-muted {
        color: rgba(255, 255, 255, 0.92) !important;
    }

    .customer-search-dropdown .customer-result-item.active .badge {
        background-color: rgba(255, 255, 255, 0.18) !important;
        color: #ffffff !important;
        border-color: rgba(255, 255, 255, 0.35) !important;
    }

    .customer-search-dropdown .customer-quick-create-btn {
        min-height: 44px;
        padding: 10px 12px;
        touch-action: manipulation;
    }
</style>
<script>
(function () {
    if (window.initCustomerSearchAutocomplete) {
        return;
    }

    window.initCustomerSearchAutocomplete = function (options) {
        const input = options && options.input;
        const resultsContainer = options && options.resultsContainer;
        const searchUrl = (options && options.searchUrl) || '/customers/search';

        if (!input || !resultsContainer) {
            return null;
        }

        const debounceMs = Number.isFinite(options.debounceMs) ? options.debounceMs : 180;
        const showAddress = Boolean(options.showAddress);
        const onSelect = typeof options.onSelect === 'function' ? options.onSelect : function () {};
        const onEmptySubmit = typeof options.onEmptySubmit === 'function' ? options.onEmptySubmit : null;
        const onQuickCreate = typeof options.onQuickCreate === 'function' ? options.onQuickCreate : null;

        resultsContainer.classList.add('customer-search-dropdown');
        resultsContainer.setAttribute('role', 'listbox');

        let initialCache = null;
        const queryCache = new Map();
        let activeAbort = null;
        let debounceTimer = null;
        let blurTimer = null;
        let highlightedIndex = -1;
        let pointerInteracting = false;
        let suppressNextFocusOpen = false;
        let lastQuery = '';
        let requestSeq = 0;

        function closeDropdown() {
            resultsContainer.classList.add('d-none');
            highlightedIndex = -1;
        }

        function updateHighlight() {
            const items = resultsContainer.querySelectorAll('button.customer-result-item');
            items.forEach(function (item, idx) {
                const isActive = idx === highlightedIndex;
                item.classList.toggle('active', isActive);
                item.setAttribute('aria-selected', isActive ? 'true' : 'false');
                if (isActive) {
                    item.scrollIntoView({ block: 'nearest' });
                }
            });
        }

        function renderLoading() {
            resultsContainer.innerHTML = '';
            highlightedIndex = -1;

            const loadingRow = document.createElement('div');
            loadingRow.className = 'list-group-item text-muted small d-flex align-items-center gap-2 py-2 px-3';
            loadingRow.style.minHeight = '44px';

            const spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm text-primary';
            spinner.setAttribute('role', 'status');
            spinner.setAttribute('aria-hidden', 'true');

            const textSpan = document.createElement('span');
            textSpan.textContent = 'Cargando clientes...';

            loadingRow.appendChild(spinner);
            loadingRow.appendChild(textSpan);
            resultsContainer.appendChild(loadingRow);
            resultsContainer.classList.remove('d-none');
        }

        function renderEmpty(queryText, errorMessage) {
            resultsContainer.innerHTML = '';
            highlightedIndex = -1;

            const emptyRow = document.createElement('div');
            emptyRow.className = 'list-group-item text-muted small py-2 px-3';
            emptyRow.textContent = errorMessage
                || (queryText === '' ? 'No hay clientes registrados aún.' : 'Sin coincidencias');
            resultsContainer.appendChild(emptyRow);

            if (!errorMessage && onQuickCreate) {
                const quickBtn = document.createElement('button');
                quickBtn.type = 'button';
                quickBtn.className = 'list-group-item list-group-item-action text-primary fw-semibold d-flex align-items-center gap-2 customer-quick-create-btn';

                const icon = document.createElement('i');
                icon.className = 'bi bi-person-plus-fill';
                const label = document.createElement('span');
                label.textContent = '+ Crear cliente rápido';

                quickBtn.appendChild(icon);
                quickBtn.appendChild(label);

                quickBtn.addEventListener('mousedown', function (e) {
                    e.preventDefault();
                });

                quickBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    closeDropdown();
                    onQuickCreate(queryText);
                });

                resultsContainer.appendChild(quickBtn);
            }

            resultsContainer.classList.remove('d-none');
        }

        function selectCustomerItem(cust) {
            suppressNextFocusOpen = true;
            setTimeout(function () {
                suppressNextFocusOpen = false;
            }, 220);
            closeDropdown();
            onSelect(cust);
        }

        function renderResults(list, queryText) {
            resultsContainer.innerHTML = '';
            highlightedIndex = -1;

            if (!Array.isArray(list) || list.length === 0) {
                renderEmpty(queryText, null);
                return;
            }

            list.forEach(function (cust, idx) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'list-group-item list-group-item-action text-start border-bottom customer-result-item';
                btn.setAttribute('role', 'option');
                btn.setAttribute('aria-selected', 'false');
                btn.dataset.index = String(idx);

                const topRow = document.createElement('div');
                topRow.className = 'd-flex justify-content-between align-items-center gap-2';

                const nameSpan = document.createElement('span');
                nameSpan.className = 'fw-semibold text-dark text-truncate customer-item-name';
                nameSpan.textContent = cust.name || '';
                topRow.appendChild(nameSpan);

                if (cust.phone) {
                    const phoneBadge = document.createElement('span');
                    phoneBadge.className = 'badge bg-light text-secondary border font-monospace flex-shrink-0';
                    phoneBadge.textContent = cust.phone;
                    topRow.appendChild(phoneBadge);
                }

                btn.appendChild(topRow);

                const metaParts = [];
                if (cust.document) {
                    metaParts.push('Doc: ' + cust.document);
                }
                if (showAddress && cust.address) {
                    metaParts.push(cust.address);
                } else if (!cust.phone && cust.email) {
                    metaParts.push(cust.email);
                }

                if (metaParts.length > 0) {
                    const metaDiv = document.createElement('div');
                    metaDiv.className = 'small text-muted text-truncate mt-1 customer-item-meta font-monospace';
                    metaDiv.textContent = metaParts.join(' · ');
                    btn.appendChild(metaDiv);
                }

                btn.addEventListener('mouseenter', function () {
                    highlightedIndex = idx;
                    updateHighlight();
                });

                // Prevent input blur before click finishes on desktop; keep touch scrolling smooth
                btn.addEventListener('mousedown', function (e) {
                    e.preventDefault();
                });

                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    selectCustomerItem(cust);
                });

                resultsContainer.appendChild(btn);
            });

            resultsContainer.classList.remove('d-none');
        }

        function fetchCustomers(queryText) {
            const normalizedKey = queryText.toLowerCase();

            if (queryText === '' && Array.isArray(initialCache)) {
                renderResults(initialCache, '');
                return;
            }
            if (queryText !== '' && queryCache.has(normalizedKey)) {
                renderResults(queryCache.get(normalizedKey), queryText);
                return;
            }

            if (activeAbort) {
                activeAbort.abort();
                activeAbort = null;
            }

            activeAbort = new AbortController();
            const currentSeq = ++requestSeq;
            renderLoading();

            const url = queryText === ''
                ? searchUrl + (searchUrl.indexOf('?') >= 0 ? '&' : '?') + 'q='
                : searchUrl + (searchUrl.indexOf('?') >= 0 ? '&' : '?') + 'q=' + encodeURIComponent(queryText);

            fetch(url, {
                signal: activeAbort.signal,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
            })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.json();
            })
            .then(function (data) {
                if (currentSeq !== requestSeq) {
                    return;
                }
                activeAbort = null;
                const list = Array.isArray(data) ? data : [];
                if (queryText === '') {
                    initialCache = list;
                } else {
                    queryCache.set(normalizedKey, list);
                }
                renderResults(list, queryText);
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') {
                    return;
                }
                if (currentSeq === requestSeq) {
                    activeAbort = null;
                    renderEmpty(queryText, 'No fue posible cargar clientes.');
                }
            });
        }

        function triggerSearch(queryText, immediate) {
            lastQuery = queryText;
            clearTimeout(debounceTimer);

            if (immediate) {
                fetchCustomers(queryText);
                return;
            }

            const normalizedKey = queryText.toLowerCase();
            if ((queryText === '' && Array.isArray(initialCache)) || (queryText !== '' && queryCache.has(normalizedKey))) {
                fetchCustomers(queryText);
                return;
            }

            debounceTimer = setTimeout(function () {
                fetchCustomers(queryText);
            }, debounceMs);
        }

        input.addEventListener('focus', function () {
            clearTimeout(blurTimer);
            if (suppressNextFocusOpen) {
                suppressNextFocusOpen = false;
                return;
            }
            triggerSearch(input.value.trim(), true);
        });

        input.addEventListener('click', function () {
            clearTimeout(blurTimer);
            if (resultsContainer.classList.contains('d-none')) {
                triggerSearch(input.value.trim(), true);
            }
        });

        input.addEventListener('input', function () {
            clearTimeout(blurTimer);
            const q = input.value.trim();
            highlightedIndex = -1;
            triggerSearch(q, q === '');
        });

        input.addEventListener('keydown', function (e) {
            const items = resultsContainer.querySelectorAll('button.customer-result-item');
            const isVisible = !resultsContainer.classList.contains('d-none');

            if (e.key === 'Enter' || e.keyCode === 13) {
                e.preventDefault();
                if (isVisible && items.length > 0) {
                    const targetBtn = (highlightedIndex >= 0 && items[highlightedIndex])
                        ? items[highlightedIndex]
                        : items[0];
                    if (targetBtn) {
                        targetBtn.click();
                    }
                } else if (!isVisible && onEmptySubmit) {
                    onEmptySubmit();
                } else if (isVisible && items.length === 0) {
                    const quickBtn = resultsContainer.querySelector('button.customer-quick-create-btn');
                    if (quickBtn) {
                        quickBtn.click();
                    }
                }
            } else if (e.key === 'ArrowDown' || e.keyCode === 40) {
                e.preventDefault();
                if (!isVisible) {
                    triggerSearch(input.value.trim(), true);
                    return;
                }
                if (items.length > 0) {
                    highlightedIndex = (highlightedIndex + 1) % items.length;
                    updateHighlight();
                }
            } else if (e.key === 'ArrowUp' || e.keyCode === 38) {
                if (isVisible && items.length > 0) {
                    e.preventDefault();
                    highlightedIndex = (highlightedIndex - 1 + items.length) % items.length;
                    updateHighlight();
                }
            } else if (e.key === 'Escape' || e.keyCode === 27) {
                closeDropdown();
            }
        });

        resultsContainer.addEventListener('pointerdown', function () {
            pointerInteracting = true;
            clearTimeout(blurTimer);
        });

        document.addEventListener('pointerup', function () {
            if (pointerInteracting) {
                setTimeout(function () {
                    pointerInteracting = false;
                }, 0);
            }
        });

        input.addEventListener('blur', function () {
            clearTimeout(blurTimer);
            blurTimer = setTimeout(function () {
                if (!pointerInteracting && document.activeElement !== input && !resultsContainer.contains(document.activeElement)) {
                    closeDropdown();
                }
            }, 160);
        });

        document.addEventListener('pointerdown', function (e) {
            if (!input.contains(e.target) && !resultsContainer.contains(e.target)) {
                closeDropdown();
            }
        });

        return {
            close: closeDropdown,
            open: function () {
                triggerSearch(input.value.trim(), true);
            },
            invalidateCache: function () {
                initialCache = null;
                queryCache.clear();
            },
            getLastQuery: function () {
                return lastQuery;
            }
        };
    };
})();
</script>
@endonce

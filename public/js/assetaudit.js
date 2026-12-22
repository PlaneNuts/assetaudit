/**
 * assetaudit plugin for GLPI
 *
 * Served from public/js/ as /plugins/assetaudit/js/assetaudit.js. No inline scripts or event
 * handlers anywhere in the plugin: everything is wired here through data-* attributes.
 */

/**
 * CSP-safe confirmation for buttons and links: <button data-assetaudit-confirm="Message">.
 * Core's data-glpi-confirm only exists from GLPI 11.0.15, so the plugin ships its own.
 */
document.addEventListener('click', (event) => {
    const element = event.target.closest('[data-assetaudit-confirm]');
    if (element === null) {
        return;
    }
    if (!window.confirm(element.getAttribute('data-assetaudit-confirm'))) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}, true);

/**
 * Start form: preview of the number of expected items (SPEC.md §9.2), from ajax/preview.php
 * (POST, CSRF token from GLPI's meta tag in the X-Glpi-Csrf-Token header). Display only: the
 * start POST validates everything again.
 */
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('assetaudit-start');
    const box  = document.getElementById('assetaudit-preview');
    if (form === null || box === null) {
        return;
    }

    const strings   = JSON.parse(form.dataset.strings);
    const tokenMeta = document.querySelector('meta[property="glpi:csrf_token"]');
    let timer       = null;
    let sequence    = 0;

    const update = () => {
        const types = Array.from(form.querySelectorAll('input[name="itemtypes[]"]:checked'));
        const entity = form.querySelector('[name="entities_id"]');
        if (types.length === 0 || entity === null || entity.value === '') {
            box.textContent = strings.choose;
            return;
        }

        const body = new URLSearchParams();
        body.append('entities_id', entity.value);
        if (form.querySelector('[name="include_subentities"]').checked) {
            body.append('include_subentities', '1');
        }
        types.forEach((type) => body.append('itemtypes[]', type.value));
        // Picked types of the ticked item types only (SPEC §15).
        types.forEach((type) => {
            const list = typeBoxes.get(type.value);
            if (list !== undefined) {
                list.querySelectorAll('input[type="checkbox"]:checked').forEach((input) => {
                    body.append(input.name, input.value);
                });
            }
        });

        const current = ++sequence;
        fetch(form.dataset.previewUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'X-Glpi-Csrf-Token': tokenMeta !== null ? tokenMeta.getAttribute('content') : '',
            },
            body,
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                return response.json();
            })
            .then((data) => {
                if (current === sequence) {
                    box.textContent = strings.expected.replace('%s', String(data.count));
                }
            })
            .catch(() => {
                if (current === sequence) {
                    box.textContent = strings.error;
                }
            });
    };

    // Type lists (SPEC §15): shown only under a ticked item type.
    const typeBoxes = new Map();
    form.querySelectorAll('[data-assetaudit-types-for]').forEach((box) => {
        typeBoxes.set(box.dataset.assetauditTypesFor, box);
    });
    const toggleTypes = () => {
        form.querySelectorAll('input[name="itemtypes[]"]').forEach((input) => {
            const box = typeBoxes.get(input.value);
            if (box !== undefined) {
                box.classList.toggle('d-none', !input.checked);
            }
        });
    };

    form.addEventListener('change', () => {
        toggleTypes();
        clearTimeout(timer);
        timer = setTimeout(update, 250);
    });
    toggleTypes();
    update();
});

/**
 * Count screen (SPEC.md §7 "Scan", §9.3): location, scan, manual search and the user's cart,
 * all through ajax/cart.php (POST, CSRF token from GLPI's meta tag in the X-Glpi-Csrf-Token
 * header). The cart lives on the server: every answer carries it and the table is rebuilt from
 * it, so a closed tab or another device loses nothing. Scans are queued so fast scanners keep
 * their order. Data is always inserted with textContent, never as HTML.
 */
document.addEventListener('DOMContentLoaded', () => {
    const card = document.getElementById('assetaudit-count');
    if (card === null) {
        return;
    }

    const location   = document.getElementById('assetaudit-location');
    const scan       = document.getElementById('assetaudit-scan');
    const search     = document.getElementById('assetaudit-search');
    const message    = document.getElementById('assetaudit-message');
    const choicesBox = document.getElementById('assetaudit-choices');
    const tbody      = document.getElementById('assetaudit-cart');
    const counter    = document.getElementById('assetaudit-cart-count');
    const submit     = document.getElementById('assetaudit-submit');
    if (location === null || tbody === null) {
        return;
    }

    const strings   = JSON.parse(card.dataset.strings);
    const tokenMeta = document.querySelector('meta[property="glpi:csrf_token"]');
    let queue       = Promise.resolve();
    let searchTimer = null;

    const post = (params) => {
        const body = new URLSearchParams();
        body.append('id', card.dataset.audit);
        Object.entries(params).forEach(([key, value]) => body.append(key, String(value)));
        return fetch(card.dataset.cartUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'X-Glpi-Csrf-Token': tokenMeta !== null ? tokenMeta.getAttribute('content') : '',
            },
            body,
        }).then((response) => {
            if (!response.ok) {
                throw new Error(String(response.status));
            }
            return response.json();
        });
    };

    // Requests run one after the other, in the order the user made them.
    const enqueue = (params) => {
        const run = queue.then(() => post(params));
        queue = run.catch(() => null);
        return run;
    };

    const showMessage = (text, kind) => {
        message.textContent = text || '';
        const classes = {
            error: 'text-danger fw-bold',
            warning: 'text-warning fw-bold',
            success: 'text-success',
            info: 'text-muted',
        };
        message.className = 'small ' + (classes[kind] || classes.info);
        scan.classList.toggle('is-invalid', kind === 'error');
    };

    const badge = (text, color) => {
        const span = document.createElement('span');
        span.className = 'badge me-1 bg-' + color + '-lt';
        span.textContent = text;
        return span;
    };

    const cell = (row, text) => {
        const td = document.createElement('td');
        td.textContent = text;
        row.appendChild(td);
        return td;
    };

    const render = (cart) => {
        if (!cart) {
            return;
        }
        if (String(cart.locations_id) !== location.value) {
            setLocationValue(String(cart.locations_id));
        }

        tbody.replaceChildren();
        if (cart.rows.length === 0) {
            const tr = document.createElement('tr');
            const td = cell(tr, strings.empty);
            td.colSpan = 9;
            td.className = 'text-muted';
            tbody.appendChild(tr);
        }
        cart.rows.forEach((item) => {
            const tr = document.createElement('tr');
            cell(tr, item.type);
            cell(tr, item.name);
            cell(tr, item.missing ? '' : String(item.items_id));
            cell(tr, item.serial);
            cell(tr, item.otherserial);
            cell(tr, item.location || '');
            const target = cell(tr, item.target || '');
            if (item.keep) {
                target.className = 'text-muted fst-italic';
            }
            const flags = cell(tr, '');
            if (item.method === 'manual') {
                flags.appendChild(badge(strings.manual, 'secondary'));
            }
            if (item.flags.counted) {
                flags.appendChild(badge(item.flags.counted, 'yellow'));
            }
            if (item.flags.unexpected) {
                flags.appendChild(badge(item.flags.unexpected, 'purple'));
            }
            if (item.flags.in_transit) {
                flags.appendChild(badge(item.flags.in_transit, 'orange'));
            }
            if (item.message) {
                const error = document.createElement('div');
                error.className = 'small text-danger';
                error.textContent = item.message;
                flags.appendChild(error);
            }
            const actions = cell(tr, '');
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-sm btn-ghost-danger';
            remove.title = strings.remove;
            remove.setAttribute('aria-label', strings.remove);
            remove.dataset.cartitem = String(item.cartitems_id);
            const icon = document.createElement('i');
            icon.className = 'ti ti-x';
            remove.appendChild(icon);
            actions.appendChild(remove);
            tbody.appendChild(tr);
        });

        counter.textContent = strings.count.replace('%s', String(cart.rows.length));
        submit.disabled = cart.rows.length === 0;
    };

    const showChoices = (title, matches, method, code) => {
        choicesBox.replaceChildren();
        const heading = document.createElement('div');
        heading.className = 'small fw-bold mb-1';
        heading.textContent = title;
        choicesBox.appendChild(heading);
        if (matches.length === 0) {
            const none = document.createElement('div');
            none.className = 'small text-muted';
            none.textContent = strings.none;
            choicesBox.appendChild(none);
        }
        const list = document.createElement('div');
        list.className = 'list-group';
        matches.forEach((match) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'list-group-item list-group-item-action';
            button.dataset.itemtype = match.itemtype;
            button.dataset.itemsId = String(match.items_id);
            button.dataset.method = method;
            button.dataset.code = code;
            const parts = [match.type, match.name, '#' + match.items_id, match.serial, match.otherserial, match.location, match.entity]
                .filter((part) => part !== '' && part !== null && part !== undefined);
            button.textContent = parts.join(' · ');
            Object.values(match.flags || {}).forEach((flag) => {
                button.appendChild(document.createTextNode(' '));
                button.appendChild(badge(flag, 'yellow'));
            });
            list.appendChild(button);
        });
        choicesBox.appendChild(list);
        choicesBox.hidden = false;
    };

    const hideChoices = () => {
        choicesBox.hidden = true;
        choicesBox.replaceChildren();
    };

    const handle = (data) => {
        render(data.cart);
        switch (data.status) {
            case 'added':
                hideChoices();
                showMessage(data.message, 'success');
                break;
            case 'notice':
                hideChoices();
                showMessage(data.message, 'info');
                break;
            case 'unknown':
                hideChoices();
                showMessage(data.message, 'warning');
                break;
            case 'choose':
                showMessage('', 'info');
                showChoices(strings.choose.replace('%s', data.code), data.matches, 'scan', data.code);
                break;
            case 'error':
                showMessage(data.message, 'error');
                break;
            default:
                break;
        }
    };

    const failed = () => showMessage(strings.error, 'error');

    /*
     * Location dropdown (SPEC §16): searchable with GLPI's select2 when available. Options read
     * "Complete name (CODE)"; the search matches name or code, and an exact code match comes
     * first, so a scanned shelf label followed by the scanner's Enter selects that location.
     */
    const jq = window.jQuery;
    const hasSelect2 = typeof jq === 'function' && typeof jq.fn.select2 === 'function';
    const codeOf = (data) => ((data.element && data.element.dataset.code) || '').toLowerCase();
    let lastTerm = '';

    const setLocationValue = (value) => {
        location.value = value;
        if (hasSelect2) {
            // Namespaced: refreshes the select2 display without firing the change handler below.
            jq(location).trigger('change.select2');
        }
    };

    const locationChanged = () => {
        enqueue({action: 'location', locations_id: location.value}).then(handle, failed);
        // After choosing a shelf, the next scan is an item.
        setTimeout(() => scan.focus(), 0);
    };

    if (hasSelect2) {
        const $location = jq(location);
        $location.select2({
            width: '100%',
            dropdownAutoWidth: true,
            matcher: (params, data) => {
                const term = (params.term || '').trim().toLowerCase();
                lastTerm = term;
                if (term === '') {
                    return data;
                }
                const text = (data.text || '').toLowerCase();
                return text.includes(term) || codeOf(data).includes(term) ? data : null;
            },
            sorter: (results) => {
                if (lastTerm === '') {
                    return results;
                }
                const exact = results.filter((data) => codeOf(data) === lastTerm);
                return exact.concat(results.filter((data) => codeOf(data) !== lastTerm));
            },
        });
        $location.on('change', locationChanged);

        // select2 4.0 doesn't open on typing: open it on the first character and keep that
        // character, so a scanner works on the focused dropdown without a click.
        const select2 = $location.data('select2');
        if (select2 && select2.$container) {
            select2.$container.on('keydown', '.select2-selection', (event) => {
                const key = event.key || '';
                if (key.length !== 1 || event.ctrlKey || event.altKey || event.metaKey || select2.isOpen()) {
                    return;
                }
                event.preventDefault();
                $location.select2('open');
                const field = select2.$dropdown ? select2.$dropdown.find('.select2-search__field').get(0) : null;
                if (field) {
                    field.value += key;
                    field.dispatchEvent(new Event('input', {bubbles: true}));
                }
            });
        }
    } else {
        location.addEventListener('change', locationChanged);
    }

    scan.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') {
            return;
        }
        event.preventDefault();
        const code = scan.value.trim();
        scan.value = '';
        if (code === '') {
            return;
        }
        enqueue({action: 'scan', code}).then(handle, failed);
    });

    const runSearch = () => {
        const term = search.value.trim();
        if (term === '') {
            hideChoices();
            return;
        }
        enqueue({action: 'search', term}).then((data) => {
            if (data.status === 'error') {
                showMessage(data.message, 'error');
                return;
            }
            showChoices(search.value.trim() === term ? term : '', data.matches || [], 'manual', '');
        }, failed);
    };
    search.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(runSearch, 400);
    });
    search.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            clearTimeout(searchTimer);
            runSearch();
        }
    });

    choicesBox.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-itemtype]');
        if (button === null) {
            return;
        }
        enqueue({
            action: 'pick',
            itemtype: button.dataset.itemtype,
            items_id: button.dataset.itemsId,
            method: button.dataset.method,
            code: button.dataset.code,
        }).then((data) => {
            handle(data);
            if (button.dataset.method === 'manual') {
                search.value = '';
            }
            scan.focus();
        }, failed);
    });

    tbody.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-cartitem]');
        if (button === null) {
            return;
        }
        enqueue({action: 'remove', cartitems_id: button.dataset.cartitem}).then(handle, failed);
    });

    enqueue({action: 'state'}).then((data) => {
        handle(data);
        if (!scan.disabled) {
            scan.focus();
        }
    }, failed);
});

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

    form.addEventListener('change', () => {
        clearTimeout(timer);
        timer = setTimeout(update, 250);
    });
    update();
});

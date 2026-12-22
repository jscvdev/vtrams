/**
 * CSP-safe replacements for HTML event-handler attributes (script-src-attr 'none').
 */
(function () {
    'use strict';

    function namedFn(name) {
        if (!name) {
            return null;
        }
        var fn = window[name];
        return typeof fn === 'function' ? fn : null;
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        if (form.hasAttribute('data-prevent-submit')) {
            e.preventDefault();
        }
        var msg = form.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) {
            e.preventDefault();
            return;
        }
        var submitFn = namedFn(form.getAttribute('data-submit-fn'));
        if (submitFn) {
            submitFn.call(form, e);
        }
    }, true);

    document.addEventListener('click', function (e) {
        var el = e.target instanceof Element
            ? e.target.closest('[data-confirm-nav], [data-click], [data-alert-code], [data-reload], [data-print-id]')
            : null;
        if (!el) {
            return;
        }

        if (el.hasAttribute('data-reload')) {
            e.preventDefault();
            window.location.reload();
            return;
        }

        var confirmNav = el.getAttribute('data-confirm-nav');
        if (confirmNav && !window.confirm(confirmNav)) {
            e.preventDefault();
            return;
        }

        var printId = el.getAttribute('data-print-id');
        if (printId && typeof window.passItem === 'function') {
            var payload = {};
            try {
                payload = JSON.parse(el.getAttribute('data-print-payload') || '{}');
            } catch (ignore) {
                payload = {};
            }
            window.passItem(payload, printId);
            window.print();
            return;
        }

        var alertCode = el.getAttribute('data-alert-code');
        if (alertCode) {
            e.preventDefault();
            var alertMsg = el.getAttribute('data-alert-message') || '';
            var cb = namedFn(el.getAttribute('data-alert-cb'));
            if (typeof window.functionAlert === 'function') {
                if (cb) {
                    window.functionAlert(alertMsg, alertCode, cb);
                } else {
                    window.functionAlert(alertMsg, alertCode);
                }
            }
            return;
        }

        var clickName = el.getAttribute('data-click');
        if (clickName) {
            var fn = namedFn(clickName);
            if (fn) {
                fn.call(el, e);
            }
        }
    }, true);

    document.addEventListener('change', function (e) {
        var el = e.target;
        if (!(el instanceof Element)) {
            return;
        }
        if (el.hasAttribute('data-submit-on-change') && el.form) {
            if (el.hasAttribute('data-submit-enable-disabled')) {
                el.form.querySelectorAll('select[disabled]').forEach(function (select) {
                    select.disabled = false;
                });
            }
            el.form.submit();
            return;
        }
        var fn = namedFn(el.getAttribute('data-change'));
        if (fn) {
            fn.call(el, el);
        }
    }, true);

    document.addEventListener('input', function (e) {
        var el = e.target;
        if (!(el instanceof HTMLInputElement) && !(el instanceof HTMLTextAreaElement)) {
            return;
        }
        if (el.hasAttribute('data-abs-min')) {
            var min = parseFloat(el.getAttribute('data-abs-min') || '1');
            var raw = el.value;
            el.value = raw !== '' && Math.abs(Number(raw)) >= min ? String(Math.abs(Number(raw))) : '';
            return;
        }
        var fn = namedFn(el.getAttribute('data-input'));
        if (fn) {
            fn.call(el, el);
        }
    }, true);
})();

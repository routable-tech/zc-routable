/**
 * The order's pay page, options from window.routablePay: once the form (data.form) is sent, its Pay now button
 * ([data-routable-pay-button]) turns off and shows it's busy (aria-busy, which the page's styles give a spinner), so a
 * second press sends nothing. The card fields (checkout.js) hand it back when they stop the form. Coming back to the
 * page from the browser's history makes it work again.
 */
(function () {
    'use strict';

    /**
     * Starts watching the form.
     *
     * @param {Object} data window.routablePay.
     * @param {Document} doc The page.
     * @param {Window} win The window (its pageshow).
     * @return {boolean} Whether there was a form and button to watch.
     */
    function startPay(data, doc, win) {
        if (!data || typeof data.form !== 'string' || data.form === '') {
            return false;
        }
        var form = doc.querySelector(data.form);
        var button = form ? form.querySelector('[data-routable-pay-button]') : null;
        if (!form || !button) {
            return false;
        }

        form.addEventListener('submit', function () {
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
        });
        win.addEventListener('pageshow', function (event) {
            if (event && event.persisted) {
                button.disabled = false;
                button.removeAttribute('aria-busy');
            }
        });

        return true;
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { startPay: startPay };
    } else if (typeof window !== 'undefined' && window.routablePay) {
        startPay(window.routablePay, document, window);
    }
})();

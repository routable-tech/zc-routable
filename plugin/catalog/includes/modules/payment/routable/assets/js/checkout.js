/**
 * The card fields on Zen Cart's confirmation page and the order's pay page, options from window.routableCheckout.
 *
 * Mounts the card fields into [data-routable-card-fields]. Submitting the form (data.form) stops, asks the fields for
 * a token, puts it in [data-routable-card-token] and submits again (unless another method than card is picked on the
 * form). Invalid fields stop it (the fields show why); any
 * other error shows in [data-routable-card-error]. Either way the form's buttons work again (Zen Cart's submitonce()
 * turned them off, the pay page's pay.js showed them busy). A token works once: a form with one already goes through. Never logs or keeps card data or the
 * token beyond the hidden field.
 */
(function () {
    'use strict';

    var CARD_TOKEN = /^otok_[A-Za-z0-9]+$/;

    function isCardToken(value) {
        return typeof value === 'string' && CARD_TOKEN.test(value);
    }

    function mountFields(win, data, container) {
        var elements = win.RoutableElements;
        if (!elements || typeof elements.mount !== 'function') {
            return null;
        }
        var options = { container: container, publicKey: data.publicKey };
        if (data.appearance) {
            options.appearance = data.appearance;
        }
        if (data.locale) {
            options.locale = data.locale;
        }
        try {
            var card = elements.mount(options);
            if (card && card.ready && typeof card.ready.catch === 'function') {
                card.ready.catch(function () {});
            }
            return card;
        } catch (e) {
            return null;
        }
    }

    function tokenOf(card) {
        if (!card || typeof card.createToken !== 'function') {
            return Promise.resolve(null);
        }
        return Promise.resolve()
            .then(function () {
                return card.createToken();
            })
            .catch(function (e) {
                return { error: e && typeof e.message === 'string' ? e.message : '' };
            });
    }

    /**
     * Starts the card fields.
     *
     * @param {Object} data window.routableCheckout.
     * @param {Document} doc The page.
     * @param {Window} win The window (RoutableElements, HTMLFormElement).
     * @return {{ form: HTMLFormElement, card: Object|null }|null} Null when there's nothing to do.
     */
    function start(data, doc, win) {
        if (!data || typeof data.publicKey !== 'string' || data.publicKey === '' || typeof data.form !== 'string') {
            return null;
        }
        var form = doc.querySelector(data.form);
        var container = doc.querySelector('[data-routable-card-fields]');
        var input = form ? form.querySelector('[data-routable-card-token]') : null;
        if (!form || !container || !input) {
            return null;
        }
        var i18n = data.i18n || {};
        var error = doc.querySelector('[data-routable-card-error]');
        var card = mountFields(win, data, container);
        var busy = false;

        var say = function (message) {
            if (!error) {
                return;
            }
            error.textContent = message || '';
            error.hidden = !message;
        };

        var release = function () {
            var buttons = form.querySelectorAll('button, input[type="submit"], input[type="image"]');
            for (var i = 0; i < buttons.length; i++) {
                buttons[i].disabled = false;
                if (typeof buttons[i].removeAttribute === 'function') {
                    buttons[i].removeAttribute('aria-busy');
                }
            }
        };

        var submit = function () {
            var proto = win.HTMLFormElement && win.HTMLFormElement.prototype;
            if (proto && typeof proto.submit === 'function') {
                proto.submit.call(form);
            } else {
                form.submit();
            }
        };

        form.addEventListener('submit', function (event) {
            var picked = form.querySelector('input[name="routable_method"]:checked');
            if (isCardToken(input.value) || (picked && picked.value !== 'card')) {
                return;
            }
            event.preventDefault();
            if (busy) {
                return;
            }
            busy = true;
            say('');
            return tokenOf(card).then(function (made) {
                busy = false;
                if (made && isCardToken(made.token)) {
                    input.value = made.token;
                    submit();
                    return;
                }
                release();
                if (made && made.invalid === true) {
                    return;
                }
                say(!card ? i18n.unavailable : (made && typeof made.error === 'string' && made.error) || i18n.failed);
            });
        });

        return { form: form, card: card };
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { start: start, isCardToken: isCardToken };
    } else if (typeof window !== 'undefined' && window.routableCheckout) {
        var go = function () {
            start(window.routableCheckout, document, window);
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', go);
        } else {
            go();
        }
    }
})();

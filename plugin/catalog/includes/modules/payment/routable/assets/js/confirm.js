/**
 * The order's confirming page, options from window.routableConfirm: checks statusUrl at once and every interval ms
 * (one check at a time), follows `redirect`, and after timeout ms says it's still confirming, shows the order's link
 * and stops.
 */
(function () {
    'use strict';

    var INTERVAL = 5000;
    var TIMEOUT = 120000;
    var WEB_URL = /^https?:\/\/[^/]/i;

    function positive(value, fallback) {
        return typeof value === 'number' && value > 0 ? value : fallback;
    }

    /**
     * Starts the checks.
     *
     * @param {Object} options
     * @param {Object} options.data window.routableConfirm.
     * @param {HTMLElement|null} options.root [data-routable-confirm].
     * @param {Function} options.fetch fetch().
     * @param {Function} options.navigate Goes to a URL.
     * @param {Function} [options.setTimeout]
     * @param {Function} [options.clearTimeout]
     * @return {Function} Stops the checks.
     */
    function startConfirm(options) {
        var data = options.data;
        var root = options.root;
        if (!data || typeof data.statusUrl !== 'string' || data.statusUrl === '' || !root) {
            return function () {};
        }
        var later = options.setTimeout || setTimeout;
        var cancel = options.clearTimeout || clearTimeout;
        var i18n = data.i18n || {};
        var interval = positive(data.interval, INTERVAL);
        var message = root.querySelector('[data-routable-confirm-message]');
        var link = root.querySelector('[data-routable-confirm-link]');
        var stopped = false;
        var timer = null;
        var deadline = null;

        var say = function (text) {
            if (message && typeof text === 'string' && text !== '') {
                message.textContent = text;
            }
        };

        var stop = function () {
            stopped = true;
            cancel(timer);
            cancel(deadline);
        };

        var check = function () {
            return Promise.resolve()
                .then(function () {
                    return options.fetch(data.statusUrl, {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { Accept: 'application/json' },
                    });
                })
                .then(function (response) {
                    return response && response.ok ? response.json() : null;
                })
                .catch(function () {
                    return null;
                })
                .then(function (body) {
                    if (body && typeof body.redirect === 'string' && WEB_URL.test(body.redirect)) {
                        stop();
                        options.navigate(body.redirect);
                        return;
                    }
                    if (stopped) {
                        return;
                    }
                    say(body ? i18n.confirming : i18n.error);
                    timer = later(check, interval);
                });
        };

        deadline = later(function () {
            stop();
            say(i18n.stillConfirming);
            if (root.classList) {
                root.classList.add('is-waiting');
            }
            if (link) {
                link.hidden = false;
            }
        }, positive(data.timeout, TIMEOUT));

        check();

        return stop;
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { startConfirm: startConfirm };
    } else if (typeof window !== 'undefined' && window.routableConfirm) {
        var go = function () {
            startConfirm({
                data: window.routableConfirm,
                root: document.querySelector('[data-routable-confirm]'),
                fetch: function (url, init) {
                    return window.fetch(url, init);
                },
                navigate: function (url) {
                    window.location.assign(url);
                },
            });
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', go);
        } else {
            go();
        }
    }
})();

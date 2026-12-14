'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { start, isCardToken } = require('../../plugin/catalog/includes/modules/payment/routable/assets/js/checkout.js');

const TOKEN = 'otok_' + 'a'.repeat(24);

/** A page with the confirmation form, its token field, a button, the fields' box and the error line. */
function page() {
    const listeners = {};
    const input = { value: '' };
    const button = {
        disabled: true,
        busy: true,
        removeAttribute(name) {
            if (name === 'aria-busy') {
                this.busy = false;
            }
        },
    };
    const form = {
        submitted: 0,
        picked: null,
        querySelector(s) {
            if (s === '[data-routable-card-token]') {
                return input;
            }
            return s === 'input[name="routable_method"]:checked' ? this.picked : null;
        },
        querySelectorAll: () => [button],
        addEventListener: (type, fn) => {
            listeners[type] = fn;
        },
        submit() {
            this.submitted++;
        },
    };
    const container = {};
    const error = { textContent: '', hidden: true };
    const doc = {
        querySelector: (s) => ({ '#checkout_confirmation': form, '[data-routable-card-fields]': container, '[data-routable-card-error]': error })[s] || null,
    };
    const fire = async () => {
        const event = { prevented: false, preventDefault() { this.prevented = true; } };
        await listeners.submit(event);
        return event;
    };
    return { doc, form, input, button, container, error, fire };
}

function fields(answer) {
    const mounted = [];
    return {
        mounted,
        win: {
            RoutableElements: {
                mount(options) {
                    mounted.push(options);
                    return { ready: Promise.resolve(), createToken: async () => (typeof answer === 'function' ? answer() : answer) };
                },
            },
        },
    };
}

const DATA = { publicKey: 'pk_test_x', form: '#checkout_confirmation', locale: 'fr', appearance: { theme: 'dark' }, i18n: { unavailable: 'Reload.', failed: 'Try again.' } };

test('a token is only otok_ and letters or digits', () => {
    assert.equal(isCardToken(TOKEN), true);
    for (const bad of ['', 'otok_', 'tok_abc', 'otok_a-b', null, 7]) {
        assert.equal(isCardToken(bad), false, String(bad));
    }
});

test('the fields mount with the key, language and appearance only', () => {
    const p = page();
    const f = fields({ token: TOKEN });

    start(DATA, p.doc, f.win);

    assert.deepEqual(f.mounted, [{ container: p.container, publicKey: 'pk_test_x', appearance: { theme: 'dark' }, locale: 'fr' }]);
});

test('submitting gets a token, fills the field and submits once', async () => {
    const p = page();
    start(DATA, p.doc, fields({ token: TOKEN }).win);

    const event = await p.fire();

    assert.equal(event.prevented, true);
    assert.equal(p.input.value, TOKEN);
    assert.equal(p.form.submitted, 1);
});

test('a form with a token goes through untouched', async () => {
    const p = page();
    start(DATA, p.doc, fields({ token: TOKEN }).win);
    p.input.value = TOKEN;

    const event = await p.fire();

    assert.equal(event.prevented, false);
    assert.equal(p.form.submitted, 0);
});

const failures = [
    ['invalid fields: the fields say why', { invalid: true }, ''],
    ['an error with its message', { error: 'Card declined.' }, 'Card declined.'],
    ['an error without one', { error: '' }, 'Try again.'],
    ['a token that is not one', { token: 'tok_x' }, 'Try again.'],
    ['the fields throwing', () => { throw new Error('Network down.'); }, 'Network down.'],
];

for (const [name, answer, shown] of failures) {
    test(`no token (${name}): nothing is submitted and the buttons work again`, async () => {
        const p = page();
        start(DATA, p.doc, fields(answer).win);

        await p.fire();

        assert.equal(p.form.submitted, 0);
        assert.equal(p.input.value, '');
        assert.equal(p.button.disabled, false);
        assert.equal(p.button.busy, false, 'no longer shown as busy');
        assert.equal(p.error.textContent, shown);
        assert.equal(p.error.hidden, shown === '');
    });
}

test('no card fields script: the shopper is told to reload', async () => {
    const p = page();
    start(DATA, p.doc, {});

    await p.fire();

    assert.equal(p.form.submitted, 0);
    assert.equal(p.error.textContent, 'Reload.');
});

test('nothing starts without a key, the form, the box or the field', () => {
    const f = fields({ token: TOKEN });
    assert.equal(start(null, page().doc, f.win), null);
    assert.equal(start({ ...DATA, publicKey: '' }, page().doc, f.win), null);
    assert.equal(start({ ...DATA, form: '#other' }, page().doc, f.win), null);
    assert.equal(f.mounted.length, 0);
});

test('a second submit while the first is asking does nothing', async () => {
    const p = page();
    let resolve;
    start(DATA, p.doc, fields(() => new Promise((r) => { resolve = r; })).win);

    const first = p.fire();
    const second = await p.fire();
    resolve({ token: TOKEN });
    await first;

    assert.equal(second.prevented, true);
    assert.equal(p.form.submitted, 1);
});

test('another method picked on the pay page goes through without the card fields', async () => {
    const p = page();
    start(DATA, p.doc, fields({ token: TOKEN }).win);
    p.form.picked = { value: 'ideal' };

    const event = await p.fire();

    assert.equal(event.prevented, false);
    assert.equal(p.input.value, '');
});

test('card picked on the pay page uses the card fields', async () => {
    const p = page();
    start(DATA, p.doc, fields({ token: TOKEN }).win);
    p.form.picked = { value: 'card' };

    await p.fire();

    assert.equal(p.input.value, TOKEN);
    assert.equal(p.form.submitted, 1);
});

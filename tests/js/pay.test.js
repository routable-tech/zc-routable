'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { startPay } = require('../../plugin/catalog/includes/modules/payment/routable/assets/js/pay.js');

/** The pay page: its form, the Pay now button and the window's events. */
function page({ button = true } = {}) {
    const listeners = {};
    const winListeners = {};
    const pay = {
        disabled: false,
        attributes: {},
        setAttribute(name, value) {
            this.attributes[name] = String(value);
        },
        removeAttribute(name) {
            delete this.attributes[name];
        },
    };
    const form = {
        querySelector: (s) => (s === '[data-routable-pay-button]' && button ? pay : null),
        addEventListener: (type, fn) => {
            listeners[type] = fn;
        },
    };
    const doc = { querySelector: (s) => (s === '#routable_pay' ? form : null) };
    const win = {
        addEventListener: (type, fn) => {
            winListeners[type] = fn;
        },
    };
    return {
        doc,
        win,
        pay,
        submit: () => listeners.submit({}),
        show: (persisted) => winListeners.pageshow && winListeners.pageshow({ persisted }),
        listeners,
    };
}

const DATA = { form: '#routable_pay' };

test('submitting turns the button off and shows it busy', () => {
    const p = page();
    assert.equal(startPay(DATA, p.doc, p.win), true);

    p.submit();

    assert.equal(p.pay.disabled, true);
    assert.equal(p.pay.attributes['aria-busy'], 'true');
});

test('the button works until the form is sent', () => {
    const p = page();
    startPay(DATA, p.doc, p.win);

    assert.equal(p.pay.disabled, false);
    assert.equal(p.pay.attributes['aria-busy'], undefined);
});

test('coming back to the page from the browser history makes the button work again', () => {
    const p = page();
    startPay(DATA, p.doc, p.win);
    p.submit();

    p.show(true);

    assert.equal(p.pay.disabled, false);
    assert.equal(p.pay.attributes['aria-busy'], undefined);
});

test('a page loaded afresh leaves the button as it is', () => {
    const p = page();
    startPay(DATA, p.doc, p.win);
    p.submit();

    p.show(false);

    assert.equal(p.pay.disabled, true);
});

test('nothing starts without data, the form or the button', () => {
    const p = page();
    assert.equal(startPay(undefined, p.doc, p.win), false);
    assert.equal(startPay({ form: '#elsewhere' }, p.doc, p.win), false);
    assert.equal(startPay({}, p.doc, p.win), false);
    const bare = page({ button: false });
    assert.equal(startPay(DATA, bare.doc, bare.win), false);
    assert.deepEqual(Object.keys(bare.listeners), []);
});

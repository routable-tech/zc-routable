'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { startConfirm } = require('../../plugin/catalog/includes/modules/payment/routable/assets/js/confirm.js');

const I18N = { confirming: 'Still confirming…', error: 'Checking again…', stillConfirming: 'This is taking longer than usual.' };

/** A page and a hand-driven clock. */
function setup(answers, data = {}) {
    const message = { textContent: '' };
    const link = { hidden: true };
    const classes = [];
    const root = {
        querySelector: (s) => ({ '[data-routable-confirm-message]': message, '[data-routable-confirm-link]': link })[s] || null,
        classList: { add: (c) => classes.push(c) },
    };
    const timers = [];
    const fetched = [];
    const went = [];
    const stop = startConfirm({
        data: { statusUrl: 'https://shop.example/ajax.php?act=RoutableStatus', interval: 5, timeout: 100, i18n: I18N, ...data },
        root,
        fetch: async (url, init) => {
            fetched.push([url, init]);
            const answer = answers.shift();
            if (answer instanceof Error) {
                throw answer;
            }
            return answer === undefined ? { ok: true, json: async () => ({ status: 'pending' }) } : answer;
        },
        navigate: (url) => went.push(url),
        setTimeout: (fn, ms) => {
            timers.push({ fn, ms, live: true });
            return timers.length - 1;
        },
        clearTimeout: (id) => {
            if (timers[id]) {
                timers[id].live = false;
            }
        },
    });
    const tick = async (ms) => {
        const due = timers.filter((t) => t.live && t.ms === ms);
        due.forEach((t) => (t.live = false));
        for (const t of due) {
            await t.fn();
        }
    };
    const settle = () => new Promise((r) => setImmediate(r));
    return { message, link, classes, fetched, went, tick, settle, stop };
}

const json = (body) => ({ ok: true, json: async () => body });

test('it checks at once, without caching, and follows an https redirect', async () => {
    const s = setup([json({ status: 'approved', redirect: 'https://shop.example/thanks' })]);
    await s.settle();

    assert.equal(s.fetched.length, 1);
    assert.deepEqual(s.fetched[0][1], { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
    assert.deepEqual(s.went, ['https://shop.example/thanks']);
});

test('pending keeps checking every interval', async () => {
    const s = setup([json({ status: 'pending' }), json({ status: 'pending' }), json({ status: 'failed', redirect: 'https://shop.example/pay' })]);
    await s.settle();
    await s.tick(5);
    await s.tick(5);

    assert.equal(s.fetched.length, 3);
    assert.equal(s.message.textContent, I18N.confirming);
    assert.deepEqual(s.went, ['https://shop.example/pay']);
});

for (const [name, answer] of [
    ['a network error', new Error('offline')],
    ['an error status', { ok: false, json: async () => ({}) }],
]) {
    test(`${name} says it's checking again and keeps going`, async () => {
        const s = setup([answer]);
        await s.settle();

        assert.equal(s.message.textContent, I18N.error);
        await s.tick(5);
        assert.equal(s.fetched.length, 2);
    });
}

test('a redirect that is not a web address is never followed', async () => {
    const s = setup([json({ redirect: 'javascript:alert(1)' }), json({ redirect: '//evil.example' })]);
    await s.settle();
    await s.tick(5);

    assert.deepEqual(s.went, []);
});

test('after the timeout it stops, says so and shows the link', async () => {
    const s = setup([]);
    await s.settle();
    await s.tick(100);
    const before = s.fetched.length;
    await s.tick(5);

    assert.equal(s.message.textContent, I18N.stillConfirming);
    assert.equal(s.link.hidden, false);
    assert.deepEqual(s.classes, ['is-waiting']);
    assert.equal(s.fetched.length, before);
});

test('nothing starts without a status address or the page', () => {
    assert.equal(typeof startConfirm({ data: {}, root: {}, fetch: () => assert.fail('fetched'), navigate: () => {} }), 'function');
    assert.equal(typeof startConfirm({ data: { statusUrl: 'x' }, root: null, fetch: () => assert.fail('fetched'), navigate: () => {} }), 'function');
});

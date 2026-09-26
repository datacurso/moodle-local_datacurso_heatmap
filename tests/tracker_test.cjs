/* Unit tests for the browser tracker, using only the Node standard library. */
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {webcrypto} = require('node:crypto');

const plugin = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/tracker.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/tracker.min.js'), 'utf8');

test('source and authored AMD distribution share the same implementation', () => {
    const sourcebody = source.slice(source.indexOf('let initialized')).replace('export const init', 'const init').trim();
    const runtimebody = runtime.slice(runtime.indexOf('let initialized'), runtime.lastIndexOf('\nreturn {init};')).trim();
    assert.equal(runtimebody, sourcebody);
});

function harness(code = source, amd = false) {
    let now = 0;
    const requests = [];
    const beacons = [];
    const timers = [];
    const listeners = new Map();
    const listen = (target, name, fn) => {
        const key = target + ':' + name;
        listeners.set(key, [...(listeners.get(key) || []), fn]);
    };
    const document = {
        visibilityState: 'visible',
        hasFocus: () => true,
        documentElement: {scrollHeight: 2000, clientHeight: 1000, scrollTop: 0},
        scrollingElement: {scrollHeight: 2000, clientHeight: 1000, scrollTop: 0},
        addEventListener: (name, fn) => listen('document', name, fn),
    };
    const window = {
        innerHeight: 1000,
        addEventListener: (name, fn) => listen('window', name, fn),
        setInterval: fn => timers.push(fn),
    };
    window.self = window;
    window.top = window;
    const context = {
        document, window, URLSearchParams, Blob, crypto: webcrypto,
        performance: {now: () => now},
        navigator: {sendBeacon: (url, body) => {beacons.push({url, body}); return true;}},
        fetch: async (url, options) => {
            requests.push({url, options});
            return {ok: true, status: 200, json: async () => ({success: true})};
        },
        setInterval: fn => timers.push(fn),
        setTimeout: fn => fn(),
        console,
    };
    if (amd) {
        context.define = (name, dependencies, factory) => {context.module = factory();};
    }
    vm.createContext(context);
    vm.runInContext(amd ? code : code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
    const init = () => context.module.init({
        courseid: 2, cmid: 0, cmids: [11, 12], sesskey: 'test-key', endpoint: '/local/datcursoheatmap/ajax/save_batch.php',
    });
    const event = (target, name, value = {}) => (listeners.get(target + ':' + name) || []).forEach(fn => fn(value));
    const click = (cmid = 11) => event('document', 'click', {
        target: {closest: () => ({id: 'module-' + cmid, dataset: {id: String(cmid)}})},
    });
    const tick = async milliseconds => {
        now += milliseconds;
        for (const timer of timers) {timer();}
        await new Promise(resolve => setImmediate(resolve));
    };
    const events = index => JSON.parse(requests[index].options.body.get('events'));
    return {context, document, requests, beacons, timers, init, event, click, tick, events};
}

for (const [name, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    test(name + ': batches clicks, canonical selectors and session key every 20 seconds', async () => {
        const h = harness(code, amd);
        h.init(); h.click(); h.click(12); h.click(999);
        assert.equal(h.requests.length, 0);
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
        assert.equal(h.requests[0].options.body.get('sesskey'), 'test-key');
        assert.equal(h.requests[0].options.body.has('userid'), false);
        const clicks = h.events(0).filter(e => e.event_type === 'click');
        assert.deepEqual(clicks.map(e => e.cmid), [11, 12]);
        assert.equal(clicks[0].element_selector, '#module-11');
        assert.match(clicks[0].eventid, /^[0-9a-f-]{36}$/);
    });

    test(name + ': hidden page flushes via beacon and excludes hidden time', async () => {
        const h = harness(code, amd);
        h.init(); h.click();
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        assert.equal(h.beacons.length, 1);
        h.event('window', 'pagehide');
        assert.equal(h.beacons.length, 1, 'lifecycle signals do not repeat a queued beacon');
        await h.tick(20000);
        assert.equal(h.requests.length, 0);
    });

    test(name + ': idle time is bounded to 30 seconds without interactions', async () => {
        const h = harness(code, amd);
        h.init();
        await h.tick(20000);
        await h.tick(20000);
        const times = h.requests.flatMap((r, i) => h.events(i)).filter(e => e.event_type === 'time');
        assert.equal(times.reduce((sum, e) => sum + e.value, 0), 30);
    });

    test(name + ': scroll is a bounded page maximum and not a per-pixel event', async () => {
        const h = harness(code, amd);
        h.init();
        for (let i = 0; i < 100; i++) {
            h.document.scrollingElement.scrollTop = 1000;
            h.event('document', 'scroll');
        }
        await h.tick(20000);
        const scrolls = h.events(0).filter(e => e.event_type === 'scroll');
        assert.equal(scrolls.length, 1);
        assert.equal(scrolls[0].value, 100);
        assert.equal(scrolls[0].cmid, null);
    });

    test(name + ': failed network retries stable IDs and limits batch size', async () => {
        const h = harness(code, amd);
        h.context.fetch = async (url, options) => {h.requests.push({url, options}); throw new Error('offline');};
        h.init();
        for (let i = 0; i < 400; i++) {h.click();}
        await h.tick(20000);
        const first = h.events(0);
        assert.ok(first.length <= 100);
        await h.tick(20000);
        assert.equal(h.events(1)[0].eventid, first[0].eventid);
        assert.ok(h.requests[1].options.body.toString().length <= 60000);
    });

    test(name + ': does not initialize twice or inside an iframe', () => {
        const h = harness(code, amd);
        h.context.window.top = {};
        h.init();
        assert.equal(h.timers.length, 0);
        h.context.window.top = h.context.window;
        h.init(); h.init();
        assert.equal(h.timers.length, 1);
    });

    test(name + ': rejected beacon falls back to same-origin keepalive', async () => {
        const h = harness(code, amd);
        h.context.navigator.sendBeacon = () => false;
        h.init(); h.click();
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(h.requests.length, 1);
        assert.equal(h.requests[0].options.keepalive, true);
        assert.equal(h.requests[0].options.credentials, 'same-origin');
    });

    test(name + ': a forbidden response stops tracking rather than retrying forever', async () => {
        const h = harness(code, amd);
        h.context.fetch = async (url, options) => {
            h.requests.push({url, options});
            return {ok: false, status: 403};
        };
        h.init(); h.click();
        await h.tick(20000);
        h.click();
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
    });

    test(name + ': in-flight fetch and exit beacon preserve event IDs for server deduplication', async () => {
        const h = harness(code, amd);
        let complete;
        h.context.fetch = (url, options) => {
            h.requests.push({url, options});
            return new Promise(resolve => {complete = resolve;});
        };
        h.init(); h.click();
        await h.tick(20000);
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        assert.equal(h.beacons.length, 1);
        const beaconevents = JSON.parse(h.beacons[0].body.get('events'));
        assert.equal(beaconevents[0].eventid, h.events(0)[0].eventid);
        complete({ok: true, status: 200, json: async () => ({success: true})});
        await new Promise(resolve => setImmediate(resolve));
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
    });
}

// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.

/**
 * Report bootstrap regression tests (the iframe/course-preview logic is gone; this
 * module wires the "actualizar ahora" refresh control and the per-tab "Calculando…" poll against ajax/snapshot_status.php via initPending()).
 * Run: node --test public/local/datacurso_heatmap/tests/js/report_js_test.cjs
 */
'use strict';
// Cases: MDL-UNIT-021, MDL-E2E-012.

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const pluginroot = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(pluginroot, 'amd/src/report.js'), 'utf8');
const runtime = fs.readFileSync(path.join(pluginroot, 'amd/build/report.min.js'), 'utf8');

/** Minimal DOM fixture: a report root with a refresh button and a status region. */
function fixture() {
    const listeners = {};
    const button = {
        dataset: {endpoint: '/local/datacurso_heatmap/ajax/refresh.php', sesskey: 'sk', courseid: '2'},
        disabled: false,
        addEventListener(name, fn) { listeners[name] = [...(listeners[name] || []), fn]; },
    };
    const status = {textContent: ''};
    const root = {
        dataset: {},
        querySelector(selector) {
            if (selector.includes('refresh-button')) {
                return button;
            }
            if (selector.includes('refresh-status')) {
                return status;
            }
            return null;
        },
    };
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; }};
    return {root, button, status, listeners, document};
}

/**
 * Evaluate the module (ES source with its `export` prefixes stripped, or the AMD distribution
 * build) in a fresh vm context carrying the given globals, and return its exports.
 *
 * @param {boolean} amd Whether to load the AMD build instead of the ES source.
 * @param {Object} globals Globals exposed to the module (document, fetch, setTimeout, window...).
 * @return {Object} The module's exports.
 */
const loadModule = (amd, globals) => {
    const context = {URLSearchParams, console, ...globals};
    if (amd) {
        let exports;
        // Grunt's real AMD build calls the factory with an `exports` object as its first argument
        // and mutates it, rather than returning it.
        context.define = (name, dependencies, factory) => {
            assert.equal(name, 'local_datacurso_heatmap/report');
            assert.equal(dependencies.length, 1);
            assert.equal(dependencies[0], 'exports');
            const exportsobj = {};
            exports = factory(exportsobj) || exportsobj;
        };
        vm.runInNewContext(runtime, context, {filename: 'report.min.js'});
        return exports;
    }
    vm.createContext(context);
    vm.runInContext(source.replace(/^export const /gm, 'const ') + '\nthis.module = {init, initPending};', context);
    return context.module;
};

const config = {labels: {refreshqueued: 'Encolado', refreshthrottled: 'Esperá %d s', refresherror: 'Error'}};

/**
 * Pending-poll fixture: N "Calculando…" blocks, a manual timer queue and a reload spy.
 *
 * @param {Array<Object>} blocks Dataset for each pending block.
 * @return {Object}
 */
function pendingFixture(blocks) {
    const nodes = blocks.map(dataset => {
        const text = {textContent: 'Calculando…'};
        const retryListeners = [];
        const retry = {
            hidden: true,
            addEventListener(name, fn) { assert.equal(name, 'click'); retryListeners.push(fn); },
            click() { return Promise.all(retryListeners.map(fn => fn())); },
        };
        return {
            dataset: {...dataset},
            text,
            retry,
            querySelector(selector) {
                if (selector.includes('snapshot-pending-text')) {
                    return text;
                }
                if (selector.includes('snapshot-pending-retry')) {
                    return retry;
                }
                return null;
            },
        };
    });
    const timers = [];
    const reloads = [];
    const requests = [];
    const document = {
        querySelector() { return null; },
        querySelectorAll(selector) {
            assert.equal(selector, '[data-region="snapshot-pending"]');
            return nodes;
        },
    };
    const window = {location: {reload() { reloads.push(true); }}};
    const setTimeout = (fn, delay) => { timers.push({fn, delay}); return timers.length; };
    /** Run the next queued timer and let its async fetch/json chain settle. */
    const tick = async() => {
        const next = timers.shift();
        assert.ok(next, 'expected a scheduled poll');
        await next.fn();
        for (let i = 0; i < 5; i++) {
            await Promise.resolve();
        }
        return next;
    };
    return {nodes, timers, reloads, requests, document, window, setTimeout, tick};
}

const pendingconfig = {
    endpoint: '/local/datacurso_heatmap/ajax/snapshot_status.php',
    courseid: 2,
    sesskey: 'sk',
    interval: 5000,
    maxtries: 3,
    labels: {timeout: 'Sigue calculando, recargá más tarde.'},
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const run = async(fetchimpl) => {
        const {root, button, status, listeners, document} = fixture();
        const exportsobj = loadModule(amd, {document, fetch: fetchimpl});
        exportsobj.init(config);
        await listeners.click[0]();
        return {button, status, root};
    };

    test(`${implementation}: a successful queued refresh shows the queued label`, async() => {
        const {status} = await run(async() => ({ok: true, json: async() => ({success: true, queued: true, retryafter: 0})}));
        assert.equal(status.textContent, 'Encolado');
    });

    test(`${implementation}: a throttled (429) response shows the retry-after label`, async() => {
        const {status} = await run(async() => ({ok: false, status: 429, json: async() => ({success: true, queued: false, retryafter: 42})}));
        assert.equal(status.textContent, 'Esperá 42 s');
    });

    test(`${implementation}: a network failure shows the error label instead of throwing`, async() => {
        const {status} = await run(async() => { throw new Error('offline'); });
        assert.equal(status.textContent, 'Error');
    });

    test(`${implementation}: the button is re-enabled after the request settles`, async() => {
        const {button} = await run(async() => ({ok: true, json: async() => ({success: true, queued: true})}));
        assert.equal(button.disabled, false);
    });

    test(`${implementation}: does not wire twice on the same root`, async() => {
        const {listeners, document} = fixture();
        const exportsobj = loadModule(amd, {
            document, fetch: async() => ({ok: true, json: async() => ({success: true, queued: true})}),
        });
        exportsobj.init(config);
        exportsobj.init(config);
        assert.equal(listeners.click.length, 1, 'listener bound exactly once despite two init() calls');
    });

    // ---- "Refresh now": the view refreshes itself once the new data is there ----

    const watchFixture = ({stale = false} = {}) => {
        const fx = fixture();
        const query = fx.root.querySelector;
        fx.root.querySelector = selector => (selector.includes('freshness-stale') ? (stale ? {} : null) : query(selector));
        fx.timers = [];
        fx.reloads = [];
        fx.requests = [];
        fx.window = {location: {reload() { fx.reloads.push(true); }}};
        fx.setTimeout = (fn, delay) => { fx.timers.push({fn, delay}); return fx.timers.length; };
        fx.tick = async() => {
            const next = fx.timers.shift();
            assert.ok(next, 'expected a scheduled check');
            await next.fn();
            for (let i = 0; i < 5; i++) {
                await Promise.resolve();
            }
            return next;
        };
        return fx;
    };
    const watchconfig = {...config, statusendpoint: '/local/datacurso_heatmap/ajax/refresh_status.php',
        token: '100-5', interval: 15000, maxtries: 3};
    const loadWatch = (fx, tokens) => loadModule(amd, {
        document: fx.document, window: fx.window, setTimeout: fx.setTimeout,
        fetch: async(url, options) => {
            fx.requests.push({url, options});
            if (url.includes('refresh.php')) {
                return {ok: true, json: async() => ({success: true, queued: true, retryafter: 0})};
            }
            return {ok: true, json: async() => ({success: true, token: tokens.shift()})};
        },
    });

    // Case: MDL-E2E-012.
    test(`${implementation}: after a queued refresh the view reloads itself once the data changed`, async() => {
        const fx = watchFixture();
        loadWatch(fx, ['100-5', '115-9']).init(watchconfig);
        await fx.listeners.click[0]();
        assert.equal(fx.timers.length, 1);
        assert.equal(fx.timers[0].delay, 15000);
        await fx.tick();
        assert.equal(fx.reloads.length, 0, 'same data: no reload yet');
        await fx.tick();
        assert.equal(fx.reloads.length, 1, 'new data: the view reloads itself');
        const body = fx.requests[1].options.body.toString();
        assert.ok(body.includes('courseid=2') && body.includes('sesskey=sk'), body);
    });

    test(`${implementation}: the checks send the groups the page shows, so a group view rebuild reloads it`, async() => {
        const fx = watchFixture({stale: true});
        loadWatch(fx, ['115-9']).init({...watchconfig, groupids: [7, 9]});
        await fx.tick();
        const body = new URLSearchParams(fx.requests[0].options.body.toString());
        assert.deepEqual(body.getAll('groupids[]'), ['7', '9']);
        assert.equal(body.get('courseid'), '2');
    });

    // Case: MDL-E2E-012.
    test(`${implementation}: with the background update notice the view reloads itself when it ends`, async() => {
        const fx = watchFixture({stale: true});
        loadWatch(fx, ['115-9']).init(watchconfig);
        assert.equal(fx.timers.length, 1, 'checks without any click');
        await fx.tick();
        assert.equal(fx.reloads.length, 1);
    });

    // Case: MDL-E2E-012.
    test(`${implementation}: the checks stop after maxtries without new data`, async() => {
        const fx = watchFixture({stale: true});
        loadWatch(fx, ['100-5', '100-5', '100-5', '100-5']).init(watchconfig);
        for (let i = 0; i < 3; i++) {
            await fx.tick();
        }
        assert.equal(fx.timers.length, 0);
        assert.equal(fx.reloads.length, 0);
    });

    // ---- snapshots: initPending() ----

    const loadPending = (fx, fetchimpl) => loadModule(amd, {
        document: fx.document, window: fx.window, setTimeout: fx.setTimeout,
        fetch: async(url, options) => {
            fx.requests.push({url, options});
            return fetchimpl(url, options);
        },
    });

    test(`${implementation}: initPending posts courseid/groupid/since/sesskey/keys[] and reloads once ready`, async() => {
        const fx = pendingFixture([{groupid: '5', since: '1700000000', keys: 'matrix:last30,findings:start180'}]);
        let calls = 0;
        const exportsobj = loadPending(fx, async() => {
            calls++;
            return {ok: true, json: async() => (calls < 2
                ? {success: true, ready: false, retryafter: 5}
                : {success: true, ready: true, retryafter: 0})};
        });
        exportsobj.initPending(pendingconfig);
        assert.equal(fx.timers.length, 1, 'first poll is scheduled, never fired synchronously');
        assert.equal(fx.timers[0].delay, 5000);

        await fx.tick();
        assert.equal(fx.reloads.length, 0, 'not ready yet: no reload');
        assert.equal(fx.timers.length, 1, 'not ready: another poll scheduled');

        const {url, options} = fx.requests[0];
        assert.equal(url, pendingconfig.endpoint);
        assert.equal(options.method, 'POST');
        const body = options.body;
        assert.equal(body.get('courseid'), '2');
        assert.equal(body.get('groupid'), '5');
        assert.equal(body.get('since'), '1700000000');
        assert.equal(body.get('sesskey'), 'sk');
        assert.deepEqual(body.getAll('keys[]'), ['matrix:last30', 'findings:start180']);

        await fx.tick();
        assert.equal(fx.reloads.length, 1, 'ready: page reloaded exactly once');
        assert.equal(fx.timers.length, 0, 'ready: polling stops');
    });

    test(`${implementation}: initPending honours retryafter (seconds) as the next poll delay`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'calgrid:last30'}]);
        const exportsobj = loadPending(fx, async() => ({ok: true, json: async() => ({success: true, ready: false, retryafter: 12})}));
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.timers[0].delay, 12000);
    });

    test(`${implementation}: initPending shows the timeout label and reveals the retry button after maxtries`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:c:20260101-20260215'}]);
        const exportsobj = loadPending(fx, async() => ({ok: true, json: async() => ({success: true, ready: false, retryafter: 5})}));
        exportsobj.initPending(pendingconfig);
        for (let i = 0; i < pendingconfig.maxtries; i++) {
            await fx.tick();
        }
        assert.equal(fx.requests.length, 3);
        assert.equal(fx.timers.length, 0, 'no further poll once maxtries is reached');
        assert.equal(fx.reloads.length, 0);
        assert.equal(fx.nodes[0].text.textContent, pendingconfig.labels.timeout);
        assert.equal(fx.nodes[0].retry.hidden, false, 'the retry button must be revealed on giveUp');
    });

    test(`${implementation}: clicking the retry button restarts polling from scratch`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:c:20260101-20260215'}]);
        let calls = 0;
        const exportsobj = loadPending(fx, async() => {
            calls++;
            // The first maxtries calls never resolve, then a retry poll succeeds immediately --
            // exactly the scenario this fix targets (the backend now builds inline on the retry).
            return calls <= pendingconfig.maxtries
                ? {ok: true, json: async() => ({success: true, ready: false, retryafter: 5})}
                : {ok: true, json: async() => ({success: true, ready: true, retryafter: 0})};
        });
        exportsobj.initPending(pendingconfig);
        for (let i = 0; i < pendingconfig.maxtries; i++) {
            await fx.tick();
        }
        assert.equal(fx.nodes[0].retry.hidden, false);

        await fx.nodes[0].retry.click();
        for (let i = 0; i < 5; i++) {
            await Promise.resolve();
        }

        assert.equal(fx.reloads.length, 1, 'the retried poll succeeded and reloaded the page');
        assert.equal(fx.nodes[0].text.textContent, 'Calculando…', 'the original pending text is restored');
    });

    test(`${implementation}: a 5xx status backs off instead of giving up immediately (transient, not permanent)`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => ({ok: false, status: 502, json: async() => { throw new Error('not json'); }}));
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.timers.length, 1, 'a 5xx must keep polling, not give up');
        assert.equal(fx.timers[0].delay, 5000, 'first transient failure backs off to the base interval');
        assert.notEqual(fx.nodes[0].text.textContent, pendingconfig.labels.timeout);
    });

    test(`${implementation}: a non-JSON body (e.g. an HTML 502 page) is treated as transient, not a silent no-op`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => ({ok: true, json: async() => { throw new SyntaxError('Unexpected token <'); }}));
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.timers.length, 1, 'a non-JSON body must still be retried, not silently dropped');
        assert.equal(fx.timers[0].delay, 5000);
    });

    test(`${implementation}: repeated transient failures back off 5s->10s->20s and cap, giving up on a streak`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const manytries = {...pendingconfig, maxtries: 100, maxfailures: 3};
        const exportsobj = loadPending(fx, async() => { throw new Error('offline'); });
        exportsobj.initPending(manytries);

        await fx.tick();
        assert.equal(fx.timers[0].delay, 5000, 'failure 1: base interval');
        await fx.tick();
        assert.equal(fx.timers[0].delay, 10000, 'failure 2: doubled');
        await fx.tick();
        assert.equal(fx.timers.length, 0, 'failure 3 hits maxfailures: gives up');
        assert.equal(fx.nodes[0].text.textContent, pendingconfig.labels.timeout);
        assert.equal(fx.nodes[0].retry.hidden, false);
    });

    test(`${implementation}: a "not ready yet" answer resets the transient-failure streak`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        let calls = 0;
        const manytries = {...pendingconfig, maxtries: 100, maxfailures: 2};
        const exportsobj = loadPending(fx, async() => {
            calls++;
            if (calls === 2) {
                return {ok: true, json: async() => ({success: true, ready: false, retryafter: 5})};
            }
            throw new Error('offline');
        });
        exportsobj.initPending(manytries);

        await fx.tick(); // failure 1 (delay 5000).
        await fx.tick(); // a clean "not ready" answer: streak resets.
        await fx.tick(); // failure 1 again (streak was reset, not failure 2 -> no giveUp yet).
        assert.equal(fx.timers.length, 1, 'the reset streak must not have hit maxfailures yet');
        assert.equal(fx.timers[0].delay, 5000);
    });

    test(`${implementation}: initPending reads EXACTLY success/ready -- a look-alike key never reloads`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => ({ok: true, json: async() => ({ok: true, isready: true, done: true})}));
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.reloads.length, 0);
    });

    test(`${implementation}: initPending stops with the timeout label on a denied/invalid (4xx) response`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => ({ok: false, status: 403, json: async() => ({success: false, errorcode: 'accessdenied'})}));
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.timers.length, 0);
        assert.equal(fx.nodes[0].text.textContent, pendingconfig.labels.timeout);
    });

    test(`${implementation}: initPending keeps polling through a transient network failure`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => { throw new Error('offline'); });
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.timers.length, 1);
        assert.equal(fx.timers[0].delay, 5000);
    });

    test(`${implementation}: blocks waiting on the same group share ONE poll with every key`, async() => {
        const fx = pendingFixture([
            {groupid: '0', since: '1', keys: 'matrix:last30,findings:last30'},
            {groupid: '0', since: '1', keys: 'calgrid:last30,matrix:last30'},
            {groupid: '4', since: '1', keys: 'matrix:last30'},
        ]);
        const exportsobj = loadPending(fx, async() => ({ok: true, json: async() => ({success: true, ready: false, retryafter: 5})}));
        exportsobj.initPending(pendingconfig);
        assert.equal(fx.timers.length, 2, 'one poll chain per distinct group, not per block');

        await fx.tick();
        await fx.tick();
        const sent = fx.requests.map(request => [request.options.body.get('groupid'), request.options.body.getAll('keys[]')]);
        assert.deepEqual(sent, [
            ['0', ['matrix:last30', 'findings:last30', 'calgrid:last30']],
            ['4', ['matrix:last30']],
        ]);
    });

    test(`${implementation}: a shared poll that gives up updates every block it serves`, async() => {
        const fx = pendingFixture([
            {groupid: '0', since: '1', keys: 'matrix:last30'},
            {groupid: '0', since: '1', keys: 'calgrid:last30'},
        ]);
        const exportsobj = loadPending(fx, async() => ({ok: false, status: 403, json: async() => ({success: false})}));
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.nodes[0].text.textContent, pendingconfig.labels.timeout);
        assert.equal(fx.nodes[1].text.textContent, pendingconfig.labels.timeout);
        assert.equal(fx.nodes[1].retry.hidden, false);
    });

    test(`${implementation}: initPending is a no-op without pending blocks and never wires a block twice`, async() => {
        const empty = pendingFixture([]);
        loadPending(empty, async() => ({ok: true, json: async() => ({})})).initPending(pendingconfig);
        assert.equal(empty.timers.length, 0);

        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => ({ok: true, json: async() => ({success: true, ready: false})}));
        exportsobj.initPending(pendingconfig);
        exportsobj.initPending(pendingconfig);
        assert.equal(fx.timers.length, 1, 'one poll chain per block despite two initPending() calls');
    });
}

test('JS<->PHP contract: snapshot::status() only ever returns exactly {success, ready, retryafter}', () => {
    const php = fs.readFileSync(path.join(pluginroot, 'classes/local/snapshot.php'), 'utf8');
    const start = php.indexOf('public static function status(');
    assert.ok(start > -1, 'snapshot::status() exists');
    const end = php.indexOf('\n    }\n', start);
    const body = php.slice(start, end);
    const returns = [...body.matchAll(/return\s+\[([^\]]*)\];/g)].map(match => match[1]);
    assert.ok(returns.length > 0, 'status() has array returns');
    for (const literal of returns) {
        const keys = [...literal.matchAll(/'(\w+)'\s*=>/g)].map(match => match[1]).sort();
        assert.deepEqual(keys, ['ready', 'retryafter', 'success']);
    }
});

test('JS<->PHP contract: the poll sends exactly the params ajax/snapshot_status.php reads', () => {
    const php = fs.readFileSync(path.join(pluginroot, 'ajax/snapshot_status.php'), 'utf8');
    for (const param of ['courseid', 'groupid', 'since', 'keys']) {
        assert.match(php, new RegExp(`_param(?:_array)?\\('${param}'`), `endpoint reads ${param}`);
    }
    assert.match(php, /require_sesskey\(\)/);
    assert.match(php, /required_param_array\('keys'/, 'keys is an array param (keys[]=...)');
    assert.match(source, /'keys\[\]'/);
    assert.match(source, /sesskey/);
});

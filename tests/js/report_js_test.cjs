// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.

/**
 * Report bootstrap regression tests: the "Refresh now" control, its "new data" watcher and the
 * per-tab "Calculating…" poll, all through the web service repository
 * (local_datacurso_heatmap/local/report/repository, core/ajax).
 * Run: node --test tests/js/report_js_test.cjs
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
const repositorymodule = './local/report/repository';

/** Minimal DOM fixture: a report root with a refresh button and a status region. */
function fixture() {
    const listeners = {};
    const button = {
        dataset: {courseid: '2'},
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
 * A fake repository: records every call and answers with the given handlers.
 *
 * @param {Object} handlers requestRefresh/getRefreshStatus/getSnapshotStatus implementations.
 * @return {Object} The repository, with its `calls` log.
 */
const fakeRepository = (handlers = {}) => {
    const calls = [];
    const wrap = name => async(...args) => {
        calls.push({name, args});
        if (!handlers[name]) {
            throw new Error(`unexpected ${name}`);
        }
        return handlers[name](...args);
    };
    return {
        calls,
        requestRefresh: wrap('requestRefresh'),
        getRefreshStatus: wrap('getRefreshStatus'),
        getSnapshotStatus: wrap('getSnapshotStatus'),
    };
};

/**
 * Evaluate the module (ES source with its import and `export` prefixes stripped, or the AMD
 * distribution build) in a fresh vm context carrying the given globals, and return its exports.
 *
 * @param {boolean} amd Whether to load the AMD build instead of the ES source.
 * @param {Object} globals Globals exposed to the module (document, setTimeout, window...).
 * @param {Object} repository Fake repository module.
 * @return {Object} The module's exports.
 */
const loadModule = (amd, globals, repository) => {
    const context = {console, ...globals};
    if (amd) {
        let exports;
        context.define = (name, dependencies, factory) => {
            assert.equal(name, 'local_datacurso_heatmap/report');
            assert.deepEqual(Array.from(dependencies), ['exports', repositorymodule]);
            const exportsobj = {};
            exports = factory(exportsobj, repository) || exportsobj;
        };
        vm.runInNewContext(runtime, context, {filename: 'report.min.js'});
        return exports;
    }
    Object.assign(context, {
        requestRefresh: repository.requestRefresh,
        getRefreshStatus: repository.getRefreshStatus,
        getSnapshotStatus: repository.getSnapshotStatus,
    });
    vm.createContext(context);
    const code = source.replace(/^import [^;]+;$/gm, '').replace(/^export const /gm, 'const ');
    vm.runInContext(code + '\nthis.module = {init, initPending};', context);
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
    const document = {
        querySelector() { return null; },
        querySelectorAll(selector) {
            assert.equal(selector, '[data-region="snapshot-pending"]');
            return nodes;
        },
    };
    const window = {location: {reload() { reloads.push(true); }}};
    const setTimeout = (fn, delay) => { timers.push({fn, delay}); return timers.length; };
    /** Run the next queued timer and let its async chain settle. */
    const tick = async() => {
        const next = timers.shift();
        assert.ok(next, 'expected a scheduled poll');
        await next.fn();
        for (let i = 0; i < 5; i++) {
            await Promise.resolve();
        }
        return next;
    };
    return {nodes, timers, reloads, document, window, setTimeout, tick};
}

const pendingconfig = {
    courseid: 2,
    interval: 5000,
    maxtries: 3,
    labels: {timeout: 'Sigue calculando, recargá más tarde.'},
};

/** A copy of a value made in this realm, so values built inside the vm compare structurally. */
const plain = value => JSON.parse(JSON.stringify(value));

/** A server-side refusal as core/ajax rejects it. */
const refusal = errorcode => Object.assign(new Error(errorcode), {errorcode});

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const run = async(refresh) => {
        const {root, button, status, listeners, document} = fixture();
        const repository = fakeRepository({requestRefresh: refresh});
        const exportsobj = loadModule(amd, {document}, repository);
        exportsobj.init(config);
        await listeners.click[0]();
        return {button, status, root, repository};
    };

    test(`${implementation}: a queued refresh asks the web service for the page course and shows the queued label`, async() => {
        const {status, repository} = await run(async() => ({queued: true, retryafter: 0}));
        assert.equal(status.textContent, 'Encolado');
        assert.deepEqual(plain(repository.calls[0]), {name: 'requestRefresh', args: [2]});
    });

    test(`${implementation}: a refresh inside the cooldown shows the retry-after label`, async() => {
        const {status} = await run(async() => ({queued: false, retryafter: 42}));
        assert.equal(status.textContent, 'Esperá 42 s');
    });

    test(`${implementation}: a refused refresh shows the error label instead of throwing`, async() => {
        const {status} = await run(async() => { throw refusal('accessdenied'); });
        assert.equal(status.textContent, 'Error');
    });

    test(`${implementation}: a network failure shows the error label instead of throwing`, async() => {
        const {status} = await run(async() => { throw new Error('offline'); });
        assert.equal(status.textContent, 'Error');
    });

    test(`${implementation}: an answer without queued nor a wait shows the error label`, async() => {
        const {status} = await run(async() => ({queued: false, retryafter: 0}));
        assert.equal(status.textContent, 'Error');
    });

    test(`${implementation}: the button is re-enabled after the request settles`, async() => {
        const {button} = await run(async() => ({queued: true, retryafter: 0}));
        assert.equal(button.disabled, false);
    });

    test(`${implementation}: does not wire twice on the same root`, async() => {
        const {listeners, document} = fixture();
        const exportsobj = loadModule(amd, {document}, fakeRepository());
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
    const watchconfig = {...config, token: '100-5', interval: 15000, maxtries: 3};
    const loadWatch = (fx, tokens) => {
        fx.repository = fakeRepository({
            requestRefresh: async() => ({queued: true, retryafter: 0}),
            getRefreshStatus: async() => {
                const token = tokens.shift();
                if (token instanceof Error) {
                    throw token;
                }
                return {token};
            },
        });
        return loadModule(amd, {document: fx.document, window: fx.window, setTimeout: fx.setTimeout}, fx.repository);
    };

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
        assert.deepEqual(plain(fx.repository.calls[1]), {name: 'getRefreshStatus', args: [2, []]});
    });

    test(`${implementation}: the checks send the groups the page shows, so a group view rebuild reloads it`, async() => {
        const fx = watchFixture({stale: true});
        loadWatch(fx, ['115-9']).init({...watchconfig, groupids: [7, 9]});
        await fx.tick();
        assert.deepEqual(plain(fx.repository.calls[0]), {name: 'getRefreshStatus', args: [2, [7, 9]]});
    });

    // Case: MDL-E2E-012.
    test(`${implementation}: with the background update notice the view reloads itself when it ends`, async() => {
        const fx = watchFixture({stale: true});
        loadWatch(fx, ['115-9']).init(watchconfig);
        assert.equal(fx.timers.length, 1, 'checks without any click');
        await fx.tick();
        assert.equal(fx.reloads.length, 1);
    });

    test(`${implementation}: a failed check waits for the next one`, async() => {
        const fx = watchFixture({stale: true});
        loadWatch(fx, [refusal('refreshstatusfailed'), '115-9']).init(watchconfig);
        await fx.tick();
        assert.equal(fx.reloads.length, 0);
        assert.equal(fx.timers.length, 1);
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

    const loadPending = (fx, status) => {
        fx.repository = fakeRepository({getSnapshotStatus: status});
        return loadModule(amd, {document: fx.document, window: fx.window, setTimeout: fx.setTimeout}, fx.repository);
    };
    const pendingCalls = fx => fx.repository.calls.filter(call => call.name === 'getSnapshotStatus');

    test(`${implementation}: initPending asks for courseid/groupid/since/keys and reloads once ready`, async() => {
        const fx = pendingFixture([{groupid: '5', since: '1700000000', keys: 'matrix:last30,findings:start180'}]);
        let calls = 0;
        const exportsobj = loadPending(fx, async() => {
            calls++;
            if (calls < 2) {
                return {ready: false, retryafter: 5};
            }
            return {ready: true, retryafter: 0};
        });
        exportsobj.initPending(pendingconfig);
        assert.equal(fx.timers.length, 1, 'first poll is scheduled, never fired synchronously');
        assert.equal(fx.timers[0].delay, 5000);

        await fx.tick();
        assert.equal(fx.reloads.length, 0, 'not ready yet: no reload');
        assert.equal(fx.timers.length, 1, 'not ready: another poll scheduled');
        assert.deepEqual(plain(pendingCalls(fx)[0].args), [2, 5, 1700000000, ['matrix:last30', 'findings:start180']]);

        await fx.tick();
        assert.equal(fx.reloads.length, 1, 'ready: page reloaded exactly once');
        assert.equal(fx.timers.length, 0, 'ready: polling stops');
    });

    test(`${implementation}: initPending honours retryafter (seconds) as the next poll delay`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'calgrid:last30'}]);
        const exportsobj = loadPending(fx, async() => ({ready: false, retryafter: 12}));
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.timers[0].delay, 12000);
    });

    test(`${implementation}: initPending shows the timeout label and reveals the retry button after maxtries`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:c:20260101-20260215'}]);
        const exportsobj = loadPending(fx, async() => ({ready: false, retryafter: 5}));
        exportsobj.initPending(pendingconfig);
        for (let i = 0; i < pendingconfig.maxtries; i++) {
            await fx.tick();
        }
        assert.equal(pendingCalls(fx).length, 3);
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
            if (calls <= pendingconfig.maxtries) {
                return {ready: false, retryafter: 5};
            }
            return {ready: true, retryafter: 0};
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

    test(`${implementation}: a server failure (statusfailed) backs off instead of giving up immediately`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => { throw refusal('statusfailed'); });
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.timers.length, 1, 'a server failure must keep polling, not give up');
        assert.equal(fx.timers[0].delay, 5000, 'first transient failure backs off to the base interval');
        assert.notEqual(fx.nodes[0].text.textContent, pendingconfig.labels.timeout);
    });

    test(`${implementation}: a failure without an error code (an HTML 502 page, offline) is transient`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => { throw new SyntaxError('Unexpected token <'); });
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.timers.length, 1, 'a failure without a code must still be retried, not silently dropped');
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
                return {ready: false, retryafter: 5};
            }
            throw new Error('offline');
        });
        exportsobj.initPending(manytries);

        await fx.tick(); // Failure 1 (delay 5000).
        await fx.tick(); // A clean "not ready" answer: streak resets.
        await fx.tick(); // Failure 1 again (streak was reset, not failure 2 -> no giveUp yet).
        assert.equal(fx.timers.length, 1, 'the reset streak must not have hit maxfailures yet');
        assert.equal(fx.timers[0].delay, 5000);
    });

    test(`${implementation}: initPending reads EXACTLY ready -- a look-alike key never reloads`, async() => {
        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => ({ok: true, isready: true, done: true}));
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.reloads.length, 0);
    });

    for (const errorcode of ['accessdenied', 'invalidrequest', 'invalidgroup', 'unavailable', 'requirelogin']) {
        test(`${implementation}: initPending stops with the timeout label on a refused poll (${errorcode})`, async() => {
            const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
            const exportsobj = loadPending(fx, async() => { throw refusal(errorcode); });
            exportsobj.initPending(pendingconfig);
            await fx.tick();
            assert.equal(fx.timers.length, 0);
            assert.equal(fx.nodes[0].text.textContent, pendingconfig.labels.timeout);
        });
    }

    test(`${implementation}: blocks waiting on the same group share ONE poll with every key`, async() => {
        const fx = pendingFixture([
            {groupid: '0', since: '1', keys: 'matrix:last30,findings:last30'},
            {groupid: '0', since: '1', keys: 'calgrid:last30,matrix:last30'},
            {groupid: '4', since: '1', keys: 'matrix:last30'},
        ]);
        const exportsobj = loadPending(fx, async() => ({ready: false, retryafter: 5}));
        exportsobj.initPending(pendingconfig);
        assert.equal(fx.timers.length, 2, 'one poll chain per distinct group, not per block');

        await fx.tick();
        await fx.tick();
        const sent = plain(pendingCalls(fx).map(call => [call.args[1], call.args[3]]));
        assert.deepEqual(sent, [
            [0, ['matrix:last30', 'findings:last30', 'calgrid:last30']],
            [4, ['matrix:last30']],
        ]);
    });

    test(`${implementation}: a shared poll that gives up updates every block it serves`, async() => {
        const fx = pendingFixture([
            {groupid: '0', since: '1', keys: 'matrix:last30'},
            {groupid: '0', since: '1', keys: 'calgrid:last30'},
        ]);
        const exportsobj = loadPending(fx, async() => { throw refusal('accessdenied'); });
        exportsobj.initPending(pendingconfig);
        await fx.tick();
        assert.equal(fx.nodes[0].text.textContent, pendingconfig.labels.timeout);
        assert.equal(fx.nodes[1].text.textContent, pendingconfig.labels.timeout);
        assert.equal(fx.nodes[1].retry.hidden, false);
    });

    test(`${implementation}: initPending is a no-op without pending blocks or a course, and never wires a block twice`, async() => {
        const empty = pendingFixture([]);
        loadPending(empty, async() => ({ready: false, retryafter: 0})).initPending(pendingconfig);
        assert.equal(empty.timers.length, 0);

        const nocourse = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        loadPending(nocourse, async() => ({ready: false, retryafter: 0})).initPending({...pendingconfig, courseid: 0});
        assert.equal(nocourse.timers.length, 0);

        const fx = pendingFixture([{groupid: '0', since: '1', keys: 'matrix:last7'}]);
        const exportsobj = loadPending(fx, async() => ({ready: false}));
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

test('JS<->PHP contract: the report reaches the server only through the repository, never fetch()', () => {
    assert.doesNotMatch(source, /fetch\(/);
    assert.doesNotMatch(source, /sesskey/);
    assert.match(source, /from '\.\/local\/report\/repository'/);
});

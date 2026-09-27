// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.

/**
 * Report bootstrap regression tests (B8 rewrite: the iframe/course-preview logic is gone; this
 * module now only wires the "actualizar ahora" refresh control, D7/DD11).
 * Run: node --test public/local/datcursoheatmap/tests/report_js_test.cjs
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const pluginroot = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(pluginroot, 'amd/src/report.js'), 'utf8');
const runtime = fs.readFileSync(path.join(pluginroot, 'amd/build/report.min.js'), 'utf8');

/** Minimal DOM fixture: a report root with a refresh button and a status region. */
function fixture() {
    const listeners = {};
    const button = {
        dataset: {endpoint: '/local/datcursoheatmap/ajax/refresh.php', sesskey: 'sk', courseid: '2'},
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
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datcursoheatmap-report"]'); return root; }};
    return {root, button, status, listeners, document};
}

const loadAmd = (document, fetchimpl) => {
    let exports;
    vm.runInNewContext(runtime, {
        document, URLSearchParams, fetch: fetchimpl,
        define(name, dependencies, factory) {
            assert.equal(name, 'local_datcursoheatmap/report');
            assert.equal(dependencies.length, 0);
            exports = factory();
        },
    }, {filename: 'report.min.js'});
    return exports;
};

const config = {labels: {refreshqueued: 'Encolado', refreshthrottled: 'Esperá %d s', refresherror: 'Error'}};

for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    const run = async(fetchimpl) => {
        const {root, button, status, listeners, document} = fixture();
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(document, fetchimpl);
        } else {
            const context = {document, URLSearchParams, fetch: fetchimpl, console};
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        exportsobj.init(config);
        await listeners.click[0]();
        return {button, status};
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
        const {root, listeners, document} = fixture();
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(document, async() => ({ok: true, json: async() => ({success: true, queued: true})}));
        } else {
            const context = {document, URLSearchParams, fetch: async() => ({ok: true, json: async() => ({success: true, queued: true})}), console};
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        exportsobj.init(config);
        exportsobj.init(config);
        assert.equal(listeners.click.length, 1, 'listener bound exactly once despite two init() calls');
    });
}

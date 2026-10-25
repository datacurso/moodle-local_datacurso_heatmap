/* Unit tests for the main-area WAI-ARIA tablist (item 1: Mapa del curso / Calendario 7x24 /
   Antes-después / Hallazgos). */
'use strict';
// Cases: MDL-UNIT-014.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/tabs.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/tabs.min.js'), 'utf8');

const TAB_NAMES = ['map', 'calendar', 'compare', 'findings'];

function classListStub() {
    const classes = new Set();
    return {
        toggle(name, force) {
            const add = force === undefined ? !classes.has(name) : force;
            add ? classes.add(name) : classes.delete(name);
        },
        contains(name) { return classes.has(name); },
    };
}

function makeTab(name) {
    const listeners = {};
    return {
        dataset: {tab: name},
        tabIndex: -1,
        classList: classListStub(),
        _selected: 'false',
        _focused: false,
        setAttribute(attr, value) { if (attr === 'aria-selected') { this._selected = value; } },
        getAttribute(attr) { return attr === 'aria-selected' ? this._selected : null; },
        addEventListener(evt, fn) { listeners[evt] = [...(listeners[evt] || []), fn]; },
        fire(evt, event) { (listeners[evt] || []).forEach(fn => fn(event)); },
        focus() { this._focused = true; },
    };
}

function makeForm(tabtarget) {
    const listeners = {};
    return {
        action: `https://example.test/view.php?tab=${tabtarget}`,
        dataset: {tabTarget: tabtarget},
        addEventListener(evt, fn) { listeners[evt] = [...(listeners[evt] || []), fn]; },
        fire(evt) { (listeners[evt] || []).forEach(fn => fn()); },
    };
}

function makeResetLink(tabtarget) {
    const listeners = {};
    return {
        href: `https://example.test/view.php?reset=${tabtarget}`,
        dataset: {tabTarget: tabtarget},
        addEventListener(evt, fn) { listeners[evt] = [...(listeners[evt] || []), fn]; },
        fire(evt) { (listeners[evt] || []).forEach(fn => fn()); },
    };
}

function fixture({initialHash = ''} = {}) {
    const tabs = TAB_NAMES.map(makeTab);
    tabs[0]._selected = 'true'; // Server default: "Mapa del curso" starts active.
    const panels = Object.fromEntries(TAB_NAMES.map(name => [name, {hidden: name !== 'map'}]));
    const forms = {
        map: makeForm('map'),
        compare: makeForm('compare'),
    };
    const analysisform = makeForm('');
    analysisform.action = 'https://example.test/view.php';
    const resetlinks = {
        map: makeResetLink('map'),
        compare: makeResetLink('compare'),
    };
    const tablist = {};
    const location = {hash: initialHash};
    // Mirrors a real history.replaceState(): it changes the URL, and location.hash reflects that.
    const history = {
        replaceState(state, title, url) {
            const hashindex = url.indexOf('#');
            location.hash = hashindex === -1 ? '' : url.slice(hashindex);
        },
    };
    const root = {
        dataset: {},
        querySelector(selector) {
            if (selector.includes('tablist')) {
                return tablist;
            }
            const panelmatch = selector.match(/data-tab-panel="([^"]+)"/);
            if (panelmatch) {
                return panels[panelmatch[1]] || null;
            }
            return null;
        },
        querySelectorAll(selector) {
            if (selector.includes('role="tab"')) {
                return tabs;
            }
            if (selector.includes('tab-filters-form')) {
                return [forms.map, forms.compare];
            }
            if (selector.includes('reset-filters')) {
                return [resetlinks.map, resetlinks.compare];
            }
            if (selector.includes('analysis-form')) {
                return [analysisform];
            }
            return [];
        },
    };
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; }};
    return {root, tabs, panels, forms, resetlinks, analysisform, document, history, location};
}

const loadAmd = (document, history, location) => {
    let exports;
    vm.runInNewContext(runtime, {
        document, history, location,
        // Grunt's real AMD build (rollup, exports-interop) calls the factory with an `exports`
        // object as its first argument and mutates it, rather than returning it, and depends on
        // `['exports']` rather than nothing.
        define(name, dependencies, factory) {
            assert.equal(name, 'local_datacurso_heatmap/tabs');
            // A cross-realm array (from vm.runInNewContext's own realm) fails a strict deepEqual
            // against this realm's Array, so compare shape manually instead.
            assert.equal(dependencies.length, 1);
            assert.equal(dependencies[0], 'exports');
            const exportsobj = {};
            exports = factory(exportsobj) || exportsobj;
        },
    }, {filename: 'tabs.min.js'});
    return exports;
};

for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    const run = (options) => {
        const fx = fixture(options);
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(fx.document, fx.history, fx.location);
        } else {
            const context = {document: fx.document, history: fx.history, location: fx.location, console};
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        exportsobj.init();
        return fx;
    };

    test(`${implementation}: defaults to the server-marked active tab (Mapa del curso)`, () => {
        const {tabs, panels} = run();
        assert.equal(tabs[0].getAttribute('aria-selected'), 'true');
        assert.equal(panels.map.hidden, false);
        assert.equal(panels.calendar.hidden, true);
    });

    test(`${implementation}: clicking a tab shows only its own panel and updates aria-selected/tabindex`, () => {
        const {tabs, panels} = run();
        tabs[1].fire('click');
        assert.equal(tabs[0].getAttribute('aria-selected'), 'false');
        assert.equal(tabs[0].tabIndex, -1);
        assert.equal(tabs[1].getAttribute('aria-selected'), 'true');
        assert.equal(tabs[1].tabIndex, 0);
        assert.equal(panels.map.hidden, true);
        assert.equal(panels.calendar.hidden, false);
    });

    test(`${implementation}: ArrowRight moves to the next tab and wraps from the last to the first`, () => {
        const {tabs} = run();
        tabs[0].fire('keydown', {key: 'ArrowRight', preventDefault() {}});
        assert.equal(tabs[1].getAttribute('aria-selected'), 'true');
        assert.equal(tabs[1]._focused, true, 'arrow navigation must move focus, unlike a click');

        tabs[1].fire('keydown', {key: 'ArrowLeft', preventDefault() {}});
        assert.equal(tabs[0].getAttribute('aria-selected'), 'true');
    });

    test(`${implementation}: Home/End jump to the first/last tab`, () => {
        const {tabs} = run();
        tabs[0].fire('keydown', {key: 'End', preventDefault() {}});
        assert.equal(tabs[3].getAttribute('aria-selected'), 'true');
        tabs[3].fire('keydown', {key: 'Home', preventDefault() {}});
        assert.equal(tabs[0].getAttribute('aria-selected'), 'true');
    });

    test(`${implementation}: a matching URL hash restores that tab on init, not the server default`, () => {
        const {tabs, panels} = run({initialHash: '#dchm-tab=findings'});
        assert.equal(tabs[3].getAttribute('aria-selected'), 'true');
        assert.equal(panels.findings.hidden, false);
        assert.equal(panels.map.hidden, true);
    });

    test(`${implementation}: an unrecognised hash falls back to the server-marked active tab`, () => {
        const {tabs} = run({initialHash: '#unrelated'});
        assert.equal(tabs[0].getAttribute('aria-selected'), 'true');
    });

    test(`${implementation}: submitting a tab's own filters form appends THAT tab's own hash ` +
        '(independent of whichever tab is currently open)', () => {
        const {tabs, forms} = run();
        // The compare tab is the one currently open, but the map tab's own form must still return
        // to the MAP tab on submit -- it never reads the currently active tab's hash.
        tabs[2].fire('click');
        forms.map.fire('submit');
        assert.ok(forms.map.action.endsWith('#dchm-tab=map'), forms.map.action);
        forms.compare.fire('submit');
        assert.ok(forms.compare.action.endsWith('#dchm-tab=compare'), forms.compare.action);
    });

    test(`${implementation}: clicking a tab's own "Restablecer" link appends THAT tab's own hash`, () => {
        const {tabs, resetlinks} = run();
        tabs[2].fire('click');
        resetlinks.map.fire('click');
        assert.ok(resetlinks.map.href.endsWith('#dchm-tab=map'), resetlinks.map.href);
        resetlinks.compare.fire('click');
        assert.ok(resetlinks.compare.href.endsWith('#dchm-tab=compare'), resetlinks.compare.href);
    });

    // Case: MDL-INT-042.
    test(`${implementation}: the AI analysis request reopens the tab that is active when it is sent`, () => {
        const {tabs, analysisform} = run();
        tabs[2].fire('click');
        analysisform.fire('submit');
        assert.equal(analysisform.action, 'https://example.test/view.php#dchm-tab=' + tabs[2].dataset.tab);
    });
}

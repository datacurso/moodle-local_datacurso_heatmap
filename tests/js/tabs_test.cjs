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
const selectorssource = fs.readFileSync(path.join(plugin, 'amd/src/local/tabs/selectors.js'), 'utf8');
const selectorsruntime = fs.readFileSync(path.join(plugin, 'amd/build/local/tabs/selectors.min.js'), 'utf8');
const SELECTORS_MODULE = 'local_datacurso_heatmap/local/tabs/selectors';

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

function makeSelect(value) {
    const listeners = {};
    return {
        value,
        addEventListener(evt, fn) { listeners[evt] = [...(listeners[evt] || []), fn]; },
        fire(evt) { (listeners[evt] || []).forEach(fn => fn()); },
    };
}

/** Minimal stand-in for the DOM Event constructor (the calendar view dispatches a resize). */
class FakeEvent {
    constructor(type) {
        this.type = type;
    }
}

function makeStorage() {
    const items = new Map();
    return {
        getItem(key) { return items.has(key) ? items.get(key) : null; },
        setItem(key, value) { items.set(key, String(value)); },
        removeItem(key) { items.delete(key); },
    };
}

function fixture({initialHash = '', withSelect = true, storage = makeStorage(), names = TAB_NAMES} = {}) {
    const tabs = names.map(makeTab);
    tabs[0]._selected = 'true'; // Server default: the first view starts active.
    const panels = Object.fromEntries(names.map(name => [name, {hidden: name !== names[0]}]));
    const forms = {
        map: makeForm('map'),
        compare: makeForm('compare'),
    };
    const resetlinks = {
        map: makeResetLink('map'),
        compare: makeResetLink('compare'),
    };
    const tablist = {};
    const filterpanels = Object.fromEntries(names.map(name => [name, {open: false}]));
    const tabselect = withSelect ? makeSelect(names[0]) : null;
    const location = {hash: initialHash};
    // Mirrors a real history.replaceState(): it changes the URL, and location.hash reflects that.
    const seturl = url => {
        const hashindex = url.indexOf('#');
        location.hash = hashindex === -1 ? '' : url.slice(hashindex);
    };
    const history = {
        pushed: [],
        replaceState(state, title, url) {
            seturl(url);
        },
        pushState(state, title, url) {
            this.pushed.push(url);
            seturl(url);
        },
    };
    const windowlisteners = {};
    const window = {
        addEventListener(evt, fn) { windowlisteners[evt] = [...(windowlisteners[evt] || []), fn]; },
        fire(evt) { (windowlisteners[evt] || []).forEach(fn => fn({type: evt})); },
        dispatchEvent() { return true; },
    };
    const root = {
        dataset: {},
        querySelector(selector) {
            if (selector.includes('tablist')) {
                return tablist;
            }
            if (selector.includes('tabselect')) {
                return tabselect;
            }
            const filtersmatch = selector.match(/data-region="filters-panel-([^"]+)"/);
            if (filtersmatch) {
                return filterpanels[filtersmatch[1]] || null;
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
            return [];
        },
    };
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; }};
    return {root, tabs, panels, forms, resetlinks, tabselect, filterpanels, storage, document, history, location, window};
}

/**
 * The selectors module, evaluated the same way as the module under test (ES source or AMD build).
 *
 * @param {boolean} amd Whether to evaluate the AMD build.
 * @returns {object} The selectors module's default export.
 */
const loadSelectors = amd => {
    if (!amd) {
        const context = {};
        vm.createContext(context);
        vm.runInContext(selectorssource.replace('export default', 'this.selectors ='), context);
        return context.selectors;
    }
    let selectors;
    vm.runInNewContext(selectorsruntime, {
        define(name, dependencies, factory) {
            assert.equal(name, SELECTORS_MODULE);
            const exportsobj = {};
            factory(exportsobj);
            selectors = exportsobj.default;
        },
    }, {filename: 'selectors.min.js'});
    return selectors;
};

const loadAmd = (document, history, location, sessionStorage, window) => {
    let exports;
    vm.runInNewContext(runtime, {
        document, history, location, sessionStorage, window, Event: FakeEvent,
        // Grunt's real AMD build (rollup, exports-interop) calls the factory with an `exports`
        // object as its first argument and mutates it, rather than returning it, and depends on
        // `['exports']` rather than nothing.
        define(name, dependencies, factory) {
            assert.equal(name, 'local_datacurso_heatmap/tabs');
            // A cross-realm array (from vm.runInNewContext's own realm) fails a strict deepEqual
            // against this realm's Array, so compare shape manually instead.
            assert.equal(dependencies[0], 'exports');
            assert.equal(dependencies[1], SELECTORS_MODULE);
            const exportsobj = {};
            exports = factory(exportsobj, {__esModule: true, default: loadSelectors(true)}) || exportsobj;
        },
    }, {filename: 'tabs.min.js'});
    return exports;
};

for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    const run = (options) => {
        const fx = fixture(options);
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(fx.document, fx.history, fx.location, fx.storage, fx.window);
        } else {
            const context = {document: fx.document, history: fx.history, location: fx.location, console,
                sessionStorage: fx.storage, window: fx.window, Event: FakeEvent,
                Selectors: loadSelectors(false)};
            vm.createContext(context);
            const body = code.replace(/^import Selectors from '[^']+';$/m, '').replace('export const init', 'const init');
            vm.runInContext(body + '\nthis.module = {init};', context);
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

    test(`${implementation}: opening a view adds a history entry, so Back returns to the previous view`, () => {
        const {tabs, history, tabselect} = run();
        assert.deepEqual(history.pushed, [], 'loading the page never adds an entry');
        tabs[1].fire('click');
        tabs[1].fire('click');
        tabselect.value = 'findings';
        tabselect.fire('change');
        tabs[3].fire('keydown', {key: 'Home', preventDefault() {}});
        assert.deepEqual(history.pushed, ['#dchm-tab=calendar', '#dchm-tab=findings', '#dchm-tab=map']);
    });

    test(`${implementation}: Back/Forward and a hash typed by hand switch the view without a new entry`, () => {
        const {tabs, panels, history, location, window} = run();
        location.hash = '#dchm-tab=findings';
        window.fire('hashchange');
        assert.equal(tabs[3].getAttribute('aria-selected'), 'true');
        assert.equal(panels.findings.hidden, false);
        location.hash = '#dchm-tab=calendar';
        window.fire('popstate');
        assert.equal(tabs[1].getAttribute('aria-selected'), 'true');
        location.hash = '#maincontent';
        window.fire('hashchange');
        assert.equal(tabs[1].getAttribute('aria-selected'), 'true', 'another page anchor keeps the view');
        assert.deepEqual(history.pushed, []);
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

    test(`${implementation}: choosing a view in the narrow-screen select shows it without moving focus`, () => {
        const {tabs, panels, tabselect, location} = run();
        tabselect.value = 'compare';
        tabselect.fire('change');
        assert.equal(tabs[2].getAttribute('aria-selected'), 'true');
        assert.equal(tabs[2]._focused, false);
        assert.equal(panels.compare.hidden, false);
        assert.equal(panels.map.hidden, true);
        assert.equal(location.hash, '#dchm-tab=compare');
    });

    test(`${implementation}: clicking a view in the side menu updates the narrow-screen select`, () => {
        const {tabs, tabselect} = run();
        tabs[3].fire('click');
        assert.equal(tabselect.value, 'findings');
    });

    test(`${implementation}: a #dchm-tab link selects the view in the menu and in the select`, () => {
        const {tabs, tabselect} = run({initialHash: '#dchm-tab=compare'});
        assert.equal(tabs[2].getAttribute('aria-selected'), 'true');
        assert.equal(tabselect.value, 'compare');
    });

    test(`${implementation}: the menu still works on a page without the select`, () => {
        const {tabs, panels} = run({withSelect: false});
        tabs[1].fire('click');
        assert.equal(panels.calendar.hidden, false);
    });

    test(`${implementation}: applying a view's filters reopens its filters panel after the reload, once`, () => {
        const first = run();
        assert.equal(first.filterpanels.map.open, false, 'closed by default');
        first.forms.map.fire('submit');

        const reloaded = run({storage: first.storage});
        assert.equal(reloaded.filterpanels.map.open, true, 'the panel the teacher was using stays open');
        assert.equal(reloaded.filterpanels.compare.open, false);

        const later = run({storage: first.storage});
        assert.equal(later.filterpanels.map.open, false, 'a later visit starts closed again');
    });

    test(`${implementation}: the filters panel still works when the browser blocks storage`, () => {
        const blocked = {getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); },
            removeItem() { throw new Error('blocked'); }};
        const {forms, filterpanels} = run({storage: blocked});
        forms.map.fire('submit');
        assert.equal(filterpanels.map.open, false);
    });

    test(`${implementation}: the course map's filters, shown under the Summary, return to the Summary`, () => {
        const {tabs, forms, resetlinks} = run({names: ['summary', ...TAB_NAMES]});
        assert.equal(tabs[0].dataset.tab, 'summary');
        forms.map.fire('submit');
        assert.ok(forms.map.action.endsWith('#dchm-tab=summary'), forms.map.action);
        resetlinks.map.fire('click');
        assert.ok(resetlinks.map.href.endsWith('#dchm-tab=summary'), resetlinks.map.href);
        tabs[1].fire('click');
        forms.map.action = 'https://example.test/view.php';
        forms.map.fire('submit');
        assert.ok(forms.map.action.endsWith('#dchm-tab=map'), 'under the map itself it returns to the map');
    });

    test(`${implementation}: after applying the Summary's filters the shared filters panel stays open`, () => {
        const names = ['summary', ...TAB_NAMES];
        const first = run({names});
        first.forms.map.fire('submit');
        const reloaded = run({names, storage: first.storage, initialHash: '#dchm-tab=summary'});
        assert.equal(reloaded.filterpanels.map.open, true);
    });

    // Case: MDL-INT-042.
    test(`${implementation}: the module no longer wires any AI analysis form`, () => {
        assert.ok(!code.includes('analysis-form'), 'the old AI analysis form handler must be gone.');
    });
}

test('tabs.js reads every selector from local/tabs/selectors', () => {
    assert.match(source, /^import Selectors from 'local_datacurso_heatmap\/local\/tabs\/selectors';$/m);
    assert.doesNotMatch(source, /\[data-region=|\[role=|\[data-tab-panel=/);
});

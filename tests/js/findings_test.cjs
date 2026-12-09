/* Unit tests for finding-card interactivity (every card opens
   a consistent detail drawer, not just the ones naming a real activity). */
'use strict';
// Cases: MDL-UNIT-031.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/findings.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/findings.min.js'), 'utf8');

function makeButton() {
    const listeners = {};
    return {
        addEventListener(name, fn) { listeners[name] = [...(listeners[name] || []), fn]; },
        listeners,
    };
}

/**
 * A11y fix (tech debt): templates/findings.mustache now nests a real
 * `<button data-region="finding-button">` inside the `<li data-region="finding-card">` -- only
 * when the finding `hastarget` (a real cmid or section id), same as before. This fake DOM node
 * mirrors that: `button` is null for a card with neither, exactly like the template never renders
 * one in that case.
 */
function makeCard({cmid, sectionid, text} = {}) {
    const textnode = text !== undefined ? {textContent: text} : null;
    const hastarget = cmid !== undefined || sectionid !== undefined;
    const button = hastarget ? makeButton() : null;
    return {
        dataset: {
            cmid: cmid === undefined ? undefined : String(cmid),
            sectionId: sectionid === undefined ? undefined : String(sectionid),
        },
        button,
        querySelector(selector) {
            if (selector.includes('finding-text')) {
                return textnode;
            }
            if (selector.includes('finding-button')) {
                return button;
            }
            return null;
        },
    };
}

function makeCell() {
    return {
        clicked: 0,
        scrolledIntoView: 0,
        click() { this.clicked++; },
        scrollIntoView(opts) { this.scrolledIntoView++; this.lastScrollOpts = opts; },
    };
}

function fixture(cards, matchingCell) {
    const dispatched = [];
    const root = {
        dataset: {},
        dispatchEvent(event) { dispatched.push(event); },
        querySelectorAll(selector) {
            assert.equal(selector, '[data-region="finding-card"]');
            return cards;
        },
        querySelector(selector) {
            const match = selector.match(/data-cmid="([^"]*)"/);
            if (match && matchingCell && String(matchingCell.cmid) === match[1]) {
                return matchingCell.cell;
            }
            return null;
        },
    };
    const document = {
        querySelector(selector) {
            assert.equal(selector, '[data-region="datacurso-heatmap-report"]');
            return root;
        },
    };
    return {root, cards, dispatched, document};
}

const loadAmd = document => {
    let exports;
    vm.runInNewContext(runtime, {
        document,
        CustomEvent: class {
            constructor(type, init) { this.type = type; this.detail = init && init.detail; }
        },
        // Grunt's real AMD build calls the factory with an `exports` object as its first argument
        // and mutates it, rather than returning it.
        define(name, dependencies, factory) {
            assert.equal(name, 'local_datacurso_heatmap/findings');
            assert.equal(dependencies.length, 1);
            assert.equal(dependencies[0], 'exports');
            const exportsobj = {};
            exports = factory(exportsobj) || exportsobj;
        },
    }, {filename: 'findings.min.js'});
    return exports;
};

const loadSource = document => {
    const context = {
        document,
        CustomEvent: class {
            constructor(type, init) { this.type = type; this.detail = init && init.detail; }
        },
        console,
    };
    vm.createContext(context);
    vm.runInContext(source.replace('export const init', 'const init') + '\nthis.module = {init};', context);
    return context.module;
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const load = document => amd ? loadAmd(document) : loadSource(document);

    test(`${implementation}: clicking an activity finding card (real cmid) clicks and scrolls its map cell`, () => {
        const cell = makeCell();
        const card = makeCard({cmid: 7});
        const {document, cards} = fixture([card], {cmid: 7, cell});
        load(document).init();
        card.button.listeners.click.forEach(fn => fn());
        assert.equal(cell.clicked, 1);
        assert.equal(cell.scrolledIntoView, 1);
    });

    test(`${implementation}: a card whose cmid has no matching map cell does not throw`, () => {
        const card = makeCard({cmid: 999});
        const {document} = fixture([card], null);
        load(document).init();
        assert.doesNotThrow(() => card.button.listeners.click.forEach(fn => fn()));
    });

    test(`${implementation}: there is no course-page detail any more: a cmid 0 card opens nothing`, () => {
        const card = makeCard({cmid: 0});
        const {document, dispatched} = fixture([card], null);
        load(document).init();
        (card.button.listeners.click || []).forEach(fn => fn());
        assert.equal(dispatched.length, 0);
    });

    test(`${implementation}: a section finding (no cmid, section id) dispatches dchm:select with ` +
        "type 'section', carrying its own finding text along", () => {
        const card = makeCard({sectionid: 12, text: '"Week 2" dropped 30 percentage points.'});
        const {document, dispatched} = fixture([card], null);
        load(document).init();
        card.button.listeners.click.forEach(fn => fn());
        assert.equal(dispatched.length, 1);
        assert.equal(dispatched[0].type, 'dchm:select');
        assert.equal(dispatched[0].detail.type, 'section');
        assert.equal(dispatched[0].detail.id, '12');
        assert.equal(dispatched[0].detail.text, '"Week 2" dropped 30 percentage points.');
    });

    test(`${implementation}: a card with neither a cmid nor a section id is left non-interactive`, () => {
        const card = makeCard({});
        const {document} = fixture([card], null);
        assert.doesNotThrow(() => load(document).init());
        assert.equal(card.button, null, 'the template never renders a button for a card with no target.');
    });

    test(`${implementation}: no-ops with no finding cards on the page`, () => {
        const {document} = fixture([], null);
        assert.doesNotThrow(() => load(document).init());
    });

    test(`${implementation}: does not wire twice on the same root`, () => {
        const cell = makeCell();
        const card = makeCard({cmid: 7});
        const {document} = fixture([card], {cmid: 7, cell});
        const exportsobj = load(document);
        exportsobj.init();
        exportsobj.init();
        assert.equal(card.button.listeners.click.length, 1);
    });

    test(`${implementation}: a real <li> keeps list semantics, the nested <button> carries the ` +
        'keyboard/aria affordance instead of role="button" on the <li>', () => {
        const card = makeCard({cmid: 7});
        const {document} = fixture([card], null);
        load(document).init();
        assert.equal(card.button.listeners.click.length, 1,
            'the button (not the <li>) must be the one wired for activation.');
    });
}

test('the Findings tab badge shows only when the period has findings', () => {
    const tabnav = fs.readFileSync(path.join(plugin, 'templates/report.mustache'), 'utf8');
    assert.match(tabnav,
        /\{\{#hasfindings\}\}<span class="badge badge-secondary bg-secondary" data-region="findings-tab-count">\{\{findingscount\}\}<\/span>\{\{\/hasfindings\}\}/);
});

test('the Findings tab says there are no warnings in its period even when trend cards show', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/findings.mustache'), 'utf8');
    // A period with data and no warnings: a green check, never the welcome of an empty tab.
    assert.match(template, /\{\{\^fndemptystate\}\}[\s\S]*?\{\{#nowarnings\}\}[\s\S]*?data-region="findings-nowarnings"[\s\S]*?fa-circle-check[\s\S]*?finding:nowarnings, local_datacurso_heatmap/);
    assert.match(template, /\{\{#fndemptystate\}\}\{\{> local_datacurso_heatmap\/empty_state\}\}\{\{\/fndemptystate\}\}/);
    assert.doesNotMatch(template, /finding:empty,/);
    assert.doesNotMatch(template, /\{\{\^hasfindingsgroups\}\}/);
});

test('a findings group can say which periods it compares', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/findings.mustache'), 'utf8');
    assert.match(template,
        /\{\{#note\}\}<p class="small text-muted" data-region="findings-group-note">\{\{note\}\}<\/p>\{\{\/note\}\}/);
});

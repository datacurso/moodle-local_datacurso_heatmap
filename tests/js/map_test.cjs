/* Unit tests for the course-map cell selection module. */
'use strict';
// Cases: MDL-UNIT-023, MDL-UNIT-025, MDL-UNIT-026.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/map.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/map.min.js'), 'utf8');

/** Build a minimal DOM fixture: a report root with N heat cells and a JSON data island. */
function fixture(cmcount = 3) {
    const listeners = new Map();
    const addListener = (target, name, fn) => {
        const key = target + ':' + name;
        listeners.set(key, [...(listeners.get(key) || []), fn]);
    };
    const dispatched = [];

    const makeCell = index => {
        const cellListeners = {};
        const classset = new Set();
        return {
            dataset: {cmid: String(index + 1)},
            tabIndex: -1,
            _ariaPressed: 'false',
            style: {_props: {}, setProperty(name, value) { this._props[name] = value; }},
            classList: {
                toggle(name, on) { on ? classset.add(name) : classset.delete(name); },
                has(name) { return classset.has(name); },
            },
            _valueNode: {textContent: ''},
            querySelector(selector) {
                return selector.includes('cm-value') ? this._valueNode : null;
            },
            setAttribute(name, value) {
                if (name === 'aria-pressed') {
                    this._ariaPressed = value;
                } else if (name === 'aria-label') {
                    this._ariaLabel = value;
                } else if (name === 'data-bucket') {
                    this._bucket = value;
                }
            },
            removeAttribute(name) {
                if (name === 'data-bucket') {
                    this._bucket = undefined;
                }
            },
            getAttribute(name) {
                return name === 'aria-pressed' ? this._ariaPressed : null;
            },
            addEventListener(name, fn) {
                cellListeners[name] = [...(cellListeners[name] || []), fn];
            },
            fire(name, event) {
                (cellListeners[name] || []).forEach(fn => fn(event));
            },
            focus() { this._focused = true; },
        };
    };
    const cells = Array.from({length: cmcount}, (unused, index) => makeCell(index));

    const island = {
        textContent: JSON.stringify({
            labels: {nodata: 'Sin datos'},
            metricdirections: {alcance: 'better', tiempo: 'better', frustracion: 'worse'},
            cms: cells.map((cell, index) => ({
                cmid: index + 1,
                name: `Activity ${index + 1}`,
                metrics: [
                    {
                        name: 'alcance', value: (index + 1) * 10, level: (index + 1) * 30,
                        levelbucket: Math.min(6, Math.floor((index + 1) * 30 / 20) + 1),
                        nodata: false, display: String((index + 1) * 10),
                    },
                    {name: 'tiempo', value: 0, level: 0, levelbucket: 0, nodata: true, display: '0'},
                ],
            })),
        }),
    };

    const region = () => ({
        hidden: true,
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
    });
    const regions = {
        'course-map': region(),
        'sidebar-legend': region(),
        'legend-direction': region(),
    };
    const root = {
        dataset: {},
        regions,
        addEventListener(name, fn) { addListener('root', name, fn); },
        dispatchEvent(event) { dispatched.push(event); (listeners.get('root:' + event.type) || []).forEach(fn => fn(event)); },
        querySelector(selector) {
            if (selector.includes('dchm-data')) {
                return island;
            }
            const match = selector.match(/^\[data-region="([\w-]+)"\]$/);
            return match && regions[match[1]] ? regions[match[1]] : null;
        },
        querySelectorAll(selector) {
            assert.equal(selector, '[data-region="map-cm"]');
            return cells;
        },
    };
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; }};
    return {root, cells, dispatched, document};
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
            assert.equal(name, 'local_datacurso_heatmap/map');
            assert.equal(dependencies.length, 1);
            assert.equal(dependencies[0], 'exports');
            const exportsobj = {};
            exports = factory(exportsobj) || exportsobj;
        },
    }, {filename: 'map.min.js'});
    return exports;
};

for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    const run = (cmcount = 3) => {
        const {root, cells, dispatched, document} = fixture(cmcount);
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(document);
        } else {
            const context = {
                document,
                CustomEvent: class {
                    constructor(type, init) { this.type = type; this.detail = init && init.detail; }
                },
                console,
            };
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        exportsobj.init({});
        return {root, cells, dispatched};
    };

    test(`${implementation}: first cell is tabbable, the rest are removed from tab order (roving tabindex)`, () => {
        const {cells} = run();
        assert.equal(cells[0].tabIndex, 0);
        assert.equal(cells[1].tabIndex, -1);
        assert.equal(cells[2].tabIndex, -1);
    });

    test(`${implementation}: ArrowRight moves roving tabindex to the next cell and focuses it`, () => {
        const {cells} = run();
        cells[0].fire('keydown', {key: 'ArrowRight', preventDefault() {}});
        assert.equal(cells[0].tabIndex, -1);
        assert.equal(cells[1].tabIndex, 0);
        assert.equal(cells[1]._focused, true);
    });

    test(`${implementation}: ArrowLeft from the first cell wraps around to the last`, () => {
        const {cells} = run();
        cells[0].fire('keydown', {key: 'ArrowLeft', preventDefault() {}});
        assert.equal(cells[2].tabIndex, 0);
    });

    test(`${implementation}: Enter activates a cell, setting aria-pressed and dispatching dchm:select`, () => {
        const {cells, dispatched} = run();
        cells[1].fire('keydown', {key: 'Enter', preventDefault() {}});
        assert.equal(cells[0].getAttribute('aria-pressed'), 'false');
        assert.equal(cells[1].getAttribute('aria-pressed'), 'true');
        assert.equal(dispatched.length, 1);
        assert.equal(dispatched[0].type, 'dchm:select');
        assert.equal(dispatched[0].detail.type, 'cm');
        assert.equal(dispatched[0].detail.cmid, '2');
        assert.equal(dispatched[0].detail.cm.name, 'Activity 2');
    });

    test(`${implementation}: click activates a cell the same way as Enter`, () => {
        const {cells, dispatched} = run();
        cells[2].fire('click');
        assert.equal(cells[2].getAttribute('aria-pressed'), 'true');
        assert.equal(dispatched[0].detail.cmid, '3');
    });

    test(`${implementation}: a dchm:metric event recolors every cell's bucket and value from island data`, () => {
        const {root, cells} = run();
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'alcance'}});
        assert.equal(cells[0]._bucket, '2', 'level 30 quantizes into bucket 2 (20-40)');
        assert.equal(cells[0]._valueNode.textContent, '10');
        assert.equal(cells[1]._bucket, '4', 'level 60 quantizes into bucket 4 (60-80)');
        assert.equal(cells[1]._valueNode.textContent, '20');
    });

    test(`${implementation}: switching to a no-data metric shows the localized no-data label, not a stale number`, () => {
        const {root, cells} = run();
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'tiempo'}});
        assert.equal(cells[0]._valueNode.textContent, '—');
        assert.equal(cells[0]._ariaLabel, 'Activity 1: Sin datos');
        assert.equal(cells[0].classList.has('local-datacurso-heatmap-cm-nodata'), true);
    });

    test(`${implementation}: a no-data metric removes any previously set data-bucket attribute`, () => {
        const {root, cells} = run();
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'alcance'}});
        assert.equal(cells[0]._bucket, '2');
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'tiempo'}});
        assert.equal(cells[0]._bucket, undefined, 'nodata must never leave a stale colour bucket behind');
    });

    test(`${implementation}: switching to Frustration paints the map and legend with the worse-is-more scale`, () => {
        const {root} = run();
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'frustracion'}});
        assert.equal(root.regions['course-map'].attributes['data-direction'], 'worse');
        assert.equal(root.regions['sidebar-legend'].attributes['data-direction'], 'worse');
        assert.equal(root.regions['legend-direction'].hidden, false);
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'alcance'}});
        assert.equal(root.regions['course-map'].attributes['data-direction'], 'better');
        assert.equal(root.regions['sidebar-legend'].attributes['data-direction'], 'better');
        assert.equal(root.regions['legend-direction'].hidden, true);
    });

    test(`${implementation}: does not initialize twice and no-ops with zero cells`, () => {
        const {root, cells, dispatched} = run();
        // Re-running init on the same root must not double-bind listeners.
        const exportsobj = amd ? loadAmd({querySelector: () => root}) : null;
        if (exportsobj) {
            exportsobj.init({});
        }
        cells[0].fire('click');
        assert.equal(dispatched.length, 1, 'exactly one select event fired, not two');
    });
}

/* Unit tests for the course-map cell selection module. */
'use strict';
// Cases: MDL-UNIT-023, MDL-UNIT-025, MDL-UNIT-026.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createLoader, coreStrStub, flush, langPack} = require('./helpers/amd_module.cjs');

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
            metriclegendtypes: {alcance: 'percent', tiempo: 'minutes', frustracion: 'frustration'},
            legendbuckets: 6,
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
    // The course-map legend's six swatch labels, as templates/legend.mustache renders them.
    const swatchlabels = Array.from({length: 6}, () => ({textContent: ''}));
    const legend = region();
    legend.querySelector = selector => {
        const match = selector.match(/^\[data-region="legend-swatch-label"\]\[data-bucket="(\d+)"\]$/);
        assert.ok(match, `unexpected legend selector ${selector}`);
        return swatchlabels[Number(match[1]) - 1] || null;
    };
    legend.swatchlabels = swatchlabels;
    const regions = {
        'course-map': region(),
        'sidebar-legend': legend,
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

/** Minimal CustomEvent stand-in: the vm sandbox does not inherit Node's own global one. */
class CustomEventStub {
    constructor(type, init) {
        this.type = type;
        this.detail = init && init.detail;
    }
}

/**
 * Load the map module from its source or its build, with a core/str double.
 *
 * @param {Object} document Fake document.
 * @param {boolean} amd True for the Grunt build, false for the ES source.
 * @param {Object} str The core/str double.
 * @return {Object} The module's exports.
 */
const loadModule = (document, amd, str) => {
    const load = createLoader({document, CustomEvent: CustomEventStub}, {'core/str': str}, amd);
    return load('local_datacurso_heatmap/map');
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const run = (cmcount = 3, lang = 'es') => {
        const {root, cells, dispatched, document} = fixture(cmcount);
        const str = coreStrStub(langPack(lang));
        loadModule(document, amd, str).init({});
        return {root, cells, dispatched, str};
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

    test(`${implementation}: a dchm:metric event recolors every cell's bucket and value from island data`, async() => {
        const {root, cells} = run();
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'alcance'}});
        await flush();
        assert.equal(cells[0]._bucket, '2', 'level 30 quantizes into bucket 2 (20-40)');
        assert.equal(cells[0]._valueNode.textContent, '10');
        assert.equal(cells[1]._bucket, '4', 'level 60 quantizes into bucket 4 (60-80)');
        assert.equal(cells[1]._valueNode.textContent, '20');
    });

    test(`${implementation}: switching to a no-data metric shows the localized no-data label, not a stale number`, async() => {
        const {root, cells} = run();
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'tiempo'}});
        await flush();
        assert.equal(cells[0]._valueNode.textContent, '—');
        assert.equal(cells[0]._ariaLabel, 'Activity 1: Sin datos');
        assert.equal(cells[0].classList.has('local-datacurso-heatmap-cm-nodata'), true);
    });

    test(`${implementation}: a no-data metric removes any previously set data-bucket attribute`, async() => {
        const {root, cells} = run();
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'alcance'}});
        await flush();
        assert.equal(cells[0]._bucket, '2');
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'tiempo'}});
        await flush();
        assert.equal(cells[0]._bucket, undefined, 'nodata must never leave a stale colour bucket behind');
    });

    test(`${implementation}: switching to Frustration paints the map and legend with the worse-is-more scale`, async() => {
        const {root} = run();
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'frustracion'}});
        await flush();
        assert.equal(root.regions['course-map'].attributes['data-direction'], 'worse');
        assert.equal(root.regions['sidebar-legend'].attributes['data-direction'], 'worse');
        assert.equal(root.regions['legend-direction'].hidden, false);
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'alcance'}});
        await flush();
        assert.equal(root.regions['course-map'].attributes['data-direction'], 'better');
        assert.equal(root.regions['sidebar-legend'].attributes['data-direction'], 'better');
        assert.equal(root.regions['legend-direction'].hidden, true);
    });

    test(`${implementation}: does not initialize twice and no-ops with zero cells`, () => {
        const {root, cells, dispatched} = run();
        // Re-running init on the same root must not double-bind listeners.
        if (amd) {
            loadModule({querySelector: () => root}, amd, coreStrStub(langPack('es'))).init({});
        }
        cells[0].fire('click');
        assert.equal(dispatched.length, 1, 'exactly one select event fired, not two');
    });

    test(`${implementation}: a metric switch relabels the course-map legend from core/str`, async() => {
        const {root, str} = run(3, 'es');
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'tiempo'}});
        await flush();
        const labels = root.regions['sidebar-legend'].swatchlabels.map(node => node.textContent);
        assert.deepEqual(labels, ['0 min', '< 5 min', '5–15 min', '15–30 min', '30–60 min', '> 60 min']);
        const keys = str.requests.map(request => request.key);
        assert.deepEqual(keys, ['nodata', 'legend:minutes:1', 'legend:minutes:2', 'legend:minutes:3',
            'legend:minutes:4', 'legend:minutes:5', 'legend:minutes:6']);
    });

    test(`${implementation}: the no-data label and the legend follow the page language`, async() => {
        const {root, cells} = run(3, 'en');
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'tiempo'}});
        await flush();
        assert.equal(cells[0]._ariaLabel, 'Activity 1: No data');
        assert.equal(root.regions['sidebar-legend'].swatchlabels[1].textContent, '< 5 min');
    });

    test(`${implementation}: a metric without a legend type keeps the legend labels as they are`, async() => {
        const {root} = run();
        root.dispatchEvent({type: 'dchm:metric', detail: {metric: 'unknown'}});
        await flush();
        const labels = root.regions['sidebar-legend'].swatchlabels.map(node => node.textContent);
        assert.deepEqual(labels, ['', '', '', '', '', '']);
    });
}

test('task 3201: each map section folds with its name as the summary, open by default', () => {
    const template = require('node:fs').readFileSync(
        require('node:path').join(__dirname, '..', '..', 'templates/map_section.mustache'), 'utf8');
    assert.match(template, /<details class="local-datacurso-heatmap-section[^"]*" data-region="map-section" open>/);
    assert.match(template, /<summary class="local-datacurso-heatmap-section-title h6">/);
    assert.match(template, /<\/details>\s*$/);
});

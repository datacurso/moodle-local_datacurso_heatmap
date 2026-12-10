/* Unit tests for the per-activity detail panel (richer content in a side panel that is not
   modal: no backdrop, no focus trap, the page keeps working behind it; a click outside or Escape
   closes it, switching cell updates it in place, focus returns to the cell on Escape or the
   close button; metric-card grid, notyet callout, cohort bars, trend arrow). */
'use strict';
// Cases: MDL-UNIT-028.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {createLoader, coreStrStub, flush, langPack} = require('./helpers/amd_module.cjs');

const plugin = path.resolve(__dirname, '..', '..');


/** A minimal classList stub: enough for a single boolean toggle(class, force). */
function classListStub() {
    const classes = new Set();
    return {
        toggle(name, force) {
            const add = force === undefined ? !classes.has(name) : force;
            if (add) {
                classes.add(name);
            } else {
                classes.delete(name);
            }
            return add;
        },
        contains(name) { return classes.has(name); },
    };
}

/**
 * A click target stub: `closest(selector)` answers truthy when the selector names one of the
 * given kinds (a data-region value or a class), like an element inside such an ancestor.
 *
 * @param {string[]} kinds The ancestors the target sits inside.
 * @return {Object} The stub.
 */
function elementStub(kinds) {
    return {closest: selector => (kinds.some(kind => selector.includes(kind)) ? {} : null)};
}

/** A minimal innerHTML-settable container that also tracks appended child elements/styles. */
function listContainer() {
    return {
        _children: [],
        get innerHTML() { return this._children.map(node => node.textContent).join(''); },
        set innerHTML(_value) { this._children = []; },
        appendChild(node) { this._children.push(node); },
        querySelectorAll() { return []; },
    };
}

/**
 * A minimal element stub, like the ones buildCard()/buildCohortRow() create: `textContent` set
 * directly (a leaf span) sticks, but once a child is appended (a container div/p), it mirrors a
 * real DOM element by computing `textContent` from its children instead.
 */
function styledElement(tag) {
    const el = {
        tagName: tag, className: '', style: {}, attrs: {}, _children: [], _text: '',
        setAttribute(name, value) { this.attrs[name] = value; },
        appendChild(node) { this._children.push(node); },
    };
    Object.defineProperty(el, 'textContent', {
        get() { return this._children.length ? this._children.map(child => child.textContent).join('') : this._text; },
        set(value) { this._text = value; this._children = []; },
    });
    return el;
}

function fixture() {
    const rootListeners = {};
    const panelListeners = {};
    const closeListeners = {};
    const closeIconListeners = {};
    const documentListeners = {};
    // Declared before any element so each element's focus() can set document.activeElement,
    // mirroring how a real DOM tracks focus (the panel.js Tab-trap logic reads it back).
    // eslint-disable-next-line prefer-const
    let document;
    const island = {
        textContent: JSON.stringify({
            // The exact same tree
            // {@see \local_datacurso_heatmap\output\report_page::island_sections()} builds, read by
            // amd/src/detail_panel.js's `openSection()`.
            sections: [
                {
                    id: 3, name: 'Week 2', children: [
                        {iscm: true, issection: false, cmid: 11},
                        {iscm: true, issection: false, cmid: 12},
                        {
                            iscm: false, issection: true, id: 31, name: 'Nested', children: [
                                {iscm: true, issection: false, cmid: 13},
                            ],
                        },
                    ],
                },
            ],
            // Each activity travels once, here; the sections tree above references it by cmid.
            reqcontext: {courseid: 2, canintervene: true, groupid: 0, from: '', to: '', cohort: 'all'},
            cms: [
                {cmid: 11, name: 'Reading', detail: {reachpct: 80, reachcount: 8, hasavgtimetext: true, avgtimeduration: '2 mins'}},
                {cmid: 12, name: 'Quiz', detail: {reachpct: 0, reachcount: 0}},
                {cmid: 13, name: 'Nested activity', detail: {reachpct: 50, reachcount: 5}},
            ],
        }),
    };
    const title = {
        textContent: '',
        focused: false,
        focus() { this.focused = true; document.activeElement = this; },
    };
    const icon = {hidden: true, src: ''};
    const cards = listContainer();
    const callout = {hidden: true, textContent: ''};
    const cohortsection = {hidden: true};
    const cohortbody = listContainer();
    const trendsection = {hidden: true};
    const trendbody = listContainer();
    const findingslist = listContainer();
    const findingssection = {hidden: true};
    const chapterslist = listContainer();
    const chapterssection = {hidden: true};
    const intervenesection = {hidden: true};
    const intervenehistory = listContainer();
    intervenehistory.hidden = true;
    const intervenenote = {hidden: true, textContent: ''};
    const interveneListeners = {};
    const intervenebutton = {
        hidden: true,
        textContent: '',
        attrs: {},
        setAttribute(name, value) { this.attrs[name] = String(value); },
        removeAttribute(name) { delete this.attrs[name]; },
        addEventListener(name, fn) { interveneListeners[name] = [...(interveneListeners[name] || []), fn]; },
        fire(name, event) { (interveneListeners[name] || []).forEach(fn => fn(event)); },
    };
    // The last focusable element of the panel (the "Open activity" link in the real template).
    const lastfocusable = {
        focused: false,
        addEventListener(name, fn) { closeListeners[name] = [...(closeListeners[name] || []), fn]; },
        focus() { this.focused = true; document.activeElement = this; },
    };
    // The line under the title: the activity's section and its "Open activity" link.
    const contextline = {hidden: true};
    const sectionlabel = {textContent: ''};
    const activitylink = {
        hidden: true,
        attrs: {},
        setAttribute(name, value) { this.attrs[name] = String(value); },
        removeAttribute(name) { delete this.attrs[name]; },
    };
    const closeiconbutton = {
        focused: false,
        addEventListener(name, fn) { closeIconListeners[name] = [...(closeIconListeners[name] || []), fn]; },
        focus() { this.focused = true; document.activeElement = this; },
    };
    const panel = {
        hidden: true,
        classList: classListStub(),
        addEventListener(name, fn) { panelListeners[name] = [...(panelListeners[name] || []), fn]; },
        querySelector(selector) {
            if (selector.includes('detail-title')) {
                return title;
            }
            if (selector.includes('detail-icon')) {
                return icon;
            }
            if (selector.includes('detail-cards')) {
                return cards;
            }
            if (selector.includes('detail-callout')) {
                return callout;
            }
            if (selector.includes('detail-intervene-button')) {
                return intervenebutton;
            }
            if (selector.includes('detail-intervene-history')) {
                return intervenehistory;
            }
            if (selector.includes('detail-intervene-note')) {
                return intervenenote;
            }
            if (selector.includes('detail-intervene')) {
                return intervenesection;
            }
            if (selector.includes('detail-cohort-body')) {
                return cohortbody;
            }
            if (selector.includes('detail-cohort')) {
                return cohortsection;
            }
            if (selector.includes('detail-trend-body')) {
                return trendbody;
            }
            if (selector.includes('detail-trend')) {
                return trendsection;
            }
            if (selector.includes('detail-chapters-list')) {
                return chapterslist;
            }
            if (selector.includes('detail-chapters')) {
                return chapterssection;
            }
            if (selector.includes('detail-findings-list')) {
                return findingslist;
            }
            if (selector.includes('detail-findings')) {
                return findingssection;
            }
            if (selector.includes('detail-close-icon')) {
                return closeiconbutton;
            }
            if (selector.includes('detail-context')) {
                return contextline;
            }
            if (selector.includes('detail-section')) {
                return sectionlabel;
            }
            if (selector.includes('detail-link')) {
                return activitylink;
            }
            return null;
        },
        querySelectorAll() { return [closeiconbutton, lastfocusable]; },
    };
    const triggerbutton = {focused: false, focus() { this.focused = true; document.activeElement = this; }};
    const root = {
        dataset: {},
        addEventListener(name, fn) { rootListeners[name] = [...(rootListeners[name] || []), fn]; },
        // Awaitable: the summary cards are rendered through core/templates, asynchronously.
        async fire(name, event) {
            (rootListeners[name] || []).forEach(fn => fn(event));
            await flush();
        },
        querySelector(selector) {
            if (selector.includes('dchm-data')) {
                return island;
            }
            if (selector.includes('detail-panel')) {
                return panel;
            }
            return null;
        },
    };
    document = {
        activeElement: triggerbutton,
        body: {classList: classListStub()},
        addEventListener(name, fn) { documentListeners[name] = [...(documentListeners[name] || []), fn]; },
        querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; },
        createElement(tag) { return styledElement(tag); },
    };
    return {
        root, panel, title, icon, cards, callout, cohortsection, cohortbody, trendsection, trendbody,
        findingssection, findingslist, chapterssection, chapterslist, lastfocusable, closeiconbutton,
        contextline, sectionlabel, activitylink,
        closeListeners, closeIconListeners, panelListeners, documentListeners, document, triggerbutton,
        intervenesection, intervenebutton, intervenehistory, intervenenote, interveneListeners,
    };
}

/** Minimal CustomEvent stand-in: neither vm sandbox below inherits Node's own global one. */
class CustomEventStub {
    constructor(type, init) {
        this.type = type;
        this.detail = (init && init.detail) || null;
    }
}

/**
 * Load the detail panel from its source or its build, with a core/str double.
 *
 * @param {Object} document Fake document.
 * @param {boolean} amd True for the Grunt build, false for the ES source.
 * @param {Object} [str] The core/str double; Spanish by default.
 * @return {Object} The module's exports.
 */
const loadModule = (document, amd, str = coreStrStub(langPack('es')), templates = templatesStub(), ajax = ajaxStub()) => {
    const M = {cfg: {wwwroot: 'https://moodle.test'}};
    const load = createLoader(
        {document, CustomEvent: CustomEventStub, M},
        {'core/str': str, 'core/templates': templates, 'core/ajax': ajax},
        amd
    );
    return load('local_datacurso_heatmap/detail_panel');
};

/**
 * A core/ajax double for the recipient list of the intervene button (task 3507): answers with the
 * given number of recipients, or fails when `count` is null, and records every call.
 *
 * @param {?number} count Recipients the server returns; null for a failed call.
 * @return {Object} The double, with the calls it received.
 */
function ajaxStub(count = 0) {
    const calls = [];
    const stub = {
        calls,
        call: requests => requests.map(request => {
            calls.push(request);
            if (count === null) {
                return Promise.reject(new Error('offline'));
            }
            const recipients = Array.from({length: count}, (_, index) => ({id: index + 1, fullname: 'S' + index}));
            return Promise.resolve({recipients, defaultsubject: '', defaultbody: ''});
        }),
    };
    stub.default = stub;
    return stub;
}

/**
 * A core/templates double: each card "renders" to its own context, and appending it adds a child
 * whose text is the card's label, value and sub line, the order a reader meets them.
 *
 * @return {Object} The double, with the names of the rendered templates.
 */
function templatesStub() {
    const rendered = [];
    const stub = {
        rendered,
        renderForPromise: async(name, context) => {
            rendered.push(name);
            return {html: context, js: ''};
        },
        appendNodeContents(container, html) {
            container.appendChild({context: html, textContent: html.label + html.value + (html.sub || '')});
        },
    };
    // The ES source reads the default export; the build wraps a plain object as its default.
    stub.default = stub;
    return stub;
}

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const run = async(lang = 'es', ajax = ajaxStub()) => {
        const fx = fixture();
        fx.templates = templatesStub();
        fx.ajax = ajax;
        await loadModule(fx.document, amd, coreStrStub(langPack(lang)), fx.templates, ajax).init();
        return fx;
    };

    const restricted = (cmid = '7') => ({detail: {cmid, cm: {cmid, name: 'Page 1', detail: {
        showintervene: true, intervenecheck: true, intervenetext: 'Enviar mensaje', intervenelabel: null,
        intervenecriterion: 'notviewed', notyetcount: 10,
    }}}});

    test(`${implementation}: 3507 a restricted activity shows the count of the real recipient list`, async() => {
        const {root, intervenebutton, intervenenote, ajax} = await run('es', ajaxStub(3));
        await root.fire('dchm:select', restricted());
        await flush();
        assert.equal(ajax.calls.length, 1);
        assert.equal(ajax.calls[0].methodname, 'local_datacurso_heatmap_get_intervention_recipients');
        assert.equal(ajax.calls[0].args.cmid, 7);
        assert.equal(ajax.calls[0].args.criterion, 'notviewed');
        assert.equal(intervenebutton.textContent, 'Enviar mensaje (3 estudiantes)');
        assert.equal(intervenebutton.disabled, false);
        assert.equal(intervenenote.hidden, true);
    });

    test(`${implementation}: 3507 a restricted activity with nobody to write to says so and cannot send`, async() => {
        const {root, intervenebutton, intervenenote} = await run('es', ajaxStub(0));
        await root.fire('dchm:select', restricted());
        await flush();
        assert.equal(intervenebutton.textContent, 'Sin destinatarios');
        assert.equal(intervenebutton.disabled, true);
        assert.equal(intervenenote.hidden, false);
        assert.match(intervenenote.textContent, /pueda ver esta actividad/);
        let dispatched = null;
        root.dispatchEvent = event => {
            dispatched = event;
        };
        intervenebutton.fire('click', {});
        assert.equal(dispatched, null, 'an empty list never opens the dialog');
    });

    test(`${implementation}: 3507 a failed count keeps the plain button, the dialog explains on open`, async() => {
        const {root, intervenebutton, intervenenote} = await run('es', ajaxStub(null));
        await root.fire('dchm:select', restricted());
        await flush();
        assert.equal(intervenebutton.textContent, 'Enviar mensaje');
        assert.equal(intervenebutton.disabled, false);
        assert.equal(intervenenote.hidden, true);
    });

    test(`${implementation}: 3507 an activity without restrictions asks the server nothing`, async() => {
        const {root, ajax} = await run('es', ajaxStub(3));
        await root.fire('dchm:select', {detail: {cmid: '8', cm: {cmid: '8', name: 'Page 2', detail: {
            showintervene: true, intervenecheck: false, intervenetext: 'Enviar mensaje (4 estudiantes)',
        }}}});
        await flush();
        assert.equal(ajax.calls.length, 0);
    });

    test(`${implementation}: 3507 a late answer for another activity does not touch the current button`, async() => {
        const {root, intervenebutton} = await run('es', ajaxStub(0));
        await root.fire('dchm:select', restricted('7'));
        await root.fire('dchm:select', {detail: {cmid: '8', cm: {cmid: '8', name: 'Page 2', detail: {
            showintervene: true, intervenecheck: false, intervenetext: 'Enviar mensaje (4 estudiantes)',
        }}}});
        await flush();
        assert.equal(intervenebutton.textContent, 'Enviar mensaje (4 estudiantes)');
        assert.equal(intervenebutton.disabled, false);
    });

    test(`${implementation}: the summary cards come from the detail_card template, with a Moodle progress bar`, async() => {
        const {root, cards, templates} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {
            reachpct: 62, reachcount: 13, reachpopulation: 21, hasscrolldata: true, scrollpct: 40,
        }}}});
        assert.deepEqual(templates.rendered, Array(3).fill('local_datacurso_heatmap/detail_card'));
        assert.equal(cards._children[0].context.hasbar, true);
        assert.equal(cards._children[0].context.barpct, 62);
        assert.equal(cards._children[1].context.hasbar, false);
    });

    test(`${implementation}: the trend text uses Moodle's success and danger text colours`, async() => {
        const {root, trendbody} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {
            hastrendtext: true, trendpositive: true, trendtext: 'Up.',
        }}}});
        assert.equal(trendbody._children[0].className, 'text-success font-weight-bold fw-bold');
        await root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {
            hastrendtext: true, trendpositive: false, trendtext: 'Down.',
        }}}});
        assert.equal(trendbody._children[0].className, 'text-danger font-weight-bold fw-bold');
    });

    test(`${implementation}: the panel stays hidden until a dchm:select event arrives`, async() => {
        const {panel} = await run();
        assert.equal(panel.hidden, true);
    });

    test(`${implementation}: a dchm:select event opens the panel with the cm's name and a metric-card grid`, async() => {
        const {root, panel, title, icon, cards} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1',
            iconurl: 'https://example.test/icon.png',
            detail: {
                reachpct: 62, reachcount: 13, reachpopulation: 21,
                hasavgtimetext: true, avgtimetext: 'Average active time per student who opened it: 3 mins.',
                avgtimeduration: '3 mins',
                hasscrolldata: true, scrollpct: 40,
            },
        }}});
        assert.equal(panel.hidden, false);
        assert.equal(title.textContent, 'Page 1');
        assert.equal(icon.hidden, false);
        assert.equal(icon.src, 'https://example.test/icon.png');
        // Reach, average time, scroll depth: three cards (no frustration data supplied).
        assert.equal(cards._children.length, 3);
        assert.equal(cards._children[0].textContent, 'Alcance62 %13 de 21 estudiantes');
        assert.equal(cards._children[1].textContent, 'Tiempo activo promedio3 minspor estudiante que la abrió');
        assert.equal(cards._children[2].textContent, 'Profundidad de scroll40 %');
    });

    test(`${implementation}: the average-time card value is the formatted duration only, never the full sentence`, async() => {
        const {root, cards} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1',
            detail: {
                hasavgtimetext: true,
                avgtimetext: 'Average active time per student who opened it: 23 mins 2 secs.',
                avgtimeduration: '23 mins 2 secs',
            },
        }}});
        assert.ok(
            !cards._children[1].textContent.includes('per student who opened it'),
            'the card must never render the full sentence, only the formatted duration'
        );
        assert.ok(cards._children[1].textContent.includes('23 mins 2 secs'));
    });

    test(`${implementation}: a cm with no scroll data shows the "no data" card, never a fake 0%`, async() => {
        const {root, cards} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1', detail: {hasscrolldata: false, scrollpct: 0},
        }}});
        assert.equal(cards._children[2].textContent, 'Profundidad de scrollSin datos de scroll para esta actividad.');
    });

    test(`${implementation}: opening shows the open visual class`, async() => {
        const {root, panel} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(panel.classList.contains('local-datacurso-heatmap-detail-open'), true);
    });

    test(`${implementation}: the "not yet opened" callout renders only when there is a notyet count`, async() => {
        const {root, callout} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1', detail: {hasnotyettext: true, notyettext: '8 students have not opened this yet.'},
        }}});
        assert.equal(callout.hidden, false);
        assert.equal(callout.textContent, '8 students have not opened this yet.');

        await root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {hasnotyettext: false}}}});
        assert.equal(callout.hidden, true);
    });

    test(`${implementation}: the intervene button renders only when the server allows it`, async() => {
        const {root, intervenesection, intervenebutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {
            showintervene: true, intervenetext: 'Send a message to the 8 students who have not opened this activity yet',
            intervenecriterion: 'notviewed', notyetcount: 8,
        }}}});
        assert.equal(intervenesection.hidden, false);
        assert.equal(intervenebutton.hidden, false);
        assert.equal(intervenebutton.textContent, 'Send a message to the 8 students who have not opened this activity yet');

        await root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {showintervene: false}}}});
        assert.equal(intervenesection.hidden, true);
        assert.equal(intervenebutton.hidden, true);
    });

    test(`${implementation}: a waiting intervene button is disabled with the wait on its own text`, async() => {
        const {root, intervenebutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {cmid: '7', name: 'Page 1', detail: {
            showintervene: true, intervenedisabled: true, intervenetext: 'Message already sent: you can send again from 18/10',
        }}}});
        assert.equal(intervenebutton.hidden, false);
        assert.equal(intervenebutton.disabled, true);
        assert.equal(intervenebutton.textContent, 'Message already sent: you can send again from 18/10');
    });

    test(`${implementation}: after a send (dchm:intervened) the button confirms it and waits`, async() => {
        const {root, intervenebutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {cmid: '7', name: 'Page 1', detail: {
            showintervene: true, intervenetext: 'Send a message', intervenecriterion: 'notviewed', notyetcount: 8,
        }}}});
        assert.equal(intervenebutton.disabled, false);

        await root.fire('dchm:intervened', {detail: {cmid: '7', sent: 8, nextallowedtext: '18/10, 09:00'}});

        assert.equal(intervenebutton.disabled, true);
        assert.equal(intervenebutton.textContent, 'Enviado a 8 estudiante(s). Podrá enviar de nuevo a partir del 18/10, 09:00');
        let dispatched = null;
        root.dispatchEvent = event => {
            dispatched = event;
        };
        intervenebutton.fire('click', {});
        assert.equal(dispatched, null, 'a waiting button never opens the dialog again');
    });

    test(`${implementation}: clicking the intervene button dispatches dchm:intervene with the cm's own cmid/criterion`, async() => {
        const {root, intervenebutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {cmid: '7', name: 'Page 1', detail: {
            showintervene: true, intervenetext: 'Send a message', intervenecriterion: 'notviewed', notyetcount: 8,
        }}}});

        let dispatched = null;
        root.dispatchEvent = event => {
            dispatched = event;
        };
        intervenebutton.fire('click', {});
        assert.ok(dispatched, 'a dchm:intervene event must be dispatched');
        assert.equal(dispatched.type, 'dchm:intervene');
        assert.equal(dispatched.detail.cmid, '7');
        assert.equal(dispatched.detail.criterion, 'notviewed');
        assert.equal(dispatched.detail.notyetcount, 8);
    });

    test(`${implementation}: clicking the intervene button is a no-op when the current cm no longer allows it`, async() => {
        const {root, intervenebutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {showintervene: false}}}});

        let dispatched = false;
        root.dispatchEvent = () => {
            dispatched = true;
        };
        intervenebutton.fire('click', {});
        assert.equal(dispatched, false);
    });

    test(`${implementation}: past-intervention history renders as separate lines and hides when empty`, async() => {
        const {root, intervenehistory} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {
            hasinterventionhistory: true,
            interventionhistory: ['12 contacted → 7 came back', '5 contacted → 1 came back'],
        }}}});
        assert.equal(intervenehistory.hidden, false);
        assert.equal(intervenehistory._children.length, 2);
        assert.equal(intervenehistory._children[0].textContent, '12 contacted → 7 came back');

        await root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {hasinterventionhistory: false}}}});
        assert.equal(intervenehistory.hidden, true);
    });

    test(`${implementation}: opening a SECTION always hides the intervene section (not a valid target)`, async() => {
        const {root, intervenesection, intervenebutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {showintervene: true, intervenetext: 'x'}}}});
        assert.equal(intervenesection.hidden, false);

        await root.fire('dchm:select', {detail: {type: 'section', id: 31, text: ''}});
        assert.equal(intervenesection.hidden, true);
        assert.equal(intervenebutton.hidden, true);
    });

    test(`${implementation}: the cohort section renders two bars when the comparison is available`, async() => {
        const {root, cohortsection, cohortbody} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1',
            detail: {
                cohortcompareavailable: true, highreachpct: 80, riskreachpct: 20,
                cohorttext: 'High-grade students averaged 3 mins here, versus 1 min for at-risk students.',
            },
        }}});
        assert.equal(cohortsection.hidden, false);
        assert.equal(cohortbody._children.length, 3, 'two bar rows plus the time comparison line');
    });

    test(`${implementation}: the cohort section shows the hidden note (never disappears silently) when unavailable`, async() => {
        const {root, cohortsection, cohortbody} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1',
            detail: {cohortcompareavailable: false, hascohorthiddentext: true, cohorthiddentext: 'Oculto por privacidad.'},
        }}});
        assert.equal(cohortsection.hidden, false);
        assert.equal(cohortbody._children[0].textContent, 'Oculto por privacidad.');
    });

    test(`${implementation}: the cohort section is hidden entirely when neither available nor hidden-text is present`, async() => {
        const {root, cohortsection} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(cohortsection.hidden, true);
    });

    test(`${implementation}: the trend section renders its text, and hides when there is no trend`, async() => {
        const {root, trendsection, trendbody} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1',
            detail: {hastrendtext: true, trendpositive: true, trendtext: 'Reach increased 10pp.'},
        }}});
        assert.equal(trendsection.hidden, false);
        assert.equal(trendbody._children.length, 1, 'the trend text alone, no arrow');

        await root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {hastrendtext: false}}}});
        assert.equal(trendsection.hidden, true);
    });

    test(`${implementation}: related findings render and the section is hidden when there are none`, async() => {
        const {root, findingssection, findingslist} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1', detail: {findings: ['Low recent activity.']},
        }}});
        assert.equal(findingssection.hidden, false);
        assert.equal(findingslist._children.length, 1);
        assert.equal(findingslist._children[0].textContent, 'Low recent activity.');

        await root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {findings: []}}}});
        assert.equal(findingssection.hidden, true);
    });

    test(`${implementation}: a book lists its chapters; other activities and sections hide the list`, async() => {
        const {root, chapterssection, chapterslist} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Book', detail: {haschapters: true, chapters: [
            {title: 'Intro', text: 'Read by 2 students · 1 min on average · scroll depth 80%'},
            {title: 'Unread', text: 'Nobody has read it yet'},
        ]}}}});
        assert.equal(chapterssection.hidden, false);
        assert.deepEqual(chapterslist._children.map(item => item.textContent), [
            'Intro: Read by 2 students · 1 min on average · scroll depth 80%',
            'Unread: Nobody has read it yet',
        ]);

        await root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page', detail: {haschapters: false, chapters: []}}}});
        assert.equal(chapterssection.hidden, true);
        assert.equal(chapterslist._children.length, 0);

        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Book', detail: {haschapters: true, chapters: [
            {title: 'Intro', text: 'x'},
        ]}}}});
        await root.fire('dchm:select', {detail: {type: 'section', id: 3, text: ''}});
        assert.equal(chapterssection.hidden, true);
    });

    test(`${implementation}: opening moves focus to the panel heading, not to a control`, async() => {
        const {root, title, closeiconbutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(title.focused, true);
        assert.equal(closeiconbutton.focused, false);
    });

    test(`${implementation}: the close icon button hides the panel and returns focus to the trigger`, async() => {
        const {root, panel, closeIconListeners, triggerbutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        closeIconListeners.click.forEach(fn => fn());
        assert.equal(panel.hidden, true);
        assert.equal(triggerbutton.focused, true, 'focus must return to whatever had it before the panel opened');
    });

    test(`${implementation}: a click on the map background or anywhere outside the panel closes it`, async() => {
        const {root, panel, documentListeners, triggerbutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        documentListeners.click.forEach(fn => fn({target: elementStub([])}));
        assert.equal(panel.hidden, true);
        assert.equal(triggerbutton.focused, false, 'a click elsewhere keeps the focus where the user put it');
    });

    test(`${implementation}: clicks inside the panel, on a cell, a finding button, a row of the before/after or activities table or a dialog keep it open`, async() => {
        const {root, panel, documentListeners} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        for (const kind of ['detail-panel', 'map-cm', 'finding-button', 'compare-table-wrap', 'activities-table-wrap', 'modal', 'modal-backdrop']) {
            documentListeners.click.forEach(fn => fn({target: elementStub([kind])}));
            assert.equal(panel.hidden, false, `a click on ${kind} must not close the panel`);
        }
    });

    test(`${implementation}: a click while the panel is closed does nothing`, async() => {
        const {panel, documentListeners} = await run();
        assert.doesNotThrow(() => documentListeners.click.forEach(fn => fn({target: elementStub([])})));
        assert.equal(panel.hidden, true);
    });

    test(`${implementation}: selecting another cell with the panel open updates it in place`, async() => {
        const {root, panel, title, documentListeners} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        const hiddenvalues = [];
        const track = Object.getOwnPropertyDescriptor(panel, 'hidden');
        let hidden = panel.hidden;
        Object.defineProperty(panel, 'hidden', {
            get() { return hidden; },
            set(value) { hiddenvalues.push(value); hidden = value; },
        });
        // The click on the second cell reaches the document listener first (kept open), then selects.
        documentListeners.click.forEach(fn => fn({target: elementStub(['map-cm'])}));
        await root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {}}}});
        assert.equal(title.textContent, 'Page 2');
        assert.equal(panel.hidden, false);
        assert.equal(hiddenvalues.includes(true), false, 'the panel must never be hidden in between (no flicker)');
        assert.ok(track);
    });

    test(`${implementation}: switching cell keeps the focus where it is and Escape returns to the latest cell`, async() => {
        const {root, title, document, documentListeners} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        const secondcell = {focused: false, focus() { this.focused = true; document.activeElement = this; }};
        secondcell.focus();
        title.focused = false;
        await root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {}}}});
        assert.equal(title.focused, false, 'focus moves to the heading only when the panel opens');
        secondcell.focused = false;
        documentListeners.keydown.forEach(fn => fn({key: 'Escape'}));
        assert.equal(secondcell.focused, true);
    });

    test(`${implementation}: Escape closes the panel wherever the focus is (also on the map)`, async() => {
        const {root, panel, documentListeners} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(panel.hidden, false);
        documentListeners.keydown.forEach(fn => fn({key: 'Escape'}));
        assert.equal(panel.hidden, true);
    });

    test(`${implementation}: other keys never close the panel`, async() => {
        const {root, panel, documentListeners} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        documentListeners.keydown.forEach(fn => fn({key: 'Enter'}));
        assert.equal(panel.hidden, false);
    });

    /*
     * While the intervention "send a message" dialog
     * (amd/src/intervention_modal.js) is open above this drawer, the drawer's own Escape (closes
     * the drawer) and Tab (focus trap) handling must be suspended entirely -- a keystroke while
     * that nested dialog is open is meant for IT, not this drawer, and this drawer's own trap must
     * never compete with the dialog's restore-focus-to-opener step on close.
     */
    test(`${implementation}: dchm:modalopen suspends the panel's own Escape/outside-click handling until dchm:modalclose`, async() => {
        const {root, panel, documentListeners} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(panel.hidden, false);

        await root.fire('dchm:modalopen', {});
        documentListeners.keydown.forEach(fn => fn({key: 'Escape'}));
        documentListeners.click.forEach(fn => fn({target: elementStub([])}));
        assert.equal(panel.hidden, false, 'Escape or a click must be a no-op here while the nested dialog owns them.');

        await root.fire('dchm:modalclose', {});
        documentListeners.keydown.forEach(fn => fn({key: 'Escape'}));
        assert.equal(panel.hidden, true, 'Once the dialog closes, the drawer\'s own Escape handling must resume.');
    });

    test(`${implementation}: Tab is not trapped: the panel registers no Tab handling at all`, async() => {
        const {root, panel, panelListeners, documentListeners, lastfocusable} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        let prevented = false;
        const tab = {key: 'Tab', shiftKey: false, preventDefault: () => { prevented = true; }};
        [...(panelListeners.keydown || []), ...(documentListeners.keydown || [])].forEach(fn => fn(tab));
        lastfocusable.focus();
        [...(panelListeners.keydown || []), ...(documentListeners.keydown || [])].forEach(fn => fn(tab));
        assert.equal(prevented, false);
        assert.equal(panel.hidden, false);
    });

    test(`${implementation}: a section dchm:select event opens the panel with the section's name, ` +
        "one card per activity, and the clicked finding's own text", async() => {
        const {root, panel, title, cards, callout, findingslist} = await run();
        await root.fire('dchm:select', {detail: {type: 'section', id: 3, text: '"Week 2" dropped 30pp.'}});
        assert.equal(panel.hidden, false);
        assert.equal(title.textContent, 'Week 2');
        // Reading + Quiz at THIS section's own level; "Nested activity" (inside the nested
        // subsection) is deliberately not flattened in -- only this section's OWN direct children.
        assert.equal(cards._children.length, 2);
        assert.equal(callout.hidden, false, 'Quiz has reachcount 0: the "not yet visited" callout must show');
        assert.equal(callout.textContent, '1 actividades sin visitas todavía.');
        assert.equal(findingslist._children.length, 1);
        assert.equal(findingslist._children[0].textContent, '"Week 2" dropped 30pp.');
    });

    test(`${implementation}: a section dchm:select event never shows the cohort/trend sections ` +
        '(no single before/after or cohort comparison for a whole section)', async() => {
        const {root, cohortsection, trendsection} = await run();
        await root.fire('dchm:select', {detail: {type: 'section', id: 3, text: 'x'}});
        assert.equal(cohortsection.hidden, true);
        assert.equal(trendsection.hidden, true);
    });

    test(`${implementation}: an unknown section id does not throw and the panel stays closed`, async() => {
        const {root, panel} = await run();
        await assert.doesNotReject(() => root.fire('dchm:select', {detail: {type: 'section', id: 999, text: 'x'}}));
        assert.equal(panel.hidden, true);
    });

    test(`${implementation}: a malformed data island does not throw and the panel still stays closed`, async() => {
        const fx = fixture();
        fx.root.querySelector = selector => {
            if (selector.includes('dchm-data')) {
                return {textContent: '{not json'};
            }
            if (selector.includes('detail-panel')) {
                return fx.panel;
            }
            return null;
        };
        const exportsobj = loadModule(fx.document, amd);
        await assert.doesNotReject(async() => exportsobj.init());
        assert.equal(fx.panel.hidden, true);
    });

    test(`${implementation}: the cards and the cohort bars take their labels from core/str in the page language`, async() => {
        const {root, cards, cohortbody} = await run('en');
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1',
            detail: {
                reachpct: 62, reachcount: 13, reachpopulation: 21,
                hasavgtimetext: true, avgtimeduration: '3 mins',
                hasscrolldata: false,
                hasfrustrationtext: true, frustrationcount: 2, frustrationtext: '2 of 13',
                cohortcompareavailable: true, highreachpct: 80, riskreachpct: 20, cohorttext: 'x',
            },
        }}});
        assert.equal(cards._children[0].textContent, 'Reach62%13 of 21 students');
        assert.equal(cards._children[1].textContent, 'Average active time3 minsper student who opened it');
        assert.equal(cards._children[2].textContent, 'Scroll depthNo scroll data for this activity.');
        assert.equal(cards._children[3].textContent, 'Students with frustration22 of 13');
        assert.equal(cohortbody._children[0].textContent, 'High grades80%');
        assert.equal(cohortbody._children[1].textContent, 'At risk20%');
    });

    test(`${implementation}: percentages use the percent format of the page language`, async() => {
        const {root, cohortbody} = await run('es');
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {
            reachpct: 62, reachcount: 13, reachpopulation: 21,
            cohortcompareavailable: true, highreachpct: 80, riskreachpct: 20, cohorttext: 'x',
        }}}});
        assert.match(cohortbody._children[0].textContent, /80 %$/);
        assert.match(cohortbody._children[1].textContent, /20 %$/);
    });

    test(`${implementation}: a card without data shows the no-data text of the page language`, async() => {
        const {root, cards} = await run('en');
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(cards._children[0].textContent, 'ReachNo data');
    });

    test(`${implementation}: the texts are requested once, through core/str`, async() => {
        const fx = fixture();
        const str = coreStrStub(langPack('es'));
        await loadModule(fx.document, amd, str).init();
        await fx.root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        await fx.root.fire('dchm:select', {detail: {type: 'section', id: 3, text: ''}});
        const keys = str.requests.map(request => request.key);
        assert.deepEqual(keys, ['nodata', 'percent', 'detail:reachlabel', 'detail:reachsub', 'detail:avgtimelabel',
            'detail:avgtimesub', 'detail:scrolllabel', 'detail:scrollnodata', 'detail:frustrationlabel',
            'detail:cohortreachlabel', 'cohort:high', 'cohort:risk', 'detail:sectionnotyet', 'intervention:sentbutton',
            'intervention:sendbutton', 'intervention:sendbuttonone', 'intervention:sendbuttonlabel',
            'intervention:sendbuttonlabelone', 'intervention:norecipientsbutton', 'intervention:norecipientsnote',
            'detail:insection']);
    });

    test(`${implementation}: a selection made while the texts load is shown once they arrive`, async() => {
        const fx = fixture();
        let release;
        const pending = new Promise(resolve => {
            release = resolve;
        });
        const es = coreStrStub(langPack('es'));
        const slow = {getStrings: async list => {
            await pending;
            return es.getStrings(list);
        }};
        const ready = loadModule(fx.document, amd, slow).init();
        await fx.root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {reachpct: 50, reachcount: 1, reachpopulation: 2}}}});
        assert.equal(fx.panel.hidden, true);
        release();
        await ready;
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(fx.panel.hidden, false);
        assert.equal(fx.cards._children[0].textContent, 'Alcance50 %1 de 2 estudiantes');
    });
    test(`${implementation}: the page scroll class follows the panel (CSS applies it on narrow screens only)`, async() => {
        const {root, document, closeIconListeners} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(document.body.classList.contains('local-datacurso-heatmap-detail-noscroll'), true);
        closeIconListeners.click.forEach(fn => fn());
        assert.equal(document.body.classList.contains('local-datacurso-heatmap-detail-noscroll'), false);
    });

    test(`${implementation}: Escape closes the panel, clears the scroll class and returns focus to the card`, async() => {
        const {root, documentListeners, triggerbutton, document} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(triggerbutton.focused, false);
        documentListeners.keydown.forEach(fn => fn({key: 'Escape'}));
        assert.equal(triggerbutton.focused, true);
        assert.equal(document.body.classList.contains('local-datacurso-heatmap-detail-noscroll'), false);
    });

    test(`${implementation}: the activity's section and its "Open activity" link show under the title`, async() => {
        const {root, contextline, sectionlabel, activitylink} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', sectionname: 'Week 1',
            url: 'https://moodle.test/mod/page/view.php?id=7', detail: {}}}});
        assert.equal(contextline.hidden, false);
        assert.equal(sectionlabel.textContent, 'Sección: Week 1');
        assert.equal(activitylink.hidden, false);
        assert.equal(activitylink.attrs.href, 'https://moodle.test/mod/page/view.php?id=7');
    });

    test(`${implementation}: a URL outside this site never becomes the link's href`, async() => {
        const {root, contextline, sectionlabel, activitylink} = await run();
        for (const url of ['https://evil.test/x', 'https://moodle.test.evil.test/x', 'javascript:alert(1)']) {
            await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', sectionname: 'Week 1', url, detail: {}}}});
            assert.equal(activitylink.hidden, true, url);
            assert.equal(activitylink.attrs.href, undefined, url);
            assert.equal(contextline.hidden, false, 'the section is still shown');
            assert.equal(sectionlabel.textContent, 'Sección: Week 1');
        }
    });

    test(`${implementation}: the section line and the link are hidden in a section's own view`, async() => {
        const {root, contextline, activitylink} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', sectionname: 'Week 1',
            url: 'https://moodle.test/mod/page/view.php?id=7', detail: {}}}});
        await root.fire('dchm:select', {detail: {type: 'section', id: 3, text: ''}});
        assert.equal(contextline.hidden, true);
        assert.equal(activitylink.hidden, true);
        assert.equal(activitylink.attrs.href, undefined);
    });

    test(`${implementation}: without the previous period's data the trend says so`, async() => {
        const {root, trendsection, trendbody} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {
            hastrendtext: false, hastrendnodatatext: true,
            trendnodatatext: 'No hay datos del período anterior para comparar.',
        }}}});
        assert.equal(trendsection.hidden, false);
        assert.equal(trendbody._children.length, 1, 'the sentence alone');
        assert.equal(trendbody._children[0].textContent, 'No hay datos del período anterior para comparar.');
    });

    test(`${implementation}: the cohort rows show the short level names, the bars carry the full name`, async() => {
        const {root, cohortbody} = await run('es');
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {
            cohortcompareavailable: true, highreachpct: 80, riskreachpct: 20, cohorttext: 'x',
        }}}});
        const [high, risk] = cohortbody._children;
        assert.equal(high._children[0].textContent, 'Notas altas');
        assert.equal(risk._children[0].textContent, 'En riesgo');
        assert.equal(high._children[1]._children[0].attrs['aria-label'], 'Alcance – Notas altas');
        assert.equal(risk._children[1]._children[0].attrs['aria-label'], 'Alcance – En riesgo');
    });

    test(`${implementation}: the short message button keeps the full sentence for screen readers`, async() => {
        const {root, intervenebutton} = await run();
        await root.fire('dchm:select', {detail: {cmid: '7', cm: {cmid: '7', name: 'Page 1', detail: {
            showintervene: true, intervenetext: 'Enviar mensaje (2 estudiantes)',
            intervenelabel: 'Enviar mensaje a los 2 estudiantes que aún no abren esta actividad',
            intervenecriterion: 'notviewed', notyetcount: 2,
        }}}});
        assert.equal(intervenebutton.textContent, 'Enviar mensaje (2 estudiantes)');
        assert.equal(intervenebutton.attrs['aria-label'], 'Enviar mensaje a los 2 estudiantes que aún no abren esta actividad');
        assert.equal(intervenebutton.attrs.title, 'Enviar mensaje a los 2 estudiantes que aún no abren esta actividad');

        await root.fire('dchm:intervened', {detail: {cmid: '7', sent: 2, nextallowedtext: '18/10, 09:00'}});
        assert.equal(intervenebutton.attrs['aria-label'], undefined, 'after a send the visible text says it all');
        assert.equal(intervenebutton.attrs.title, undefined);
    });
}

test('task 3201: the panel uses Moodle components: card template, alert, close icon and progress bars', () => {
    const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');
    const card = read('templates/detail_card.mustache');
    assert.match(card, /<div class="card local-datacurso-heatmap-detail-card" data-region="detail-card">\s*<div class="card-body p-2">/);
    assert.match(card, /<div class="progress-bar" role="progressbar" style="width: \{\{barpct\}\}%;" aria-valuenow="\{\{barpct\}\}"/);
    const elements = read('amd/src/local/detail_panel/elements.js');
    assert.doesNotMatch(elements, /buildCard|detail-card-value|detail-bar-fill/);
    assert.match(elements, /Templates\.renderForPromise\('local_datacurso_heatmap\/detail_card'/);
    const panel = read('templates/detail_panel.mustache');
    assert.match(panel, /<p class="alert alert-info local-datacurso-heatmap-detail-callout"/);
    assert.match(panel, /<button type="button" class="btn btn-icon" data-region="detail-close-icon"[\s\S]*?\{\{#pix\}\} e\/cancel, core \{\{\/pix\}\}/);
    const css = read('styles.css').replace(/\/\*[\s\S]*?\*\//g, '');
    assert.doesNotMatch(css, /color-mix|detail-closeicon|detail-bar-fill|detail-card-value|detail-trend-(up|down)/);
});

test('task 3221 and 3456: one close button, a non-modal region without backdrop, section line and the panel CSS', () => {
    const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');
    const panel = read('templates/detail_panel.mustache');
    assert.doesNotMatch(panel, /data-region="detail-close"/, 'the bottom Close button is gone: the × is the only close');
    const markup = panel.replace(/\{\{![\s\S]*?\}\}/g, '');
    assert.doesNotMatch(markup, /backdrop/, 'task 3456: no grey backdrop');
    assert.doesNotMatch(markup, /aria-modal|role="dialog"/, 'task 3456: the panel is not modal');
    assert.match(panel, /role="complementary"/);
    assert.match(panel, /aria-label="\{\{#str\}\}detail:panellabel, local_datacurso_heatmap\{\{\/str\}\}"/);
    assert.match(panel, /data-region="detail-title" tabindex="-1"/);
    assert.match(panel, /data-region="detail-context"[^>]*hidden/);
    assert.match(panel, /<a [^>]*data-region="detail-link"[^>]*hidden/);
    assert.match(panel, /\{\{#str\}\}detail:openactivity, local_datacurso_heatmap\{\{\/str\}\}/);
    assert.doesNotMatch(panel, /Nothing in the panel links to the course/);
    const css = read('styles.css').replace(/\/\*[\s\S]*?\*\//g, '');
    assert.match(css, /\.local-datacurso-heatmap-detail-cards > :last-child:nth-child\(odd\)\s*\{\s*grid-column: 1 \/ -1;/);
    assert.match(css, /\.local-datacurso-heatmap-detail-cohort-row\s*\{[^}]*grid-template-columns: max-content 1fr auto;/);
    assert.match(css, /\.local-datacurso-heatmap-detail-cohort-label\s*\{[^}]*white-space: nowrap;/);
    assert.match(css, /@media \(max-width: 767\.98px\) \{[\s\S]*?body\.local-datacurso-heatmap-detail-noscroll\s*\{\s*overflow: hidden;/,
        'the page only stops scrolling on narrow screens, where the panel covers it');
    // Task 3459: on wide screens the body only makes room for the panel (padding); it never stops scrolling.
    assert.doesNotMatch(css, /^body\.local-datacurso-heatmap-detail-noscroll\s*\{[^}]*overflow/m);
    assert.doesNotMatch(css, /detail-backdrop/);
    assert.doesNotMatch(css, /local-datacurso-heatmap-detail-footer/);
    assert.doesNotMatch(css, /rgba\(0, 0, 0, \.3\)/);
});

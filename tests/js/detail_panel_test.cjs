/* Unit tests for the per-activity detail panel (richer content in
   an accessible overlay drawer -- focus trap, return-focus-on-close, backdrop click closes;
   metric-card grid, notyet callout, cohort bars, trend arrow). */
'use strict';
// Cases: MDL-UNIT-028.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/detail_panel.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/detail_panel.min.js'), 'utf8');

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
    const backdropListeners = {};
    // Declared before any element so each element's focus() can set document.activeElement,
    // mirroring how a real DOM tracks focus (the panel.js Tab-trap logic reads it back).
    // eslint-disable-next-line prefer-const
    let document;
    const island = {
        textContent: JSON.stringify({
            labels: {nodata: 'Sin datos'},
            detailstrings: {
                reachlabel: 'Alcance', reachsub: '{reach} de {population} estudiantes',
                avgtimelabel: 'Tiempo activo promedio', avgtimesub: 'por estudiante que la abrió',
                scrolllabel: 'Profundidad de scroll', scrollnodata: 'Sin datos de scroll',
                frustrationlabel: 'Frustración', cohortreachlabel: 'Alcance',
                cohorthigh: 'Notas altas', cohortrisk: 'En riesgo',
                sectionnotyet: '{count} actividades sin visitas todavía.',
                intervenesent: 'Sent to {count} student(s). You can send again from {date}',
            },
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
            cms: [
                {cmid: 11, name: 'Reading', detail: {reachpct: 80, reachcount: 8, hasavgtimetext: true, avgtimeduration: '2 mins'}},
                {cmid: 12, name: 'Quiz', detail: {reachpct: 0, reachcount: 0}},
                {cmid: 13, name: 'Nested activity', detail: {reachpct: 50, reachcount: 5}},
            ],
        }),
    };
    const title = {textContent: ''};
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
    const interveneListeners = {};
    const intervenebutton = {
        hidden: true,
        textContent: '',
        addEventListener(name, fn) { interveneListeners[name] = [...(interveneListeners[name] || []), fn]; },
        fire(name, event) { (interveneListeners[name] || []).forEach(fn => fn(event)); },
    };
    const closebutton = {
        focused: false,
        addEventListener(name, fn) { closeListeners[name] = [...(closeListeners[name] || []), fn]; },
        focus() { this.focused = true; document.activeElement = this; },
    };
    const closeiconbutton = {
        focused: false,
        addEventListener(name, fn) { closeIconListeners[name] = [...(closeIconListeners[name] || []), fn]; },
        focus() { this.focused = true; document.activeElement = this; },
    };
    const backdrop = {
        hidden: true,
        addEventListener(name, fn) { backdropListeners[name] = [...(backdropListeners[name] || []), fn]; },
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
            if (selector.includes('detail-close')) {
                return closebutton;
            }
            return null;
        },
        querySelectorAll() { return [closeiconbutton, closebutton]; },
    };
    const triggerbutton = {focused: false, focus() { this.focused = true; document.activeElement = this; }};
    const root = {
        dataset: {},
        addEventListener(name, fn) { rootListeners[name] = [...(rootListeners[name] || []), fn]; },
        fire(name, event) { (rootListeners[name] || []).forEach(fn => fn(event)); },
        querySelector(selector) {
            if (selector.includes('dchm-data')) {
                return island;
            }
            if (selector.includes('detail-backdrop')) {
                return backdrop;
            }
            if (selector.includes('detail-panel')) {
                return panel;
            }
            return null;
        },
    };
    document = {
        activeElement: triggerbutton,
        querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; },
        createElement(tag) { return styledElement(tag); },
    };
    return {
        root, panel, title, icon, cards, callout, cohortsection, cohortbody, trendsection, trendbody,
        findingssection, findingslist, chapterssection, chapterslist, closebutton, closeiconbutton, backdrop,
        closeListeners, closeIconListeners, panelListeners, backdropListeners, document, triggerbutton,
        intervenesection, intervenebutton, intervenehistory, interveneListeners,
    };
}

/** Minimal CustomEvent stand-in: neither vm sandbox below inherits Node's own global one. */
class CustomEventStub {
    constructor(type, init) {
        this.type = type;
        this.detail = (init && init.detail) || null;
    }
}

const loadAmd = document => {
    let exports;
    vm.runInNewContext(runtime, {
        document,
        CustomEvent: CustomEventStub,
        // Grunt's real AMD build calls the factory with an `exports` object as its first argument
        // and mutates it, rather than returning it.
        define(name, dependencies, factory) {
            assert.equal(name, 'local_datacurso_heatmap/detail_panel');
            assert.equal(dependencies.length, 1);
            assert.equal(dependencies[0], 'exports');
            const exportsobj = {};
            exports = factory(exportsobj) || exportsobj;
        },
    }, {filename: 'detail_panel.min.js'});
    return exports;
};

for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    const run = () => {
        const fx = fixture();
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(fx.document);
        } else {
            const context = {document: fx.document, console, CustomEvent: CustomEventStub};
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        exportsobj.init();
        return fx;
    };

    test(`${implementation}: panel and backdrop stay hidden until a dchm:select event arrives`, () => {
        const {panel, backdrop} = run();
        assert.equal(panel.hidden, true);
        assert.equal(backdrop.hidden, true);
    });

    test(`${implementation}: a dchm:select event opens the panel with the cm's name and a metric-card grid`, () => {
        const {root, panel, title, icon, cards} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {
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
        assert.equal(cards._children[0].textContent, 'Alcance62%13 de 21 estudiantes');
        assert.equal(cards._children[1].textContent, 'Tiempo activo promedio3 minspor estudiante que la abrió');
        assert.equal(cards._children[2].textContent, 'Profundidad de scroll40%');
    });

    test(`${implementation}: the average-time card value is the formatted duration only, never the full sentence`, () => {
        const {root, cards} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {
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

    test(`${implementation}: a cm with no scroll data shows the "no data" card, never a fake 0%`, () => {
        const {root, cards} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1', detail: {hasscrolldata: false, scrollpct: 0},
        }}});
        assert.equal(cards._children[2].textContent, 'Profundidad de scrollSin datos de scroll');
    });

    test(`${implementation}: opening also shows the backdrop and the open visual class`, () => {
        const {root, panel, backdrop} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(backdrop.hidden, false);
        assert.equal(panel.classList.contains('local-datacurso-heatmap-detail-open'), true);
    });

    test(`${implementation}: the "not yet opened" callout renders only when there is a notyet count`, () => {
        const {root, callout} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1', detail: {hasnotyettext: true, notyettext: '8 students have not opened this yet.'},
        }}});
        assert.equal(callout.hidden, false);
        assert.equal(callout.textContent, '8 students have not opened this yet.');

        root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {hasnotyettext: false}}}});
        assert.equal(callout.hidden, true);
    });

    test(`${implementation}: the intervene button renders only when the server allows it`, () => {
        const {root, intervenesection, intervenebutton} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {
            showintervene: true, intervenetext: 'Send a message to the 8 students who have not opened this activity yet',
            intervenecriterion: 'notviewed', notyetcount: 8,
        }}}});
        assert.equal(intervenesection.hidden, false);
        assert.equal(intervenebutton.hidden, false);
        assert.equal(intervenebutton.textContent, 'Send a message to the 8 students who have not opened this activity yet');

        root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {showintervene: false}}}});
        assert.equal(intervenesection.hidden, true);
        assert.equal(intervenebutton.hidden, true);
    });

    test(`${implementation}: a waiting intervene button is disabled with the wait on its own text`, () => {
        const {root, intervenebutton} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {cmid: '7', name: 'Page 1', detail: {
            showintervene: true, intervenedisabled: true, intervenetext: 'Message already sent: you can send again from 18/10',
        }}}});
        assert.equal(intervenebutton.hidden, false);
        assert.equal(intervenebutton.disabled, true);
        assert.equal(intervenebutton.textContent, 'Message already sent: you can send again from 18/10');
    });

    test(`${implementation}: after a send (dchm:intervened) the button confirms it and waits`, () => {
        const {root, intervenebutton} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {cmid: '7', name: 'Page 1', detail: {
            showintervene: true, intervenetext: 'Send a message', intervenecriterion: 'notviewed', notyetcount: 8,
        }}}});
        assert.equal(intervenebutton.disabled, false);

        root.fire('dchm:intervened', {detail: {cmid: '7', sent: 8, nextallowedtext: '18/10, 09:00'}});

        assert.equal(intervenebutton.disabled, true);
        assert.equal(intervenebutton.textContent, 'Sent to 8 student(s). You can send again from 18/10, 09:00');
        let dispatched = null;
        root.dispatchEvent = event => {
            dispatched = event;
        };
        intervenebutton.fire('click', {});
        assert.equal(dispatched, null, 'a waiting button never opens the dialog again');
    });

    test(`${implementation}: clicking the intervene button dispatches dchm:intervene with the cm's own cmid/criterion`, () => {
        const {root, intervenebutton} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {cmid: '7', name: 'Page 1', detail: {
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

    test(`${implementation}: clicking the intervene button is a no-op when the current cm no longer allows it`, () => {
        const {root, intervenebutton} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {showintervene: false}}}});

        let dispatched = false;
        root.dispatchEvent = () => {
            dispatched = true;
        };
        intervenebutton.fire('click', {});
        assert.equal(dispatched, false);
    });

    test(`${implementation}: past-intervention history renders as separate lines and hides when empty`, () => {
        const {root, intervenehistory} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {
            hasinterventionhistory: true,
            interventionhistory: ['12 contacted → 7 came back', '5 contacted → 1 came back'],
        }}}});
        assert.equal(intervenehistory.hidden, false);
        assert.equal(intervenehistory._children.length, 2);
        assert.equal(intervenehistory._children[0].textContent, '12 contacted → 7 came back');

        root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {hasinterventionhistory: false}}}});
        assert.equal(intervenehistory.hidden, true);
    });

    test(`${implementation}: opening a SECTION always hides the intervene section (not a valid target)`, () => {
        const {root, intervenesection, intervenebutton} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {showintervene: true, intervenetext: 'x'}}}});
        assert.equal(intervenesection.hidden, false);

        root.fire('dchm:select', {detail: {type: 'section', id: 31, text: ''}});
        assert.equal(intervenesection.hidden, true);
        assert.equal(intervenebutton.hidden, true);
    });

    test(`${implementation}: the cohort section renders two bars when the comparison is available`, () => {
        const {root, cohortsection, cohortbody} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1',
            detail: {
                cohortcompareavailable: true, highreachpct: 80, riskreachpct: 20,
                cohorttext: 'High-grade students averaged 3 mins here, versus 1 min for at-risk students.',
            },
        }}});
        assert.equal(cohortsection.hidden, false);
        assert.equal(cohortbody._children.length, 3, 'two bar rows plus the time comparison line');
    });

    test(`${implementation}: the cohort section shows the hidden note (never disappears silently) when unavailable`, () => {
        const {root, cohortsection, cohortbody} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1',
            detail: {cohortcompareavailable: false, hascohorthiddentext: true, cohorthiddentext: 'Oculto por privacidad.'},
        }}});
        assert.equal(cohortsection.hidden, false);
        assert.equal(cohortbody._children[0].textContent, 'Oculto por privacidad.');
    });

    test(`${implementation}: the cohort section is hidden entirely when neither available nor hidden-text is present`, () => {
        const {root, cohortsection} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(cohortsection.hidden, true);
    });

    test(`${implementation}: the trend section renders an arrow and text, and hides when there is no trend`, () => {
        const {root, trendsection, trendbody} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1',
            detail: {hastrendtext: true, trendpositive: true, trendtext: 'Reach increased 10pp.'},
        }}});
        assert.equal(trendsection.hidden, false);
        assert.equal(trendbody._children.length, 2, 'an arrow icon plus the trend text');

        root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {hastrendtext: false}}}});
        assert.equal(trendsection.hidden, true);
    });

    test(`${implementation}: related findings render and the section is hidden when there are none`, () => {
        const {root, findingssection, findingslist} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {
            name: 'Page 1', detail: {findings: ['Low recent activity.']},
        }}});
        assert.equal(findingssection.hidden, false);
        assert.equal(findingslist._children.length, 1);
        assert.equal(findingslist._children[0].textContent, 'Low recent activity.');

        root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page 2', detail: {findings: []}}}});
        assert.equal(findingssection.hidden, true);
    });

    test(`${implementation}: a book lists its chapters; other activities and sections hide the list`, () => {
        const {root, chapterssection, chapterslist} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Book', detail: {haschapters: true, chapters: [
            {title: 'Intro', text: 'Read by 2 students · 1 min on average · scroll depth 80%'},
            {title: 'Unread', text: 'Nobody has read it yet'},
        ]}}}});
        assert.equal(chapterssection.hidden, false);
        assert.deepEqual(chapterslist._children.map(item => item.textContent), [
            'Intro: Read by 2 students · 1 min on average · scroll depth 80%',
            'Unread: Nobody has read it yet',
        ]);

        root.fire('dchm:select', {detail: {cmid: '8', cm: {name: 'Page', detail: {haschapters: false, chapters: []}}}});
        assert.equal(chapterssection.hidden, true);
        assert.equal(chapterslist._children.length, 0);

        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Book', detail: {haschapters: true, chapters: [
            {title: 'Intro', text: 'x'},
        ]}}}});
        root.fire('dchm:select', {detail: {type: 'section', id: 3, text: ''}});
        assert.equal(chapterssection.hidden, true);
    });

    test(`${implementation}: opening moves focus into the panel and remembers the trigger`, () => {
        const {root, closeiconbutton} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(closeiconbutton.focused, true);
    });

    test(`${implementation}: the close icon button hides the panel, backdrop and returns focus to the trigger`, () => {
        const {root, panel, backdrop, closeIconListeners, triggerbutton} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        closeIconListeners.click.forEach(fn => fn());
        assert.equal(panel.hidden, true);
        assert.equal(backdrop.hidden, true);
        assert.equal(triggerbutton.focused, true, 'focus must return to whatever had it before the panel opened');
    });

    test(`${implementation}: the secondary close button also closes the panel`, () => {
        const {root, panel, closeListeners} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        closeListeners.click.forEach(fn => fn());
        assert.equal(panel.hidden, true);
    });

    test(`${implementation}: clicking the backdrop closes the panel`, () => {
        const {root, panel, backdropListeners} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        backdropListeners.click.forEach(fn => fn());
        assert.equal(panel.hidden, true);
    });

    test(`${implementation}: Escape inside the panel closes it`, () => {
        const {root, panel, panelListeners} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(panel.hidden, false);
        panelListeners.keydown.forEach(fn => fn({key: 'Escape'}));
        assert.equal(panel.hidden, true);
    });

    /*
     * While the intervention "send a message" dialog
     * (amd/src/intervention_modal.js) is open above this drawer, the drawer's own Escape (closes
     * the drawer) and Tab (focus trap) handling must be suspended entirely -- a keystroke while
     * that nested dialog is open is meant for IT, not this drawer, and this drawer's own trap must
     * never compete with the dialog's restore-focus-to-opener step on close.
     */
    test(`${implementation}: dchm:modalopen suspends the panel's own Escape/Tab handling until dchm:modalclose`, () => {
        const {root, panel, panelListeners} = run();
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        assert.equal(panel.hidden, false);

        root.fire('dchm:modalopen', {});
        panelListeners.keydown.forEach(fn => fn({key: 'Escape'}));
        assert.equal(panel.hidden, false, 'Escape must be a no-op here while the nested dialog owns it.');

        root.fire('dchm:modalclose', {});
        panelListeners.keydown.forEach(fn => fn({key: 'Escape'}));
        assert.equal(panel.hidden, true, 'Once the dialog closes, the drawer\'s own Escape handling must resume.');
    });

    test(`${implementation}: Shift+Tab on the first focusable element wraps to the last (focus trap)`, () => {
        const {root, panel, panelListeners, closebutton} = run();
        // Opening focuses the first focusable element (the header close-icon button, DOM-first).
        root.fire('dchm:select', {detail: {cmid: '7', cm: {name: 'Page 1', detail: {}}}});
        let prevented = false;
        panelListeners.keydown.forEach(fn => fn({key: 'Tab', shiftKey: true, preventDefault: () => { prevented = true; }}));
        assert.equal(prevented, true);
        assert.equal(closebutton.focused, true, 'Shift+Tab from the first element must wrap to the last');
    });

    test(`${implementation}: a section dchm:select event opens the panel with the section's name, ` +
        "one card per activity, and the clicked finding's own text", () => {
        const {root, panel, title, cards, callout, findingslist} = run();
        root.fire('dchm:select', {detail: {type: 'section', id: 3, text: '"Week 2" dropped 30pp.'}});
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
        '(no single before/after or cohort comparison for a whole section)', () => {
        const {root, cohortsection, trendsection} = run();
        root.fire('dchm:select', {detail: {type: 'section', id: 3, text: 'x'}});
        assert.equal(cohortsection.hidden, true);
        assert.equal(trendsection.hidden, true);
    });

    test(`${implementation}: an unknown section id does not throw and the panel stays closed`, () => {
        const {root, panel} = run();
        assert.doesNotThrow(() => root.fire('dchm:select', {detail: {type: 'section', id: 999, text: 'x'}}));
        assert.equal(panel.hidden, true);
    });

    test(`${implementation}: a malformed data island does not throw and the panel still stays closed`, () => {
        const fx = fixture();
        fx.root.querySelector = selector => {
            if (selector.includes('dchm-data')) {
                return {textContent: '{not json'};
            }
            if (selector.includes('detail-backdrop')) {
                return fx.backdrop;
            }
            if (selector.includes('detail-panel')) {
                return fx.panel;
            }
            return null;
        };
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(fx.document);
        } else {
            const context = {document: fx.document, console};
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        assert.doesNotThrow(() => exportsobj.init());
        assert.equal(fx.panel.hidden, true);
    });
}

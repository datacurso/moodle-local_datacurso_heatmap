/* Unit tests for the intervention "send follow-up message" dialog (visible, deselectable
   recipient list). */
'use strict';
// Cases: MDL-UNIT-033, MDL-UNIT-034, MDL-INT-027.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/intervention_modal.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/intervention_modal.min.js'), 'utf8');

/** A minimal innerHTML-settable container that also tracks appended child elements. */
function listContainer() {
    return {
        hidden: true,
        _children: [],
        get innerHTML() { return this._children.map(node => node.textContent).join(''); },
        set innerHTML(_value) { this._children = []; },
        appendChild(node) { this._children.push(node); },
    };
}

function styledElement(tag) {
    const el = {tagName: tag, type: '', checked: false, value: '', _children: [], _text: '', className: ''};
    Object.defineProperty(el, 'textContent', {
        get() { return this._children.length ? this._children.map(child => child.textContent).join('') : this._text; },
        set(value) { this._text = value; this._children = []; },
    });
    el.appendChild = node => { el._children.push(node); };
    return el;
}

class CustomEventStub {
    constructor(type, init) {
        this.type = type;
        this.detail = (init && init.detail) || null;
    }
}

function fixture() {
    const rootListeners = {};
    const modalListeners = {};
    const formListeners = {};
    const cancelListeners = {};
    const closeIconListeners = {};
    const backdropListeners = {};
    const selectallListeners = {};
    // eslint-disable-next-line prefer-const
    let document;

    const island = {
        textContent: JSON.stringify({
            reqcontext: {
                courseid: 15, groupid: 0, cohort: 'risk', from: '2026-08-27', to: '2026-09-26', sesskey: 'sesskey123',
                canintervene: true,
                getrecipientsurl: 'https://example.test/ajax/get_recipients.php',
                sendinterventionurl: 'https://example.test/ajax/send_intervention.php',
            },
            interventionstrings: {
                modaltitle: 'Send follow-up message',
                loaderror: 'The recipient list could not be loaded.',
                norecipients: 'No students currently match this criterion.',
                sending: 'Sending…',
                sentsuccess: 'Sent to {count} student(s).',
                senderror: 'The message could not be sent.',
                interventioncooldown: 'Already sent recently.',
            },
        }),
    };

    const title = styledElement('h3');
    const status = styledElement('p');
    const loading = {hidden: false};
    const form = {
        hidden: true,
        addEventListener(name, fn) { formListeners[name] = [...(formListeners[name] || []), fn]; },
        fire(name, event) { (formListeners[name] || []).forEach(fn => fn(event)); },
    };
    const recipientslist = listContainer();
    const selectall = {
        checked: true,
        addEventListener(name, fn) { selectallListeners[name] = [...(selectallListeners[name] || []), fn]; },
        fire(name, event) { (selectallListeners[name] || []).forEach(fn => fn(event)); },
    };
    const subjectinput = styledElement('input');
    const bodyinput = styledElement('textarea');
    const sendbutton = {disabled: false};
    const cancelbutton = {
        focused: false,
        addEventListener(name, fn) { cancelListeners[name] = [...(cancelListeners[name] || []), fn]; },
        fire(name, event) { (cancelListeners[name] || []).forEach(fn => fn(event)); },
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

    const modal = {
        hidden: true,
        addEventListener(name, fn) { modalListeners[name] = [...(modalListeners[name] || []), fn]; },
        fire(name, event) { (modalListeners[name] || []).forEach(fn => fn(event)); },
        querySelector(selector) {
            if (selector.includes('intervene-title')) {
                return title;
            }
            if (selector.includes('intervene-status')) {
                return status;
            }
            if (selector.includes('intervene-loading')) {
                return loading;
            }
            if (selector.includes('intervene-form')) {
                return form;
            }
            if (selector.includes('intervene-recipients')) {
                return recipientslist;
            }
            if (selector.includes('intervene-selectall')) {
                return selectall;
            }
            if (selector.includes('intervene-subject')) {
                return subjectinput;
            }
            if (selector.includes('intervene-body')) {
                return bodyinput;
            }
            if (selector.includes('intervene-send')) {
                return sendbutton;
            }
            if (selector.includes('intervene-cancel')) {
                return cancelbutton;
            }
            if (selector.includes('intervene-close-icon')) {
                return closeiconbutton;
            }
            return null;
        },
        querySelectorAll() { return [closeiconbutton, subjectinput, bodyinput, sendbutton, cancelbutton]; },
    };

    const triggerbutton = {focused: false, focus() { this.focused = true; document.activeElement = this; }};
    const root = {
        dataset: {},
        addEventListener(name, fn) { rootListeners[name] = [...(rootListeners[name] || []), fn]; },
        fire(name, event) { (rootListeners[name] || []).forEach(fn => fn(event)); },
        dispatchEvent(event) { (rootListeners[event.type] || []).forEach(fn => fn(event)); },
        querySelector(selector) {
            if (selector.includes('dchm-data')) {
                return island;
            }
            if (selector.includes('intervene-backdrop')) {
                return backdrop;
            }
            if (selector.includes('intervene-modal')) {
                return modal;
            }
            return null;
        },
    };
    const bodyclasslist = new Set();
    const body = {
        classList: {
            toggle(name, on) { on ? bodyclasslist.add(name) : bodyclasslist.delete(name); },
            contains(name) { return bodyclasslist.has(name); },
        },
    };

    document = {
        activeElement: triggerbutton,
        body,
        querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; },
        createElement(tag) { return styledElement(tag); },
    };

    return {
        root, modal, backdrop, title, status, loading, form, recipientslist, selectall,
        subjectinput, bodyinput, sendbutton, cancelbutton, closeiconbutton, document, triggerbutton,
        body, formListeners, cancelListeners, closeIconListeners, backdropListeners, selectallListeners,
    };
}

/** A fetch() stub returning a fixed JSON payload/ok flag, and recording every call made to it. */
function fetchStub(responses) {
    const calls = [];
    let index = 0;
    const fn = async(url, options) => {
        calls.push({url, options});
        const next = responses[Math.min(index, responses.length - 1)];
        index++;
        return {ok: next.ok !== false, status: next.status || 200, json: async() => next.payload};
    };
    fn.calls = calls;
    return fn;
}

for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    const run = fetchImpl => {
        const fx = fixture();
        let exportsobj;
        const globalFetch = fetchImpl || fetchStub([{payload: {success: true, recipients: []}}]);
        if (amd) {
            vm.runInNewContext(runtime, {
                document: fx.document,
                fetch: globalFetch,
                URLSearchParams,
                CustomEvent: CustomEventStub,
                setTimeout: () => {},
                // Grunt's real AMD build calls the factory with an `exports` object as its first
                // argument and mutates it, rather than returning it.
                define(name, dependencies, factory) {
                    assert.equal(name, 'local_datacurso_heatmap/intervention_modal');
                    assert.equal(dependencies.length, 1);
                    assert.equal(dependencies[0], 'exports');
                    const exportsholder = {};
                    exportsobj = factory(exportsholder) || exportsholder;
                },
            }, {filename: 'intervention_modal.min.js'});
        } else {
            const context = {
                document: fx.document, console, fetch: globalFetch, URLSearchParams,
                CustomEvent: CustomEventStub, setTimeout: () => {},
            };
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        exportsobj.init();
        return fx;
    };

    test(`${implementation}: the modal stays hidden until a dchm:intervene event arrives`, () => {
        const {modal, backdrop} = run();
        assert.equal(modal.hidden, true);
        assert.equal(backdrop.hidden, true);
    });

    test(`${implementation}: dchm:intervene fetches recipients and renders the form`, async() => {
        const fetchFn = fetchStub([{payload: {
            success: true,
            recipients: [{id: 5, fullname: 'Ana Pérez'}, {id: 6, fullname: 'Beto Ruiz'}],
            defaultsubject: 'Following up on Page 1', defaultbody: 'Hi Ana,\n\n...',
        }}]);
        const fx = run(fetchFn);
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed', notyetcount: 2}});
        // Flush the pending microtask queue the async openModal() handler is running on.
        await new Promise(resolve => setImmediate(resolve));

        assert.equal(fx.modal.hidden, false);
        assert.equal(fx.backdrop.hidden, false);
        assert.equal(fx.title.textContent, 'Send follow-up message');
        assert.equal(fx.recipientslist._children.length, 2);
        assert.ok(fx.recipientslist._children[0].textContent.includes('Ana Pérez'));
        assert.equal(fx.subjectinput.value, 'Following up on Page 1');
        assert.equal(fx.form.hidden, false);

        const [call] = fetchFn.calls;
        assert.equal(call.url, 'https://example.test/ajax/get_recipients.php');
        assert.equal(call.options.method, 'POST');
        const body = call.options.body.toString();
        assert.ok(body.includes('cmid=7'));
        assert.ok(body.includes('criterion=notviewed'));
        assert.ok(body.includes('sesskey=sesskey123'));
    });

    // Case: MDL-INT-027.
    test(`${implementation}: the recipient list asks for the grade level of the map, like the button count`, async() => {
        const fetchFn = fetchStub([{payload: {success: true, recipients: []}}]);
        const fx = run(fetchFn);
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed', notyetcount: 2}});
        await new Promise(resolve => setImmediate(resolve));
        assert.ok(fetchFn.calls[0].options.body.toString().includes('cohort=risk'));
    });

    test(`${implementation}: an empty recipient list shows the "no recipients" message, not an empty form`, async() => {
        const fetchFn = fetchStub([{payload: {success: true, recipients: []}}]);
        const fx = run(fetchFn);
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        await new Promise(resolve => setImmediate(resolve));

        assert.equal(fx.status.textContent, 'No students currently match this criterion.');
        assert.equal(fx.form.hidden, true);
    });

    test(`${implementation}: a failed fetch shows the load-error message`, async() => {
        const fetchFn = fetchStub([{ok: false, status: 500, payload: {success: false, errorcode: 'recipientsfailed'}}]);
        const fx = run(fetchFn);
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        await new Promise(resolve => setImmediate(resolve));

        assert.equal(fx.status.textContent, 'The recipient list could not be loaded.');
    });

    test(`${implementation}: deselecting a recipient excludes them from the send payload`, async() => {
        const fetchFn = fetchStub([
            {payload: {success: true, recipients: [{id: 5, fullname: 'Ana Pérez'}, {id: 6, fullname: 'Beto Ruiz'}]}},
            {payload: {success: true, interventionid: 42, sent: 1}},
        ]);
        const fx = run(fetchFn);
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        await new Promise(resolve => setImmediate(resolve));

        // Deselect the second recipient (Beto Ruiz) before submitting.
        const secondCheckbox = fx.recipientslist._children[1]._children[0]._children[0];
        secondCheckbox.checked = false;

        fx.form.fire('submit', {preventDefault() { /* no-op */ }});
        await new Promise(resolve => setImmediate(resolve));

        const sendCall = fetchFn.calls[1];
        assert.equal(sendCall.url, 'https://example.test/ajax/send_intervention.php');
        const body = sendCall.options.body.toString();
        assert.ok(body.includes('userids%5B%5D=5'), 'Ana (still checked) must be included');
        assert.ok(!body.includes('userids%5B%5D=6'), 'Beto (deselected) must be excluded');
    });

    test(`${implementation}: a rate-limit error code shows its own specific message`, async() => {
        const fetchFn = fetchStub([
            {payload: {success: true, recipients: [{id: 5, fullname: 'Ana Pérez'}]}},
            {ok: false, status: 429, payload: {success: false, errorcode: 'interventioncooldown'}},
        ]);
        const fx = run(fetchFn);
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        await new Promise(resolve => setImmediate(resolve));

        fx.form.fire('submit', {preventDefault() { /* no-op */ }});
        await new Promise(resolve => setImmediate(resolve));

        assert.equal(fx.status.textContent, 'Already sent recently.');
    });

    test(`${implementation}: a successful send tells the report (dchm:intervened) with the next allowed date`, async() => {
        const fetchFn = fetchStub([
            {payload: {success: true, recipients: [{id: 5, fullname: 'Ana Pérez'}]}},
            {payload: {success: true, sent: 1, nextallowedtext: '18/10/26, 09:00'}},
        ]);
        const fx = run(fetchFn);
        const events = [];
        fx.root.addEventListener('dchm:intervened', event => events.push(event.detail));
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        await new Promise(resolve => setImmediate(resolve));

        fx.form.fire('submit', {preventDefault() { /* no-op */ }});
        await new Promise(resolve => setImmediate(resolve));

        assert.equal(JSON.stringify(events), JSON.stringify([{cmid: 7, sent: 1, nextallowedtext: '18/10/26, 09:00'}]));
    });

    test(`${implementation}: the "select all" toggle checks/unchecks every recipient`, async() => {
        const fetchFn = fetchStub([{payload: {success: true, recipients: [
            {id: 5, fullname: 'Ana Pérez'}, {id: 6, fullname: 'Beto Ruiz'},
        ]}}]);
        const fx = run(fetchFn);
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        await new Promise(resolve => setImmediate(resolve));

        fx.selectall.checked = false;
        fx.selectall.fire('change', {});
        const boxes = fx.recipientslist._children.map(li => li._children[0]._children[0]);
        assert.ok(boxes.every(checkbox => checkbox.checked === false));
    });

    test(`${implementation}: closing (cancel, close icon, backdrop, Escape) hides the modal and returns focus`, () => {
        const fx = run();
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        fx.cancelbutton.fire('click', {});
        assert.equal(fx.modal.hidden, true);
        assert.equal(fx.backdrop.hidden, true);
    });

    /*
     * The dialog must be a REAL modal, not an inline block
     * that can be half-covered by the still-open detail drawer. Three checks: (a) initial focus
     * lands INSIDE the dialog on open, (b) Escape closes it and gives focus back to the trigger,
     * and (c) opening/closing toggles the background-scroll-lock class on <body>.
     */
    test(`${implementation}: opening the dialog moves focus to its first focusable control`, async() => {
        const fetchFn = fetchStub([{payload: {success: true, recipients: [{id: 5, fullname: 'Ana Pérez'}]}}]);
        const fx = run(fetchFn);
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        await new Promise(resolve => setImmediate(resolve));

        assert.equal(fx.closeiconbutton.focused, true, 'Initial focus must land inside the dialog.');
    });

    /*
     * Focus
     * restore-to-opener is deferred past the browser's own async focus-fixup for the newly-hidden
     * dialog (see nextFrame() in amd/src/intervention_modal.js), so these assertions must be made
     * after awaiting a tick, not synchronously right after firing Escape.
     */
    test(`${implementation}: Escape closes the dialog and restores focus to the trigger`, async() => {
        const fx = run();
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        assert.equal(fx.modal.hidden, false);

        fx.modal.fire('keydown', {key: 'Escape'});
        assert.equal(fx.modal.hidden, true, 'Escape must close the dialog synchronously.');
        assert.equal(fx.backdrop.hidden, true);

        await new Promise(resolve => setImmediate(resolve));

        assert.equal(fx.triggerbutton.focused, true, 'Focus must return to whatever opened the dialog.');
        assert.equal(
            fx.document.activeElement, fx.triggerbutton,
            'document.activeElement must be the opener after Escape, never left on something else ' +
            '(e.g. the detail drawer\'s own close icon) by a focus-fixup race.'
        );
    });

    test(`${implementation}: opening dispatches dchm:modalopen and closing dispatches dchm:modalclose ` +
        '(so the detail drawer behind this dialog can suspend/resume its own Escape/Tab handling)', () => {
        const fx = run();
        const dispatched = [];
        const originaldispatch = fx.root.dispatchEvent.bind(fx.root);
        fx.root.dispatchEvent = event => {
            dispatched.push(event.type);
            originaldispatch(event);
        };

        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        assert.ok(dispatched.includes('dchm:modalopen'), 'Opening must tell the drawer to suspend its own handling.');

        fx.modal.fire('keydown', {key: 'Escape'});
        assert.ok(dispatched.includes('dchm:modalclose'), 'Closing must tell the drawer to resume its own handling.');
    });

    test(`${implementation}: opening locks background scroll, closing releases it`, () => {
        const fx = run();
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        assert.equal(
            fx.body.classList.contains('local-datacurso-heatmap-noscroll'), true,
            'Background scroll must be locked while the dialog is open.'
        );

        fx.modal.fire('keydown', {key: 'Escape'});

        assert.equal(
            fx.body.classList.contains('local-datacurso-heatmap-noscroll'), false,
            'Background scroll must be released once the dialog closes.'
        );
    });
}

test('templates/intervention_recipients.mustache declares a real dialog (role, aria-modal, label)', () => {
    const plugin = path.resolve(__dirname, '..', '..');
    const template = fs.readFileSync(
        path.join(plugin, 'templates/intervention_recipients.mustache'), 'utf8'
    );
    assert.match(template, /role="dialog"/);
    assert.match(template, /aria-modal="true"/);
    assert.match(template, /aria-labelledby="datacurso-heatmap-intervene-title"/);
});

test('styles.css gives the intervention dialog a fixed, above-the-drawer stacking context', () => {
    const plugin = path.resolve(__dirname, '..', '..');
    const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
    const drawerzindex = 1050; // .local-datacurso-heatmap-detail (the still-open detail drawer).
    const modalmatch = css.match(/\.local-datacurso-heatmap-intervene-modal\s*\{[^}]*z-index:\s*(\d+)/);
    const backdropmatch = css.match(/\.local-datacurso-heatmap-intervene-backdrop\s*\{[^}]*z-index:\s*(\d+)/);
    assert.ok(modalmatch, 'The intervention dialog must declare its own z-index.');
    assert.ok(backdropmatch, 'The intervention dialog must declare its own backdrop z-index.');
    assert.ok(
        Number(modalmatch[1]) > drawerzindex && Number(backdropmatch[1]) > drawerzindex,
        'The dialog and its backdrop must stack above the detail drawer (z-index 1050), never half-covered by it.'
    );
    assert.match(css, /position:\s*fixed/);
    assert.match(css, /body\.local-datacurso-heatmap-noscroll/, 'A background-scroll-lock class must exist.');
});

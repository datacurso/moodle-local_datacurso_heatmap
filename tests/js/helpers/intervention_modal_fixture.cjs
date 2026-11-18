/* Fakes for tests/js/intervention_modal_test.cjs: the core modules the follow-up dialog imports
   (core/modal_save_cancel, core/modal_events, core/templates, core/str and core/ajax) and the report
   page around it. No DOM library: each fake keeps only what the dialog reads or writes. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const COMPONENT = 'local_datacurso_heatmap';

/** A DOM element reduced to the properties and events the dialog uses. */
class FakeElement {
    /**
     * @param {object} props Initial properties.
     */
    constructor(props = {}) {
        this.value = '';
        this.checked = false;
        this.textContent = '';
        this.listeners = {};
        Object.assign(this, props);
    }

    /**
     * @param {string} name Event name.
     * @param {Function} listener Listener.
     */
    addEventListener(name, listener) {
        this.listeners[name] = [...(this.listeners[name] || []), listener];
    }

    /**
     * Dispatch an event to the listeners.
     *
     * @param {string} name Event name.
     * @param {object} extra Extra event properties.
     * @returns {object} The event, to check whether its default was prevented.
     */
    fire(name, extra = {}) {
        const event = {type: name, defaultPrevented: false, ...extra};
        event.preventDefault = () => {
            event.defaultPrevented = true;
        };
        (this.listeners[name] || []).forEach(listener => listener(event));
        return event;
    }

    /**
     * Same contract as EventTarget.dispatchEvent for the CustomEvent stub below.
     *
     * @param {object} event Event.
     */
    dispatchEvent(event) {
        (this.listeners[event.type] || []).forEach(listener => listener(event));
    }
}

/**
 * The data-region value of a selector.
 *
 * @param {string} selector CSS selector.
 * @returns {string} The region name.
 */
const regionOf = selector => {
    const match = /data-region="([^"]+)"/.exec(selector);
    assert.ok(match, `the dialog must select by data-region, got ${selector}`);
    return match[1];
};

/**
 * The body the recipients template would produce for a context.
 *
 * @param {object} context Template context.
 * @returns {FakeElement} The body element, with its parts as properties.
 */
const buildBody = context => {
    const body = new FakeElement();
    body.status = new FakeElement({textContent: context.status || ''});
    body.recipients = (context.recipients || []).map(recipient => new FakeElement({
        value: String(recipient.id), checked: true,
    }));
    body.form = new FakeElement();
    body.selectall = new FakeElement({checked: true});
    body.subject = new FakeElement({value: context.subject || ''});
    body.message = new FakeElement({value: context.message || ''});
    const regions = {'intervene-status': body.status};
    if (context.hasrecipients) {
        Object.assign(regions, {
            'intervene-form': body.form, 'intervene-selectall': body.selectall,
            'intervene-subject': body.subject, 'intervene-message': body.message,
        });
    }
    body.querySelector = selector => regions[regionOf(selector)] || null;
    body.querySelectorAll = selector => {
        if (regionOf(selector) === 'intervene-recipient') {
            return body.recipients;
        }
        return [];
    };
    return body;
};

/** core/modal_save_cancel instance reduced to what the dialog calls. */
class FakeModal {
    /**
     * @param {object} config ModalSaveCancel.create() configuration.
     * @param {object[]} renders Every template render so far.
     */
    constructor(config, renders) {
        this.config = config;
        this.renders = renders;
        this.listeners = {};
        this.disabled = {save: false};
        this.shown = false;
        this.destroyed = false;
        this.setBody(config.body);
    }

    /**
     * @param {string} html Output of the fake renderForPromise.
     */
    setBody(html) {
        const index = Number(String(html).replace('render:', ''));
        this.body = buildBody(this.renders[index].context);
    }

    /** @returns {object[]} jQuery-like wrapper of the body. */
    getBody() {
        return [this.body];
    }

    /** @returns {object} jQuery-like root with on(). */
    getRoot() {
        return {
            on: (name, listener) => {
                this.listeners[name] = [...(this.listeners[name] || []), listener];
            },
        };
    }

    /**
     * Fire a modal event as core/modal would.
     *
     * @param {string} name Event name.
     * @returns {object} The event.
     */
    trigger(name) {
        const event = {defaultPrevented: false};
        event.preventDefault = () => {
            event.defaultPrevented = true;
        };
        (this.listeners[name] || []).forEach(listener => listener(event, this));
        return event;
    }

    /**
     * @param {string} action Button action.
     * @param {boolean} disabled Disabled flag.
     */
    setButtonDisabled(action, disabled) {
        this.disabled[action] = disabled;
    }

    show() {
        this.shown = true;
    }

    destroy() {
        this.destroyed = true;
        this.trigger('hidden');
    }
}

/**
 * The English strings of the plugin, read from its language file.
 *
 * @param {string} plugin Plugin root.
 * @returns {Map<string, string>} Strings by key.
 */
const englishStrings = plugin => {
    const source = fs.readFileSync(path.join(plugin, 'lang/en', `${COMPONENT}.php`), 'utf8');
    const strings = new Map();
    for (const match of source.matchAll(/^\$string\['([^']+)'\] = '((?:[^'\\]|\\.)*)';$/gms)) {
        strings.set(match[1], match[2].replace(/\\'/g, "'"));
    }
    return strings;
};

/**
 * Stubs of the core AMD modules the dialog imports, recording what it does with them.
 *
 * @param {string} plugin Plugin root.
 * @returns {object} {stubs, modals, renders}.
 */
const coreStubs = plugin => {
    const strings = englishStrings(plugin);
    const modals = [];
    const renders = [];
    const lookup = (key, component, param) => {
        assert.equal(component, COMPONENT);
        assert.ok(strings.has(key), `unknown string ${key}`);
        return strings.get(key).replace('{$a}', String(param));
    };
    const stubs = {
        'core/str': {
            __esModule: true,
            getString: async(key, component, param) => lookup(key, component, param),
            getStrings: async requests => requests.map(request => lookup(request.key, request.component, request.param)),
        },
        'core/notification': {
            __esModule: true,
            default: {
                exception: error => {
                    throw error;
                },
            },
        },
        'core/modal_events': {
            __esModule: true,
            default: {save: 'save', cancel: 'cancel', hidden: 'hidden', shown: 'shown', outsideClick: 'outsideClick'},
        },
        'core/templates': {
            __esModule: true,
            default: {
                renderForPromise: async(name, context) => {
                    renders.push({name, context});
                    return {html: `render:${renders.length - 1}`, js: ''};
                },
            },
        },
        'core/modal_save_cancel': {
            __esModule: true,
            default: {
                create: async config => {
                    const modal = new FakeModal(config, renders);
                    modals.push(modal);
                    return modal;
                },
            },
        },
    };
    return {stubs, modals, renders};
};

/**
 * The report page: its root, the data island and the element that had focus.
 *
 * @param {object} island Island content.
 * @returns {object} {document, root, opener, CustomEvent}.
 */
const makeDocument = island => {
    const root = new FakeElement({dataset: {}});
    const data = new FakeElement({textContent: JSON.stringify(island)});
    root.querySelector = selector => {
        if (regionOf(selector) === 'dchm-data') {
            return data;
        }
        return null;
    };
    const opener = new FakeElement();
    const document = {
        activeElement: opener,
        querySelector(selector) {
            assert.equal(selector, '[data-region="datacurso-heatmap-report"]');
            return root;
        },
    };
    class CustomEvent {
        constructor(type, init) {
            this.type = type;
            this.detail = (init && init.detail) || null;
        }
    }
    root.fire = (name, extra) => root.dispatchEvent({type: name, ...extra});
    return {document, root, opener, CustomEvent};
};

/**
 * A core/ajax stub answering each call() with fixed answers in order. hold() makes the next call
 * wait until release(answer).
 *
 * @param {object[]} answers Answers: {data} resolves with the data, {error} rejects with it.
 * @returns {object} {module, calls, hold(), release()}: module is the core/ajax stub.
 */
const ajaxStub = answers => {
    const calls = [];
    let index = 0;
    let held = null;
    let resolveHeld = null;
    const settle = answer => {
        if (answer.error) {
            return Promise.reject(answer.error);
        }
        return Promise.resolve(answer.data);
    };
    const promiseFor = () => {
        if (held) {
            const waiting = held.promise;
            held = null;
            return waiting.then(settle);
        }
        const next = answers[Math.min(index, answers.length - 1)];
        index++;
        return settle(next);
    };
    const call = requests => {
        calls.push(...JSON.parse(JSON.stringify(requests)));
        return requests.map(promiseFor);
    };
    const stub = {module: {__esModule: true, call}, calls};
    stub.hold = () => {
        held = {};
        held.promise = new Promise(resolve => {
            resolveHeld = resolve;
        });
    };
    stub.release = answer => resolveHeld(answer);
    return stub;
};

/**
 * Let every pending promise chain of the dialog settle.
 *
 * @returns {Promise<void>}
 */
const flush = async() => {
    for (let tick = 0; tick < 20; tick++) {
        await new Promise(resolve => setImmediate(resolve));
    }
};

module.exports = {coreStubs, makeDocument, ajaxStub, flush};

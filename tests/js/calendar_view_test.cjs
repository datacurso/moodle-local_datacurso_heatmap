/* Unit tests for the activity-per-hour view switch (typical week / by date). */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createLoader} = require('./helpers/amd_module.cjs');

const PREFERENCE = 'local_datacurso_heatmap_calendarview';

/**
 * A report root with the two buttons of the switch.
 *
 * @param {string} view View the page opens with.
 * @return {Object} Fixture.
 */
function fixture(view = 'week') {
    const buttons = ['week', 'date'].map(name => {
        const button = {
            dataset: {view: name}, attributes: {}, listeners: {},
            setAttribute(key, value) { this.attributes[key] = value; },
            addEventListener(event, fn) { this.listeners[event] = fn; },
        };
        return button;
    });
    const root = {
        dataset: {calendarView: view},
        querySelectorAll(selector) {
            assert.match(selector, /calendar-view-toggle/);
            return buttons;
        },
    };
    const document = {querySelector: () => root};
    return {root, buttons, document};
}

const load = (document, saved, failing = false) => createLoader({document}, {
    'core_user/repository': {setUserPreference: (name, value) => {
        saved.push([name, value]);
        return failing ? Promise.reject(new Error('offline')) : Promise.resolve();
    }},
    'core/notification': {default: {exception: error => saved.push(['error', error.message])}},
}, false)('local_datacurso_heatmap/calendar_view');

test('the switch shows the pressed state of the current view when the page opens', () => {
    const {buttons, document} = fixture('week');
    load(document, []).init();
    assert.equal(buttons[0].attributes['aria-pressed'], 'true');
    assert.equal(buttons[1].attributes['aria-pressed'], 'false');
});

test('choosing By date switches the view of the report and remembers the choice', () => {
    const saved = [];
    const {root, buttons, document} = fixture('week');
    load(document, saved).init();
    buttons[1].listeners.click();
    assert.equal(root.dataset.calendarView, 'date');
    assert.equal(buttons[1].attributes['aria-pressed'], 'true');
    assert.equal(buttons[0].attributes['aria-pressed'], 'false');
    assert.deepEqual(saved, [[PREFERENCE, 1]]);
});

test('going back to the typical week saves the default', () => {
    const saved = [];
    const {root, buttons, document} = fixture('date');
    load(document, saved).init();
    buttons[0].listeners.click();
    assert.equal(root.dataset.calendarView, 'week');
    assert.deepEqual(saved, [[PREFERENCE, 0]]);
});

test('choosing the view that is already showing does nothing', () => {
    const saved = [];
    const {buttons, document} = fixture('week');
    load(document, saved).init();
    buttons[0].listeners.click();
    assert.deepEqual(saved, []);
});

test('a preference that cannot be saved is reported but the view still changes', async() => {
    const saved = [];
    const {root, buttons, document} = fixture('week');
    load(document, saved, true).init();
    buttons[1].listeners.click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(root.dataset.calendarView, 'date');
    assert.deepEqual(saved.at(-1), ['error', 'offline']);
});

test('the switch is wired once per page', () => {
    const {buttons, document} = fixture('week');
    const module = load(document, []);
    module.init();
    const first = buttons[1].listeners.click;
    module.init();
    assert.equal(buttons[1].listeners.click, first);
});

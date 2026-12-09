/* Unit tests for the quick read of the Summary tab: one line with an ellipsis and a "more" toggle. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createLoader} = require('./helpers/amd_module.cjs');

/**
 * The quick read block of the Summary.
 *
 * @param {boolean} overflowing Whether the sentence is wider than its line.
 * @return {Object} Fixture.
 */
function fixture(overflowing) {
    const text = {dataset: {}, scrollWidth: overflowing ? 900 : 300, clientWidth: 500};
    const button = {
        hidden: true, textContent: 'more', dataset: {labelMore: 'more', labelLess: 'less'}, attributes: {}, listeners: {},
        setAttribute(key, value) { this.attributes[key] = value; },
        addEventListener(event, fn) { this.listeners[event] = fn; },
    };
    const root = {
        dataset: {},
        querySelector: selector => (selector.includes('quickread-text') ? text : button),
    };
    const win = {listeners: {}, addEventListener(event, fn) { this.listeners[event] = fn; }};
    return {text, button, root, win, document: {querySelector: () => root}};
}

const load = fx => createLoader({document: fx.document, window: fx.win}, {}, false)('local_datacurso_heatmap/summary');

test('a sentence wider than its line is cut and offers "more"', () => {
    const fx = fixture(true);
    load(fx).init();
    assert.equal(fx.text.dataset.collapsed, 'true');
    assert.equal(fx.button.hidden, false);
    assert.equal(fx.button.attributes['aria-expanded'], 'false');
});

test('a sentence that fits needs no toggle', () => {
    const fx = fixture(false);
    load(fx).init();
    assert.equal(fx.button.hidden, true);
    assert.notEqual(fx.text.dataset.collapsed, 'true');
});

test('"more" shows the whole sentence and "less" cuts it again', () => {
    const fx = fixture(true);
    load(fx).init();
    fx.button.listeners.click();
    assert.equal(fx.text.dataset.collapsed, 'false');
    assert.equal(fx.button.attributes['aria-expanded'], 'true');
    assert.equal(fx.button.textContent, 'less');
    fx.button.listeners.click();
    assert.equal(fx.text.dataset.collapsed, 'true');
    assert.equal(fx.button.textContent, 'more');
});

test('a page without the Summary is left alone', () => {
    const fx = fixture(true);
    fx.document.querySelector = () => null;
    load(fx).init();
    assert.equal(fx.text.dataset.collapsed, undefined);
});

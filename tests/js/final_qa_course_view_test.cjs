/*
 * Course view fixes from the final QA (private/verificacion/final-qa-vista-curso/informe.md):
 * story buttons in the same order as "Descargar", before/after time pairs on one line when there
 * is room, room under and beside the table for Moodle's fixed "?" button, one period title in the
 * compare filters, filter cards that use the full width, and no wrong view shown before tabs.js
 * has read the URL hash.
 *
 * Plain source-text assertions, like the other template tests of this plugin.
 *
 * Run: node --test tests/js/final_qa_course_view_test.cjs
 */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');
const css = read('styles.css').replace(/\/\*[\s\S]*?\*\//g, '');

/**
 * Declarations of the rule whose selector list contains exactly `selector`.
 *
 * @param {string} selector
 * @returns {string}
 */
function ruleBody(selector) {
    for (const chunk of css.split('}')) {
        const brace = chunk.indexOf('{');
        if (brace === -1) {
            continue;
        }
        const selectors = chunk.slice(0, brace).split(',').map(s => s.trim().replace(/\s+/g, ' '));
        if (selectors.includes(selector)) {
            return chunk.slice(brace + 1);
        }
    }
    assert.fail(`expected a CSS rule for "${selector}"`);
    return '';
}

test('the story buttons come in the same order as "Descargar": Excel, then PDF', () => {
    const buttons = read('templates/storybuttons.mustache').match(/<button[\s\S]*?<\/button>/g) || [];
    const formats = buttons.map(button => (button.match(/value="([a-z]+)"/) || [])[1]);
    assert.deepEqual(formats, ['xlsx', 'pdf']);
    const card = read('templates/exportcard.mustache').match(/<button[\s\S]*?<\/button>/g) || [];
    const cardformats = card.map(button => (button.match(/value="([a-z]+)"/) || [])[1]);
    assert.deepEqual(cardformats, ['xlsx', 'pdf']);
});

test('a before/after time value never breaks inside, so the pair stays on one line when there is room', () => {
    const body = ruleBody('.local-datacurso-heatmap-compare-table .local-datacurso-heatmap-compare-value');
    assert.match(body, /display:\s*inline-block/);
    assert.match(body, /white-space:\s*nowrap/);
});

test('Moodle\'s fixed "?" button never covers the end of the before/after table', () => {
    assert.match(ruleBody('.local-datacurso-heatmap'), /margin-bottom:\s*4rem/);
    assert.match(ruleBody('.local-datacurso-heatmap-compare-table td:last-child'), /padding-right:\s*2\.5rem/);
});

test('the compare filters show one period title, "Período actual", as the legend of its card', () => {
    const template = read('templates/tabfilters.mustache');
    assert.doesNotMatch(template, /comparepairlabel/);
    const legend = template.match(/<legend[^>]*>([\s\S]*?)<\/legend>/)[1];
    assert.match(legend, /\{\{#hascomparerange\}\}\{\{#str\}\}compare:currentlegend, local_datacurso_heatmap\{\{\/str\}\}\{\{\/hascomparerange\}\}/);
    assert.match(legend, /\{\{\^hascomparerange\}\}\{\{#str\}\}periodfilter, local_datacurso_heatmap\{\{\/str\}\}\{\{\/hascomparerange\}\}/);
});

test('the filter cards share the full width of the open panel', () => {
    const body = ruleBody('.local-datacurso-heatmap-tabfilters-grid');
    assert.match(body, /repeat\(auto-fit,/);
    assert.doesNotMatch(body, /auto-fill/);
});

test('with JavaScript on, the content waits for tabs.js before showing a view, and shows anyway after 3s', () => {
    const selector = 'body.jsenabled .local-datacurso-heatmap:not([data-tabs-initialised]) .local-datacurso-heatmap-main';
    const body = ruleBody(selector);
    assert.match(body, /visibility:\s*hidden/);
    assert.match(body, /animation:\s*local-datacurso-heatmap-reveal 0s 3s forwards/);
    assert.match(css, /@keyframes local-datacurso-heatmap-reveal\s*\{\s*to\s*\{\s*visibility:\s*visible;?\s*\}\s*\}/);
});

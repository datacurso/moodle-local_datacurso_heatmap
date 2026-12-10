/* Before/after table (a Report Builder table): the summary figures are Moodle cards, the table sits in a
   scroll container so a narrow column never pushes the page wider, and the plugin's own CSS is only the
   activity button, the clickable row and the end of the last column. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');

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

test('task 3201: the summary figures are Moodle cards', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/compare.mustache'), 'utf8');
    const kpis = template.match(/data-region="compare-kpis"[\s\S]*?<p class="small text-muted" data-region="compare-change-help"/)[0];
    assert.equal((kpis.match(/<div class="card local-datacurso-heatmap-kpi" data-region="compare-kpi">/g) || []).length, 3);
    assert.equal((kpis.match(/<p class="small text-muted mb-1">/g) || []).length, 3, 'labels in plain small muted text');
    assert.doesNotMatch(template, /kpi-alert|kpi-label/);
    assert.doesNotMatch(css, /--dchm-row-|text-transform:\s*uppercase[^}]*\}\s*\.local-datacurso-heatmap-kpi-value/);
    assert.doesNotMatch(css, /\.local-datacurso-heatmap-kpi-label/);
});

test('3531: the table sits in a scroll container and the old hand-made table styles are gone', () => {
    assert.match(ruleBody('.local-datacurso-heatmap-compare-scroll'), /overflow-x:\s*auto/);
    assert.doesNotMatch(css, /local-datacurso-heatmap-compare-table|sort-indicator|sort-button/);
});

test('3531: the activity button looks like the text of its cell, and the end of the table clears the help button', () => {
    assert.match(ruleBody('.local-datacurso-heatmap-compare-scroll .local-datacurso-heatmap-compare-open'), /text-decoration:\s*none/);
    assert.match(ruleBody('.local-datacurso-heatmap-compare-scroll td:last-child'), /padding-right:\s*2\.5rem/);
    assert.match(ruleBody('.local-datacurso-heatmap-compare-scroll tbody tr'), /cursor:\s*pointer/);
});

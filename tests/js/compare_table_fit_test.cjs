/* Compare table width: at a desktop width the middle column is only ~550px wide, and long
   durations ("3 horas 28 minutos -> 13 minutos 31 segundos") kept on one line pushed the table to
   ~770px, hiding the reach change column (the one that matters) behind a horizontal scroll.
   The time cell must let each value wrap, between the two values, and the column headers must wrap. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const mustache = fs.readFileSync(path.join(plugin, 'templates/compare.mustache'), 'utf8');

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

test('the two time columns render one value each', () => {
    for (const column of ['timebefore', 'timeafter']) {
        const cell = mustache.match(new RegExp(`<td[^>]*compare:column:${column}[^>]*>([\\s\\S]*?)</td>`));
        assert.ok(cell, `${column} cell found`);
        assert.match(cell[0], /local-datacurso-heatmap-compare-time/);
        const values = cell[1].match(/class="local-datacurso-heatmap-compare-value"/g) || [];
        assert.equal(values.length, 1, 'one value in its own span');
    }
});

test('the time column wraps between values, never inside one', () => {
    assert.match(ruleBody('.local-datacurso-heatmap-compare-table .local-datacurso-heatmap-compare-time'),
        /white-space:\s*normal/);
    assert.match(ruleBody('.local-datacurso-heatmap-compare-table .local-datacurso-heatmap-compare-value'),
        /display:\s*inline-block/);
});

test('numeric column headers may wrap (beats the nowrap of .local-datacurso-heatmap-num)', () => {
    assert.match(ruleBody('.local-datacurso-heatmap-compare-table thead .local-datacurso-heatmap-num'),
        /white-space:\s*normal/);
});

test('the activity name keeps whole words and a minimum width now that the table has the full width', () => {
    const body = ruleBody('.local-datacurso-heatmap-compare-table th[scope="row"]');
    assert.match(body, /overflow-wrap:\s*normal/);
    assert.match(body, /min-width:\s*12rem/);
    assert.doesNotMatch(body, /break-word/);
});

test('task 3201: the summary figures are Moodle cards and the table uses Moodle striping', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/compare.mustache'), 'utf8');
    const kpis = template.match(/data-region="compare-kpis"[\s\S]*?<div class="local-datacurso-heatmap-compare-scroll/)[0];
    assert.equal((kpis.match(/<div class="card local-datacurso-heatmap-kpi" data-region="compare-kpi">/g) || []).length, 3);
    assert.equal((kpis.match(/<p class="small text-muted mb-1">/g) || []).length, 3, 'labels in plain small muted text');
    assert.doesNotMatch(template, /kpi-alert|kpi-label/);
    assert.match(template, /<table class="local-datacurso-heatmap-compare-table table table-striped table-hover table-sm"/);
    assert.doesNotMatch(css, /--dchm-row-|text-transform:\s*uppercase[^}]*\}\s*\.local-datacurso-heatmap-kpi-value/);
    assert.doesNotMatch(css, /\.local-datacurso-heatmap-kpi-label/);
});

test('task 3201: columns share the width: the section keeps short names whole, the change wraps', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/compare.mustache'), 'utf8');
    assert.match(template, /<td role="cell" class="local-datacurso-heatmap-compare-section"/);
    assert.match(ruleBody('.local-datacurso-heatmap-compare-table .local-datacurso-heatmap-compare-section'), /min-width:\s*8rem/);
    assert.match(ruleBody('.local-datacurso-heatmap-compare-table .local-datacurso-heatmap-compare-change'), /max-width:\s*20rem/);
});

/*
 * Task 3636: the data age ("Data from N minutes ago · Refresh now") sits in the title row of the
 * report, on the right and before Download and Ask Jedomi; the filters panel below it takes the full
 * width, with no statusline beside it.
 *
 * Plain source-text assertions, like the other template tests of this plugin.
 *
 * Run: node --test tests/js/title_row_actions_test.cjs
 */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');
const report = read('templates/report.mustache');
const header = read('templates/viewheader.mustache');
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

test('the statusline is rendered once, inside the view headers container (the title row)', () => {
    assert.equal((header.match(/local_datacurso_heatmap\/statusline/g) || []).length, 1,
        'the shared data age line is included once, by the headers.');
    const start = header.indexOf('class="local-datacurso-heatmap-viewheaders"');
    const stale = header.indexOf('local_datacurso_heatmap/statusline');
    assert.ok(start !== -1 && stale > start, 'the statusline is inside .local-datacurso-heatmap-viewheaders.');
    assert.equal((report.match(/local_datacurso_heatmap\/statusline/g) || []).length, 0,
        'report.mustache no longer includes it beside the filters.');
});

test('the filters row holds only the filters panels, so they take the full width', () => {
    const row = report.indexOf('data-region="filters-row"');
    const end = report.indexOf('sidebar-legend');
    const inside = report.slice(row, end);
    assert.doesNotMatch(inside, /statusline|status-line/);
    assert.match(inside, /\{\{#mapfilters\}\}\{\{> local_datacurso_heatmap\/filterspanel\}\}/);
    assert.match(ruleBody('.local-datacurso-heatmap-filtersrow-panels'), /width:\s*100%/);
    assert.doesNotMatch(css, /\.local-datacurso-heatmap-filtersrow\s*\{[^}]*display:\s*flex/);
});

test('the active header lines its title, the data age and its actions up in one row', () => {
    assert.match(ruleBody('.local-datacurso-heatmap-viewheaders'), /display:\s*flex/);
    assert.match(ruleBody('.local-datacurso-heatmap-viewheaders'), /flex-wrap:\s*wrap/);
    assert.match(ruleBody('.local-datacurso-heatmap-viewheader'), /display:\s*contents/);
    assert.match(ruleBody('.local-datacurso-heatmap-viewheader-title'), /order:\s*0/);
    assert.match(ruleBody('.local-datacurso-heatmap-statusline'), /order:\s*1/);
    assert.match(ruleBody('.local-datacurso-heatmap-viewheader-actions'), /order:\s*2/);
});

test('on a phone the actions wrap under the title', () => {
    const media = css.match(/@media \(max-width: 767\.98px\)\s*\{([\s\S]*?\n\})/g) || [];
    assert.ok(media.some(block => /viewheader-title[^}]*flex-basis:\s*100%/.test(block)),
        'the title takes a whole line below 768px.');
});

test('the data age keeps its bindings for amd/src/report.js', () => {
    const status = read('templates/statusline.mustache');
    for (const region of ['status-line', 'freshness', 'freshness-text', 'refresh-button', 'refresh-status']) {
        assert.equal((status.match(new RegExp(`data-region="${region}"`, 'g')) || []).length, 1, region);
    }
});

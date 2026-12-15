/*
 * Task 3457: the plugin content above the data is three one-line strips: the view header (title and
 * subtitle on the left, downloads and Ask Jedomi on the right), the filters row (the folded filters
 * summary at the full width; the data age is in the title row since task 3636) and one compact legend with a short count and an info block.
 *
 * Plain source-text assertions, like the other template tests of this plugin.
 *
 * Run: node --test tests/js/compact_strips_test.cjs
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
const legend = read('templates/legend.mustache');
const panel = read('templates/filterspanel.mustache');
const map = read('templates/course_map.mustache');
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

test('strip 1: the view header keeps the title and subtitle on one inline block, buttons on the right', () => {
    assert.match(ruleBody('.local-datacurso-heatmap-viewheader-title'), /display:\s*flex/);
    assert.match(ruleBody('.local-datacurso-heatmap-viewheader-title'), /align-items:\s*baseline/);
    assert.match(ruleBody('.local-datacurso-heatmap-viewheader'), /align-items:\s*center/);
});

test('strip 2: the data age is in the title row and the filters row holds the panels at the full width', () => {
    assert.doesNotMatch(header.replace(/\{\{!--?[\s\S]*?\}\}/g, ''), /data-region="freshness"/);
    assert.doesNotMatch(header, /data-region="refresh-button"/);
    assert.match(header, /\{\{> local_datacurso_heatmap\/statusline\}\}/);
    const status = read('templates/statusline.mustache');
    for (const region of ['freshness', 'freshness-text', 'refresh-button', 'refresh-status', 'freshness-stale']) {
        assert.match(status, new RegExp(`data-region="${region}"`));
    }
    const row = report.indexOf('data-region="filters-row"');
    assert.ok(row !== -1, 'a filters row wraps the panels');
    const rowEnd = report.indexOf('sidebar-legend');
    const inside = report.slice(row, rowEnd);
    assert.match(inside, /\{\{#mapfilters\}\}\{\{> local_datacurso_heatmap\/filterspanel\}\}/);
    assert.doesNotMatch(inside, /statusline/);
    assert.match(ruleBody('.local-datacurso-heatmap-filtersrow-panels'), /width:\s*100%/);
});

test('strip 2: the background update notice is short inline text, not a line of its own', () => {
    for (const lang of ['en', 'es']) {
        const match = read(`lang/${lang}/local_datacurso_heatmap.php`).match(/\$string\['snapshotstale'\] = '([^']*)';/);
        assert.ok(match && match[1].length <= 40, `${lang}: snapshotstale is a short text`);
    }
    assert.match(read('templates/statusline.mustache'), /<span[^>]*data-region="freshness-stale"/);
    assert.match(ruleBody('.local-datacurso-heatmap-freshness'), /flex-wrap:\s*nowrap/);
});

test('strip 3: the legend is one line with the count and an accessible info button', () => {
    assert.match(legend, /\{\{#legendinfo\}\}/);
    assert.match(legend, /data-region="legend-summary"/);
    assert.match(legend, /data-region="legend-contributing"/);
    assert.match(legend, /data-region="legend-excluded"/);
    const button = legend.match(/<button[^>]*data-region="legend-info-toggle"[^>]*>/);
    assert.ok(button, 'an info button');
    assert.match(button[0], /aria-expanded="false"/);
    assert.match(button[0], /aria-controls="\{\{id\}\}"/);
    assert.match(button[0], /data-toggle="collapse"/);
    assert.match(button[0], /data-bs-toggle="collapse"/);
    assert.match(button[0], /aria-label="\{\{#str\}\}legend:infolabel, local_datacurso_heatmap\{\{\/str\}\}"/);
    assert.match(legend, /class="collapse[^"]*"[^>]*id="\{\{id\}\}"|id="\{\{id\}\}"[^>]*class="collapse/);
    assert.match(legend, /\{\{privacytext\}\}/);
    assert.match(legend, /\{\{changehelp\}\}/);
    assert.match(legend, /data-region="legend-direction"/);
});

test('strip 3: the old population line and the loose direction line are gone from the report', () => {
    assert.doesNotMatch(report, /maptoolbar-population/);
    assert.doesNotMatch(report, /<p[^>]*data-region="legend-direction"/);
    assert.match(report, /\{\{#mapfilters\}\}\{\{> local_datacurso_heatmap\/legend\}\}\{\{\/mapfilters\}\}/);
    assert.match(report, /\{\{#filters\}\}\{\{> local_datacurso_heatmap\/legend\}\}\{\{\/filters\}\}/);
});

test('strip 3: the explanation of the change arrows moved from the map into the legend info', () => {
    assert.doesNotMatch(map, /data-region="map-change-help"/);
    assert.match(map, /local-datacurso-heatmap-cm-change|data-region="map-change-cards"/);
    assert.match(legend, /data-region="legend-change-help"/);
});

test('the filters panel does not repeat the privacy text the legend carries, but keeps the empty explanation', () => {
    assert.match(panel, /\{\{\^privacyinlegend\}\}[\s\S]*tabfilters-privacynote[\s\S]*\{\{\/privacyinlegend\}\}/);
    assert.match(panel, /data-region="tabfilters-consentempty"/);
});

test('styles: the legend lays out on one wrapping row without the less/more ends', () => {
    const legendbar = ruleBody('.local-datacurso-heatmap-legendbar .local-datacurso-heatmap-legend');
    assert.match(legendbar, /display:\s*flex/);
    assert.match(legendbar, /flex-wrap:\s*wrap/);
    assert.match(ruleBody('.local-datacurso-heatmap-legendbar'), /margin:\s*\.5rem 0 \.75rem/);
    assert.doesNotMatch(ruleBody('.local-datacurso-heatmap-legendbar'), /max-width/);
    assert.match(ruleBody('.local-datacurso-heatmap-legendbar .local-datacurso-heatmap-legend-ends'), /display:\s*none/);
});

test('every new string exists in English and Spanish', () => {
    const keys = ['legend:contributing', 'legend:contributingone', 'legend:infolabel',
        'privacy:short:required', 'privacy:short:required:few', 'privacy:short:required:one',
        'privacy:short:objection', 'privacy:short:objection:few', 'privacy:short:objection:one'];
    for (const lang of ['en', 'es']) {
        const source = read(`lang/${lang}/local_datacurso_heatmap.php`);
        for (const key of keys) {
            assert.ok(source.includes(`$string['${key}'] =`), `${lang}: ${key}`);
        }
    }
});

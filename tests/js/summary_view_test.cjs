/*
 * Task 3453: the Summary is the first tab of the report. Its five tiles, its quick read and its first row
 * of charts are in the first screen; the ranking and the monthly bars are below. The charts are drawn by
 * amd/src/charts.js from the figures in a data attribute, each with its accessible table.
 *
 * Plain source-text assertions, like the other template tests of this plugin.
 *
 * Run: node --test tests/js/summary_view_test.cjs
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
const summary = read('templates/summary.mustache');
const chart = read('templates/summary_chart.mustache');
const css = read('styles.css').replace(/\/\*[\s\S]*?\*\//g, '');
const view = read('view.php');
const withoutComments = source => source.replace(/\{\{!--?[\s\S]*?--?\}\}/g, '');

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

test('the Summary is the first tab, selected, and the map is no longer the one opening the report', () => {
    const summarytab = report.indexOf('data-tab="summary"');
    const maptab = report.indexOf('data-tab="map"');
    assert.ok(summarytab > -1 && summarytab < maptab, 'the Summary comes first in the menu');
    assert.match(report, /data-region="datacurso-heatmap-report" data-active-tab="summary"/);
    const block = report.slice(report.lastIndexOf('<button', summarytab), report.indexOf('</button>', summarytab));
    assert.match(block, /aria-selected="true"/);
    assert.match(block, /tabindex="0"/);
    assert.match(block, /tab:summary/);
    const mapblock = report.slice(report.lastIndexOf('<button', maptab), report.indexOf('</button>', maptab));
    assert.match(mapblock, /aria-selected="false"/);
    assert.match(mapblock, /tabindex="-1"/);
});

test('the narrow-screen select lists the Summary first', () => {
    const select = report.slice(report.indexOf('data-region="tabselect"'));
    assert.ok(select.indexOf('value="summary"') > -1 && select.indexOf('value="summary"') < select.indexOf('value="map"'));
});

test('the Summary panel is visible and the map panel is hidden when the page opens', () => {
    assert.match(report, /id="dchm-panel-summary"[^>]*data-tab-panel="summary"(?![^>]*hidden)[^>]*>/);
    assert.match(report, /data-tab-panel="map" hidden/);
    assert.match(withoutComments(report), /\{\{> local_datacurso_heatmap\/summary\}\}/);
});

test('the Summary has its own header: title, subtitle and Ask Jedomi, no download of a view that does not exist', () => {
    const block = header.slice(header.indexOf('view-header-summary'), header.indexOf('view-header-map'));
    assert.match(block, /tab:summary,/);
    assert.match(block, /tab:summary:desc/);
    assert.doesNotMatch(block, /exportcard/);
    assert.match(block, /\{\{#summaryask\}\}\{\{> local_datacurso_heatmap\/askjedomi\}\}\{\{\/summaryask\}\}/);
});

test('view.php gives the Summary its own Ask Jedomi button, with the map filters it shows and a tab name of its own', () => {
    assert.match(view, /'summaryask'\s*=>/);
    assert.match(view, /jedomi_button::prompt\('summary'/);
    assert.match(view, /'tabname'\s*=>\s*'summary'/);
});

test('the header and the filters of the Summary show only with the Summary, which borrows the map filters', () => {
    assert.match(ruleBody('.local-datacurso-heatmap:not([data-active-tab="summary"]) [data-region="view-header-summary"]'), /display:\s*none/);
    assert.match(ruleBody('.local-datacurso-heatmap[data-active-tab="summary"] [data-region="filters-panel-map"]'), /display:\s*block/);
    for (const card of ['cohort-filter-card', 'metric-filter-card']) {
        assert.match(ruleBody(`.local-datacurso-heatmap[data-active-tab="summary"] [data-region="${card}"]`), /display:\s*none/);
    }
});

test('five tiles with a figure, a change, an arrow that is not only a colour, and a trend', () => {
    const body = withoutComments(summary);
    assert.match(body, /data-region="summary-kpis"/);
    assert.match(body, /\{\{#kpis\}\}/);
    assert.match(body, /\{\{label\}\}/);
    assert.match(body, /\{\{value\}\}/);
    assert.match(body, /aria-hidden="true">&#9650;|aria-hidden="true">&#9660;/);
    assert.match(body, /<svg[^>]*aria-hidden="true"/);
    assert.match(body, /\{\{#spark\}\}<path d="\{\{path\}\}"/);
});

test('the trend of a tile is clipped to the tile, so no mark is ever drawn over the border', () => {
    const body = ruleBody('.local-datacurso-heatmap-sumkpi-spark');
    assert.match(body, /overflow:\s*hidden/);
    assert.match(body, /height:\s*14px/);
});

test('the quick read is one line with its toggle, and the tiles stay about 66 px tall', () => {
    const body = withoutComments(summary);
    assert.match(body, /data-region="summary-quickread"/);
    assert.match(body, /data-region="quickread-text"/);
    assert.match(body, /data-action="quickread-toggle"/);
    assert.match(ruleBody('.local-datacurso-heatmap-summary-quickread-text[data-collapsed="true"]'), /text-overflow:\s*ellipsis/);
    assert.match(ruleBody('.local-datacurso-heatmap-sumkpi'), /min-height:\s*66px/);
    assert.match(ruleBody('.local-datacurso-heatmap-sumkpis'), /grid-template-columns:\s*repeat\(5,\s*minmax\(0,\s*1fr\)\)/);
});

test('the first row holds the active students and the ring; the ranking and the months come below', () => {
    const body = withoutComments(summary);
    const first = body.indexOf('data-region="summary-firstrow"');
    const below = body.indexOf('data-region="summary-below"');
    assert.ok(first > -1 && below > first);
    assert.ok(body.indexOf('{{#active}}') > first && body.indexOf('{{#active}}') < below);
    assert.ok(body.indexOf('{{#types}}') > first && body.indexOf('{{#types}}') < below);
    assert.ok(body.indexOf('{{#ranking}}') > below);
    assert.ok(body.indexOf('{{#monthly}}') > below);
    assert.match(ruleBody('.local-datacurso-heatmap-summary-firstrow'), /grid-template-columns:/);
});

test('a selection under the minimum shows only the message, and a view being prepared the calculating block', () => {
    const body = withoutComments(summary);
    assert.match(body, /\{\{\^hasfigures\}\}[\s\S]*\{\{message\}\}/);
    assert.match(body, /\{\{#pending\}\}\{\{> local_datacurso_heatmap\/snapshot_pending\}\}\{\{\/pending\}\}/);
});

test('every chart card keeps its figures in a data attribute and has its table and its switch', () => {
    const body = withoutComments(chart);
    assert.match(body, /data-region="dchm-chart-card"/);
    assert.match(body, /data-region="dchm-chart" data-config="\{\{config\}\}"/);
    assert.doesNotMatch(body, /\{\{\{config\}\}\}/);
    assert.match(body, /data-action="chart-table"/);
    assert.match(body, /data-region="dchm-chart-table"[^>]*hidden/);
    assert.match(body, /\{\{#tables\}\}[\s\S]*data-table-mode="\{\{mode\}\}"/);
    assert.match(body, /\{\{#modes\}\}[\s\S]*data-action="chart-mode"[\s\S]*data-mode="\{\{mode\}\}"/);
    assert.match(body, /aria-pressed="\{\{#pressed\}\}true\{\{\/pressed\}\}\{\{\^pressed\}\}false\{\{\/pressed\}\}"/);
});

test('the Summary module is loaded by the page', () => {
    assert.match(view, /js_call_amd\('local_datacurso_heatmap\/summary', 'init'\)/);
});

/*
 * Task 3458: the activity-per-hour tab shows its chart in the first screen. The tab's own header lines
 * are gone (the time zone moved to the common header), the legend is one continuous scale with the view
 * switch on its line, and the typical week (heatmap and two bar charts, each with its accessible table)
 * is the default view, with the table by date one click away.
 *
 * Plain source-text assertions, like the other template tests of this plugin.
 *
 * Run: node --test tests/js/hour_view_test.cjs
 */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');
const calendar = read('templates/calendar.mustache');
const chart = read('templates/hour_chart.mustache');
const report = read('templates/report.mustache');
const header = read('templates/viewheader.mustache');
const legend = read('templates/legend.mustache');
const css = read('styles.css').replace(/\/\*[\s\S]*?\*\//g, '');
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

test('the tab drops its own title, subtitle and range lines; the time zone is in the common header', () => {
    const body = withoutComments(calendar);
    assert.doesNotMatch(body, /calendar-modeheader|calendar-modetitle|calendar-modesubtitle|calendar-rangesubtitle/);
    assert.doesNotMatch(report, /calendar:toolbarlabel/);
    const block = header.slice(header.indexOf('view-header-calendar'), header.indexOf('view-header-compare'));
    assert.match(block, /calendar:timezoneshort/);
});

test('both views are rendered, the typical week first, the table by date untouched in its own region', () => {
    const body = withoutComments(calendar);
    const week = body.indexOf('data-region="calendar-view-week"');
    const date = body.indexOf('data-region="calendar-view-date"');
    assert.ok(week !== -1 && date > week, 'week view first, then the date view');
    const weekblock = body.slice(week, date);
    assert.match(weekblock, /\{\{#heatmap\}\}\{\{> local_datacurso_heatmap\/hour_chart\}\}\{\{\/heatmap\}\}/);
    assert.match(weekblock, /\{\{#weekday\}\}\{\{> local_datacurso_heatmap\/hour_chart\}\}\{\{\/weekday\}\}/);
    assert.match(weekblock, /\{\{#hour\}\}\{\{> local_datacurso_heatmap\/hour_chart\}\}\{\{\/hour\}\}/);
    const dateblock = body.slice(date);
    for (const region of ['calendar-status', 'calendar-scroll', 'calendar-table', 'calendar-trend']) {
        assert.match(dateblock, new RegExp(`data-region="${region}"`), region);
    }
});

test('a chart card has a heading, a View as table button, the figures in an attribute and an accessible table', () => {
    const body = withoutComments(chart);
    assert.doesNotMatch(body, /\{\{\{/, 'no unescaped output of data');
    assert.match(body, /data-region="dchm-chart-card"/);
    assert.match(body, /aria-labelledby="\{\{id\}\}-title"/);
    assert.match(body, /data-action="chart-table"[^>]*aria-expanded="false"[^>]*aria-controls="\{\{id\}\}-table"/);
    assert.match(body, /data-label-show="\{\{showlabel\}\}"/);
    assert.match(body, /data-label-hide="\{\{hidelabel\}\}"/);
    assert.match(body, /data-region="dchm-chart"[^>]*data-config="\{\{config\}\}"/);
    assert.match(body, /data-region="dchm-chart-table"[^>]*hidden/);
    assert.match(body, /<th scope="col">/);
    assert.match(body, /<th scope="row">/);
    assert.match(body, /<caption/);
});

test('the legend line carries the continuous scale and the view switch', () => {
    assert.match(legend, /\{\{#legendgradient\}\}/);
    assert.match(legend, /data-region="legend-gradient"/);
    assert.match(legend, /\{\{legendmaxlabel\}\}/);
    const bar = report.slice(report.indexOf('data-region="sidebar-calendar-legend"'), report.indexOf('data-region="tabs"'));
    assert.match(bar, /data-region="calendar-view-toggle"[^>]*role="group"|role="group"[^>]*data-region="calendar-view-toggle"/);
    assert.match(bar, /data-view="week"[^>]*aria-pressed/);
    assert.match(bar, /data-view="date"[^>]*aria-pressed/);
    assert.match(bar, /calendar:view:week/);
    assert.match(bar, /calendar:view:date/);
    assert.match(report, /data-calendar-view="\{\{calendarview\}\}"/);
});

test('the typical week shows by default, By date hides it; without JavaScript the table by date shows', () => {
    assert.match(ruleBody('.local-datacurso-heatmap[data-calendar-view="date"] [data-region="calendar-view-week"]'), /display:\s*none/);
    assert.match(ruleBody('.local-datacurso-heatmap:not([data-calendar-view="date"]) [data-region="calendar-view-date"]'),
        /display:\s*none/);
    assert.match(ruleBody('body:not(.jsenabled) .local-datacurso-heatmap [data-region="calendar-view-week"]'), /display:\s*none/);
    assert.match(ruleBody('body:not(.jsenabled) .local-datacurso-heatmap [data-region="calendar-view-date"]'), /display:\s*block/);
});

test('the legend swatches give way to the continuous scale in the typical week, and back in By date', () => {
    assert.match(ruleBody('.local-datacurso-heatmap:not([data-calendar-view="date"]) [data-region="calendar-toolbar"] [data-region="legend-bar"]'),
        /display:\s*none/);
    assert.match(ruleBody('.local-datacurso-heatmap[data-calendar-view="date"] [data-region="legend-gradient"]'), /display:\s*none/);
});

test('the charts fit in the first screen: fixed heights and the two bar charts side by side', () => {
    const heat = ruleBody('.local-datacurso-heatmap-calendar-week .local-datacurso-heatmap-chartcard-chart');
    assert.match(heat, /height:\s*\d+px/);
    assert.match(ruleBody('.local-datacurso-heatmap-calendar-bars'), /display:\s*grid/);
    assert.match(ruleBody('.local-datacurso-heatmap-calendar-bars'), /grid-template-columns/);
    assert.match(ruleBody('.local-datacurso-heatmap-calendar-bars .local-datacurso-heatmap-chartcard-chart'), /height:\s*\d+px/);
});

test('the single-hue scale of the typical week has light and dark tokens', () => {
    for (let level = 1; level <= 6; level++) {
        assert.match(css, new RegExp(`--dchm-seq-${level}:\\s*#[0-9a-f]{6}`, 'i'), `--dchm-seq-${level}`);
    }
    assert.match(css, /\[data-bs-theme="dark"\] \.local-datacurso-heatmap\s*\{[^}]*--dchm-seq-1/);
});

test('the report page loads the charts and the view switch', () => {
    const view = read('view.php');
    assert.match(view, /js_call_amd\('local_datacurso_heatmap\/charts', 'init'\)/);
    assert.match(view, /js_call_amd\('local_datacurso_heatmap\/calendar_view', 'init'\)/);
});

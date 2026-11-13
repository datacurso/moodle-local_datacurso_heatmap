/*
 * Filters live in the LEFT column, as several separate blocks. These are plain source-text assertions (this plugin's Node
 * tests deliberately avoid a jsdom/mustache-engine dependency, see tests/js/mustache_comments_test.cjs
 * for the precedent), pinning down:
 *  - every tab's own filters form now renders from templates/sidebar.mustache, wrapped in its own
 *    `[data-region="sidebar-filters-<tabname>"]` container, one per tab;
 *  - styles.css scopes each of those four containers to its own tab via `data-active-tab`, the
 *    same technique already used for the map/calendar legend cards;
 *  - none of the four tab-panel templates (report.mustache's map panel, calendar/compare/findings.
 *    mustache) include the tabfilters partial any more -- nothing filter-related is left loose in
 *    a tab panel.
 *
 * Run: node --test public/local/datacurso_heatmap/tests/js/sidebar_filters_test.cjs
 */
'use strict';
// Cases: MDL-UNIT-023.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const templatesdir = path.join(plugin, 'templates');

const readTemplate = name => fs.readFileSync(path.join(templatesdir, name), 'utf8');
const stylescss = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');

const TABS = ['map', 'calendar', 'compare', 'findings'];

test('sidebar.mustache includes every tab\'s own filters form, one per tab', () => {
    const source = readTemplate('sidebar.mustache');
    for (const tab of TABS) {
        assert.match(
            source,
            new RegExp(`data-region="sidebar-filters-${tab}"[\\s\\S]{0,400}local_datacurso_heatmap/tabfilters`),
            `sidebar.mustache must include templates/tabfilters.mustache inside a ` +
            `[data-region="sidebar-filters-${tab}"] wrapper.`
        );
    }
});

test('sidebar.mustache reads the calendar tab\'s filters from the nested calendar.filters context', () => {
    const source = readTemplate('sidebar.mustache');
    assert.match(
        source,
        /\{\{#calendar\}\}\{\{#filters\}\}\{\{> local_datacurso_heatmap\/tabfilters\}\}\{\{\/filters\}\}\{\{\/calendar\}\}/,
        'the calendar tab\'s own filters context is nested under `calendar`, unlike the other three ' +
        'tabs (report_page.php\'s own export_calendar() docblock) -- the sidebar include must unwrap it.'
    );
});

test('filters live in the left sidebar; status and legends live in the right infobar', () => {
    const sidebar = readTemplate('sidebar.mustache');
    const infobar = readTemplate('infobar.mustache');
    const report = readTemplate('report.mustache');
    for (const tab of TABS) {
        assert.ok(sidebar.includes(`data-region="sidebar-filters-${tab}"`), `sidebar must carry the ${tab} filters.`);
    }
    for (const region of ['status-section', 'sidebar-legend', 'sidebar-calendar-legend']) {
        assert.ok(!sidebar.includes(`data-region="${region}"`), `${region} must not be in the filters sidebar.`);
        assert.ok(infobar.includes(`data-region="${region}"`), `${region} must be in the right infobar.`);
    }
    const statusidx = infobar.indexOf('data-region="status-section"');
    const legendidx = infobar.indexOf('data-region="sidebar-legend"');
    assert.ok(statusidx < legendidx, 'infobar order must be status, then legend.');
    assert.ok(!infobar.includes('data-region="analysis-section"'), 'the old AI analysis card must be gone.');
    assert.ok(!infobar.includes('analysis-form'), 'the old AI analysis form must be gone.');
    const sidebaridx = report.indexOf('local_datacurso_heatmap/sidebar');
    const mainidx = report.indexOf('data-region="main"');
    const infobaridx = report.indexOf('local_datacurso_heatmap/infobar');
    assert.ok(sidebaridx !== -1 && mainidx !== -1 && infobaridx !== -1, 'report must include sidebar, main and infobar.');
    assert.ok(sidebaridx < mainidx && mainidx < infobaridx, 'column order must be sidebar, main, infobar.');
});

for (const [file, region] of [
    ['report.mustache', 'dchm-panel-map'],
    ['calendar.mustache', 'calendar'],
    ['compare.mustache', 'compare'],
    ['findings.mustache', 'findings'],
]) {
    test(`${file}: no longer includes templates/tabfilters.mustache (moved to the sidebar)`, () => {
        const source = readTemplate(file);
        assert.ok(
            !source.includes('local_datacurso_heatmap/tabfilters'),
            `${file} must not include the tabfilters partial any more -- it belongs only in ` +
            `sidebar.mustache now (region checked for context: ${region}).`
        );
    });
}

test('styles.css scopes each of the four sidebar filter containers to its own tab via data-active-tab', () => {
    for (const tab of TABS) {
        const rule = `.local-datacurso-heatmap:not([data-active-tab="${tab}"]) [data-region="sidebar-filters-${tab}"]`;
        assert.ok(
            stylescss.includes(rule),
            `styles.css must hide [data-region="sidebar-filters-${tab}"] whenever data-active-tab ` +
            `is not "${tab}" (rule expected: ${rule}).`
        );
    }
});

test('styles.css gives the sidebar its own filter-card block styling', () => {
    assert.match(stylescss, /\.local-datacurso-heatmap-filtercard\s*\{/,
        'a shared .local-datacurso-heatmap-filtercard rule must exist for the per-concern cards.');
    assert.match(stylescss, /\.local-datacurso-heatmap-filtercard-heading\s*\{/,
        'a shared .local-datacurso-heatmap-filtercard-heading rule must exist for card headings.');
});

test('styles.css keeps the filters sidebar at ~25% (max 19rem) next to a ~25% infobar', () => {
    assert.match(stylescss, /flex:\s*0 0 25%/, 'the sidebar must be ~25% wide.');
    assert.match(stylescss, /max-width:\s*19rem/, 'the sidebar\'s own max-width must be 19rem.');
});

test('tabfilters.mustache renders each filter concern as its own separate card', () => {
    const source = readTemplate('tabfilters.mustache');
    const cards = [
        'tabfilters-summary-card',
        'period-filter-card',
        'compare-range-filter-card',
        'cohort-filter-card',
        'group-filter-card',
        'metric-filter-card',
    ];
    for (const card of cards) {
        assert.match(
            source,
            new RegExp(`data-region="${card}"[^>]*class="[^"]*local-datacurso-heatmap-filtercard\\b|` +
                `class="[^"]*local-datacurso-heatmap-filtercard\\b[^"]*"[^>]*data-region="${card}"`),
            `tabfilters.mustache must render a .local-datacurso-heatmap-filtercard for ${card}.`
        );
    }
});

test('tabfilters.mustache keeps every control inside the SAME <form> (submit/auto-submit still works)', () => {
    const source = readTemplate('tabfilters.mustache');
    const formOpen = source.indexOf('data-region="tab-filters-form"');
    const formClose = source.lastIndexOf('</form>');
    const summaryCard = source.indexOf('data-region="tabfilters-summary-card"');
    const metricCard = source.indexOf('data-region="metric-filter-card"');
    assert.ok(formOpen !== -1 && formClose !== -1 && summaryCard !== -1 && metricCard !== -1);
    assert.ok(formOpen < summaryCard && summaryCard < formClose, 'the summary card must be inside the form.');
    assert.ok(formOpen < metricCard && metricCard < formClose, 'the metric card must be inside the form.');
});

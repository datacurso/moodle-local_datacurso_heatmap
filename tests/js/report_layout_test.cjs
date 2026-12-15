/*
 * Layout of the teacher report (task 3198): a narrow side menu with the four views on the left
 * (a "View" select on narrow screens) and one content column. The content column starts with the
 * active view's header (title, downloads, Ask Jedomi, data age), then its collapsible "Filters"
 * panel, the view itself and its legend. There is no right-hand column any more.
 *
 * Plain source-text assertions, like the other template tests of this plugin (no mustache engine
 * or jsdom dependency, see tests/js/mustache_comments_test.cjs).
 *
 * Run: node --test tests/js/report_layout_test.cjs
 */
'use strict';
// Cases: MDL-UNIT-023, MDL-UNIT-014.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const templatesdir = path.join(plugin, 'templates');

const readTemplate = name => fs.readFileSync(path.join(templatesdir, name), 'utf8');
const stylescss = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
const css = stylescss.replace(/\/\*[\s\S]*?\*\//g, '');

const TABS = ['map', 'calendar', 'compare', 'findings'];
const CONTEXTS = {
    map: ['{{#mapfilters}}', '{{/mapfilters}}'],
    calendar: ['{{#calendar}}{{#filters}}', '{{/filters}}{{/calendar}}'],
    compare: ['{{#cmpfilters}}', '{{/cmpfilters}}'],
    findings: ['{{#fndfilters}}', '{{/fndfilters}}'],
};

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

test('the report has two columns, the side menu and the content, and no left or right sidebar', () => {
    const report = readTemplate('report.mustache');
    const navidx = report.indexOf('<nav class="local-datacurso-heatmap-tabnav"');
    const mainidx = report.indexOf('data-region="main"');
    assert.ok(navidx !== -1 && mainidx !== -1, 'report must include the side menu and the main column.');
    assert.ok(navidx < mainidx, 'the side menu comes before the content.');
    assert.ok(!report.includes('local_datacurso_heatmap/sidebar'), 'the filters sidebar is gone.');
    assert.ok(!report.includes('local_datacurso_heatmap/infobar'), 'the right-hand column is gone.');
    assert.ok(!fs.existsSync(path.join(templatesdir, 'sidebar.mustache')));
    assert.ok(!fs.existsSync(path.join(templatesdir, 'infobar.mustache')));
});

test('the side menu is a vertical Boost list-group tablist with the four views', () => {
    const nav = readTemplate('report.mustache');
    assert.match(nav, /<nav\b[^>]*aria-label="\{\{#str\}\}tablist:aria, local_datacurso_heatmap\{\{\/str\}\}"/);
    assert.match(nav, /role="tablist"[^>]*aria-orientation="vertical"/);
    assert.match(nav, /class="list-group list-group-flush local-datacurso-heatmap-tablist"/);
    for (const tab of TABS) {
        const button = new RegExp(`<button type="button" role="tab" id="dchm-tab-${tab}" aria-controls="dchm-panel-${tab}"` +
            `[^>]*class="list-group-item list-group-item-action[^"]*"[^>]*data-tab="${tab}"`);
        assert.match(nav, button, `menu entry for ${tab}`);
    }
    assert.equal((nav.match(/aria-selected="true"/g) || []).length, 1, 'only the map starts selected.');
    assert.match(nav, /data-region="findings-tab-count"/, 'the findings count badge stays.');
});

test('narrow screens get a labelled "View" select with the same four views', () => {
    const nav = readTemplate('report.mustache');
    assert.match(nav, /<label class="sr-only visually-hidden" for="dchm-tabselect">\{\{#str\}\}tabnav:select, local_datacurso_heatmap\{\{\/str\}\}<\/label>/);
    assert.match(nav, /<select id="dchm-tabselect" class="custom-select form-select local-datacurso-heatmap-tabselect-control"\s+data-region="tabselect">/);
    assert.match(nav, /<div class="local-datacurso-heatmap-tabselect">/, 'the wrapper is what CSS shows or hides.');
    for (const tab of TABS) {
        assert.match(nav, new RegExp(`<option value="${tab}"`), `option for ${tab}`);
    }
});

test('each view has its own collapsible filters panel with its filter form, inside the content column', () => {
    const report = readTemplate('report.mustache');
    const mainidx = report.indexOf('data-region="main"');
    const tabsidx = report.indexOf('data-region="tabs"');
    for (const tab of TABS) {
        const [open, close] = CONTEXTS[tab];
        const include = `${open}{{> local_datacurso_heatmap/filterspanel}}${close}`;
        const idx = report.indexOf(include);
        assert.ok(idx !== -1, `report must include ${include}`);
        assert.ok(idx > mainidx && idx < tabsidx, `the ${tab} filters panel sits in the content column, above the view.`);
    }
    const panel = readTemplate('filterspanel.mustache');
    assert.match(panel, /^<div class="[^"]*" data-region="filters-panel-\{\{tabname\}\}">/m);
    assert.match(panel, /<details class="[^"]*local-datacurso-heatmap-filterspanel[^"]*"\{\{#openfilters\}\} open\{\{\/openfilters\}\}>/);
    assert.match(panel, /<summary[^>]*>[\s\S]*\{\{#str\}\}filters:toggle, local_datacurso_heatmap\{\{\/str\}\}[\s\S]*\{\{summarytext\}\}[\s\S]*<\/summary>/);
    assert.ok(panel.indexOf('</summary>') < panel.indexOf('{{> local_datacurso_heatmap/tabfilters}}'),
        'the filter form goes in the body of the panel.');
});

test('each view has its own header with its visible title, downloads and Ask Jedomi', () => {
    const report = readTemplate('report.mustache');
    const header = readTemplate('viewheader.mustache');
    assert.ok(report.indexOf('{{> local_datacurso_heatmap/viewheader}}') < report.indexOf('{{> local_datacurso_heatmap/filterspanel}}'),
        'the header comes before the filters.');
    for (const tab of TABS) {
        const [open, close] = CONTEXTS[tab];
        const start = header.indexOf(`data-region="view-header-${tab}"`);
        assert.notEqual(start, -1, `header for ${tab}`);
        const block = header.slice(start, header.indexOf('</div>', header.indexOf('local_datacurso_heatmap/askjedomi', start)));
        assert.match(block, new RegExp(`<h3[^>]*>\\{\\{#str\\}\\}tab:${tab}, local_datacurso_heatmap\\{\\{/str\\}\\}</h3>`));
        assert.ok(block.includes(open) && block.includes(close), `the ${tab} header reads its own context.`);
        assert.match(block, /local_datacurso_heatmap\/exportcard/);
        assert.match(block, /\{\{> local_datacurso_heatmap\/askjedomi\}\}/);
    }
    // Task 3636: the data age is in the title row, rendered once by the headers (statusline.mustache).
    const status = readTemplate('statusline.mustache');
    assert.equal((status.match(/data-region="freshness"/g) || []).length, 1, 'one data age line for every view.');
    assert.match(status, /data-region="refresh-button"/);
    assert.match(header, /\{\{> local_datacurso_heatmap\/statusline\}\}/);
});

test('the course story is no longer injected by the map header: every download menu has it', () => {
    const header = readTemplate('viewheader.mustache');
    assert.doesNotMatch(header, /storybuttons/);
    assert.match(readTemplate('exportcard.mustache'), /\{\{> local_datacurso_heatmap\/storybuttons\}\}/);
});

test('the download menu headers wrap and never push the page sideways at 390 px', () => {
    const rule = css.match(/\.local-datacurso-heatmap-exportcard \.dropdown-header\s*\{([^}]*)\}/);
    assert.ok(rule, 'a rule for the menu group headers');
    assert.match(rule[1], /white-space:\s*normal/);
    assert.match(rule[1], /max-width:\s*calc\(100vw - 2rem\)/);
    assert.doesNotMatch(css, /local-datacurso-heatmap-(exportgroups|exportlabel|storybuttons)/, 'no CSS for the old button groups.');
});

test('the legends sit above the views, under the filters, so a long map never hides them', () => {
    const report = readTemplate('report.mustache');
    const filters = report.indexOf('{{#fndfilters}}{{> local_datacurso_heatmap/filterspanel}}{{/fndfilters}}');
    const tabsopen = report.indexOf('<div data-region="tabs">');
    const maplegend = report.indexOf('data-region="sidebar-legend"');
    const callegend = report.indexOf('data-region="sidebar-calendar-legend"');
    const detail = report.indexOf('{{> local_datacurso_heatmap/detail_panel}}');
    assert.ok(filters !== -1 && maplegend > filters, 'the map legend comes after the filters panels.');
    assert.ok(callegend > maplegend, 'the calendar legend comes after the map legend.');
    assert.ok(tabsopen > callegend, 'both legends come before the views.');
    assert.ok(detail > tabsopen, 'the detail panel stays at the end of the content column.');
});

test('styles.css: a 12rem side menu, no 25% side columns and no tabs wrapping to two rows', () => {
    assert.doesNotMatch(css, /flex:\s*0 0 25%/);
    assert.doesNotMatch(css, /\.local-datacurso-heatmap-(infobar|sidebar)\b/);
    assert.match(ruleBody('.local-datacurso-heatmap-tabnav'), /flex:\s*0 0 12rem/);
    assert.doesNotMatch(css, /\.local-datacurso-heatmap-tablist\s*\{[^}]*flex-wrap:\s*wrap/);
});

test('styles.css: the menu shows from 992px, the select below it, never both', () => {
    const narrow = css.indexOf('@media (max-width: 991.98px)');
    assert.notEqual(narrow, -1);
    const narrowblock = css.slice(narrow, css.indexOf('}\n}', narrow));
    assert.match(narrowblock, /\.local-datacurso-heatmap-tablist\s*\{\s*display:\s*none/);
    assert.match(ruleBody('.local-datacurso-heatmap-tabselect'), /display:\s*none/);
    assert.match(css, /@media \(max-width: 991\.98px\)[\s\S]*\.jsenabled \.local-datacurso-heatmap-tabselect\s*\{\s*display:\s*block/);
});

test('styles.css shows only the active view\'s header and filters panel', () => {
    for (const tab of TABS) {
        for (const region of [`view-header-${tab}`, `filters-panel-${tab}`]) {
            const rule = `.local-datacurso-heatmap:not([data-active-tab="${tab}"]) [data-region="${region}"]`;
            assert.ok(stylescss.includes(rule), `expected ${rule}`);
        }
    }
});

test('tabfilters.mustache keeps its filter groups and every control inside the SAME <form>', () => {
    const source = readTemplate('tabfilters.mustache');
    const formOpen = source.indexOf('data-region="tab-filters-form"');
    const formClose = source.lastIndexOf('</form>');
    for (const region of ['period-filter-card', 'compare-range-filter-card',
        'cohort-filter-card', 'group-filter-card', 'metric-filter-card']) {
        const idx = source.indexOf(`data-region="${region}"`);
        assert.ok(formOpen < idx && idx < formClose, `${region} must be inside the form.`);
    }
    assert.match(source, /class="local-datacurso-heatmap-filterrow"/, 'the controls sit in one row (task 3220).');
    assert.doesNotMatch(source, /tabfilters-grid/, 'no grid of cards of different heights.');
});

test('the "Comparing X with Y" sentence stays visible below the folded panel of the before / after view', () => {
    const panel = readTemplate('filterspanel.mustache');
    const start = panel.indexOf('{{#comparesummarytext}}');
    assert.ok(start > panel.indexOf('</details>'), 'outside the <details>, so a closed panel does not hide it.');
    assert.match(panel.slice(start), /data-region="compare-summary">\{\{comparesummarytext\}\}</);
    assert.ok(!readTemplate('tabfilters.mustache').includes('{{comparesummarytext}}'), 'not repeated inside the form.');
});

test('the active menu item shows a visible keyboard focus over its theme colour', () => {
    const rule = css.match(/\.local-datacurso-heatmap-tab\.active:focus-visible\s*\{([^}]*)\}/);
    assert.ok(rule, 'a focus rule for the active item');
    assert.match(rule[1], /outline:\s*2px solid #fff/);
    assert.match(rule[1], /outline-offset:\s*-4px/);
});

test('Ask Jedomi stays level with the downloads when a note appears under them', () => {
    const rule = css.match(/\.local-datacurso-heatmap-viewheader-actions\s*\{([^}]*)\}/);
    assert.ok(rule);
    assert.match(rule[1], /align-items:\s*flex-start/);
});

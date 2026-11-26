/* Structural tests for the "Descargar" export buttons. Their markup lives in
   templates/exportcard.mustache, ONE partial reused once per tab (map/calendar/compare/findings)
   from templates/viewheader.mustache, next to the title of the view (task 3198: there is no
   right-hand column any more). templates/tabfilters.mustache keeps only the two hidden fields (`tab`, `cmpsort`) a button's own `form="..."`
   attribute cannot carry along. This plugin's Node toolchain has no Mustache engine or PHP
   interpreter available (see lang_parity_test.cjs's own docblock), so these are plain source-text
   assertions, the same way tests/js/mustache_comments_test.cjs inspects raw template text. */
'use strict';
// Cases: MDL-UNIT-035.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const readTemplate = name => fs.readFileSync(path.join(plugin, 'templates', name), 'utf8');

const tabfilters = readTemplate('tabfilters.mustache');
const exportcard = readTemplate('exportcard.mustache');
const viewheader = readTemplate('viewheader.mustache');

const TABS = ['map', 'calendar', 'compare', 'findings'];

test('tabfilters.mustache does not define the export card -- it lives in the view header', () => {
    assert.equal(tabfilters.indexOf('data-region="export-card"'), -1,
        'templates/tabfilters.mustache must not define [data-region="export-card"] any more.');
    assert.ok(!tabfilters.includes('local_datacurso_heatmap/exportcard'),
        'tabfilters.mustache must not include the exportcard partial -- only viewheader.mustache does.');
});

test('tabfilters.mustache still carries the hidden tab input inside the shared <form>', () => {
    const formOpen = tabfilters.indexOf('data-region="tab-filters-form"');
    const formClose = tabfilters.lastIndexOf('</form>');
    const hiddentab = tabfilters.indexOf('<input type="hidden" name="tab" value="{{tabname}}">');
    assert.notEqual(hiddentab, -1, 'the hidden "tab" input must still exist in tabfilters.mustache.');
    assert.ok(formOpen < hiddentab && hiddentab < formClose, 'it must stay INSIDE the form.');
});

test('the hidden cmpsort input only renders on the compare tab (hascomparerange), still inside the form', () => {
    const hiddentab = tabfilters.indexOf('<input type="hidden" name="tab" value="{{tabname}}">');
    const guardstart = tabfilters.indexOf('{{#hascomparerange}}', hiddentab);
    const guardend = tabfilters.indexOf('{{/hascomparerange}}', hiddentab);
    assert.notEqual(guardstart, -1);
    assert.notEqual(guardend, -1);
    const guarded = tabfilters.slice(guardstart, guardend);
    assert.match(guarded, /name="cmpsort"/);
    assert.match(guarded, /data-region="cmpsort-hidden"/);
    const formClose = tabfilters.lastIndexOf('</form>');
    assert.ok(guardend < formClose, 'the cmpsort hidden input must stay inside the form.');
});

test('a no-group-access notice shows below the folded filters panel, always visible, using groupnoaccess', () => {
    const panel = readTemplate('filterspanel.mustache');
    const start = panel.indexOf('{{#noaccess}}');
    const end = panel.indexOf('{{/noaccess}}');
    assert.notEqual(start, -1);
    assert.ok(start > panel.indexOf('</details>'), 'outside the <details>, so a closed panel does not hide it.');
    assert.match(panel.slice(start, end), /\{\{#str\}\}groupnoaccess, local_datacurso_heatmap\{\{\/str\}\}/);
    assert.ok(!tabfilters.includes('groupnoaccess'), 'not repeated inside the form.');
});

test('the docblock example context still documents exporturl/exportdisabled/cmpsort/noaccess', () => {
    const docblockend = tabfilters.indexOf('}}\n<form');
    const docblock = tabfilters.slice(0, docblockend);
    assert.match(docblock, /"exporturl":/);
    assert.match(docblock, /"exportdisabled":/);
    assert.match(docblock, /"cmpsort":/);
    assert.match(docblock, /"noaccess":/);
});

test('templates/exportcard.mustache defines the export card', () => {
    assert.notEqual(exportcard.indexOf('data-region="export-card"'), -1);
});

test('the tab items carry form="{{formid}}" plus formaction/formmethod=post, never the form\'s own action', () => {
    // POST keeps the export URL's own query (courseid, tab, sesskey); a GET submission would drop it.
    // The form attribute is guarded so a standalone example without a form stays valid HTML.
    const itempattern = new RegExp('<button type="submit" name="format" value="(xlsx|pdf)" ' +
        '\\{\\{#formid\\}\\}form="\\{\\{formid\\}\\}"\\{\\{/formid\\}\\} formaction="\\{\\{exporturl\\}\\}" formmethod="post"', 'g');
    const matches = [...exportcard.matchAll(itempattern)].map(match => match[1]);
    assert.deepEqual(matches, ['pdf', 'xlsx'], 'PDF first, then Excel.');
});

test('both tab items are disabled server-side while exportdisabled', () => {
    const disabledcount = (exportcard.match(/\{\{#exportdisabled\}\}disabled\{\{\/exportdisabled\}\}/g) || []).length;
    assert.equal(disabledcount, 2, 'each tab item needs its own {{#exportdisabled}}disabled{{/exportdisabled}}.');
});

test('the tab items use Font Awesome file icons, aria-hidden, with an aria-label naming the tab', () => {
    assert.match(exportcard, /<i class="fa fa-file-excel fa-fw" aria-hidden="true"><\/i>/);
    assert.match(exportcard, /<i class="fa fa-file-pdf fa-fw" aria-hidden="true"><\/i>/);
    assert.match(exportcard, /aria-label="\{\{#str\}\}export:tabxlsxlabel, local_datacurso_heatmap, \{\{tablabel\}\}\{\{\/str\}\}"/);
    assert.match(exportcard, /aria-label="\{\{#str\}\}export:tabpdflabel, local_datacurso_heatmap, \{\{tablabel\}\}\{\{\/str\}\}"/);
    assert.doesNotMatch(exportcard, /export:(pdf|xlsx)label/, 'the generic labels are gone.');
});

test('the export card heading and button labels use export:* language strings, never hardcoded text', () => {
    assert.match(exportcard, /\{\{#str\}\}export:heading, local_datacurso_heatmap\{\{\/str\}\}/);
    assert.match(exportcard, /\{\{#str\}\}export:xlsx, local_datacurso_heatmap\{\{\/str\}\}/);
    assert.match(exportcard, /\{\{#str\}\}export:pdf, local_datacurso_heatmap\{\{\/str\}\}/);
});

test('a hidden warning line for the dirty-date JS guard exists, starting hidden', () => {
    assert.match(exportcard, /data-region="export-unapplied-warning"[^>]*\bhidden\b/);
    assert.match(exportcard, /\{\{#str\}\}export:unapplied, local_datacurso_heatmap\{\{\/str\}\}/);
});

test('the pending note only renders while exportdisabled, using export:pendingnote', () => {
    const noteindex = exportcard.indexOf('export-pending-note');
    assert.notEqual(noteindex, -1, 'expected [data-region="export-pending-note"] in the export card.');
    const guardstart = exportcard.lastIndexOf('{{#exportdisabled}}', noteindex);
    const guardend = exportcard.indexOf('{{/exportdisabled}}', noteindex);
    assert.notEqual(guardstart, -1);
    assert.notEqual(guardend, -1);
    const guarded = exportcard.slice(guardstart, guardend);
    assert.match(guarded, /export-pending-note/);
    assert.match(guarded, /\{\{#str\}\}export:pendingnote, local_datacurso_heatmap\{\{\/str\}\}/);
});

test('one "Download" dropdown toggle per card, valid on Bootstrap 4 and 5', () => {
    const toggles = exportcard.match(/<button[^>]*dropdown-toggle[^>]*>/g) || [];
    assert.equal(toggles.length, 1);
    const toggle = toggles[0];
    assert.match(toggle, /type="button"/);
    assert.match(toggle, /class="btn btn-outline-secondary btn-sm dropdown-toggle"/);
    assert.match(toggle, /id="dchm-download-\{\{tabname\}\}"/);
    assert.match(toggle, /data-toggle="dropdown"/);
    assert.match(toggle, /data-bs-toggle="dropdown"/);
    assert.match(toggle, /aria-haspopup="true"/);
    assert.match(toggle, /aria-expanded="false"/);
    assert.doesNotMatch(toggle, /disabled/, 'the menu always opens; its items carry the disabled state.');
    assert.match(exportcard, /<i class="fa fa-download" aria-hidden="true"><\/i> \{\{#str\}\}export:heading, local_datacurso_heatmap\{\{\/str\}\}/);
    assert.match(exportcard,
        /<div class="dropdown-menu dropdown-menu-right dropdown-menu-end[^"]*" aria-labelledby="dchm-download-\{\{tabname\}\}">/);
    assert.match(exportcard, /<div class="dropdown local-datacurso-heatmap-exportcard" data-region="export-card">/);
});

test('the menu has two groups: the tab, by name, and the course story', () => {
    assert.match(exportcard,
        /<h6 class="dropdown-header[^"]*" id="dchm-download-\{\{tabname\}\}-tab">\{\{#str\}\}export:group:tab, local_datacurso_heatmap, \{\{tablabel\}\}\{\{\/str\}\}<\/h6>/);
    assert.match(exportcard, /role="group" aria-labelledby="dchm-download-\{\{tabname\}\}-tab"/);
    assert.match(exportcard, /\{\{> local_datacurso_heatmap\/storybuttons\}\}/);
    assert.ok(exportcard.indexOf('{{> local_datacurso_heatmap/storybuttons}}') > exportcard.indexOf('export:group:tab'),
        'the story group comes after the tab group.');
    assert.ok(exportcard.indexOf('{{> local_datacurso_heatmap/storybuttons}}') < exportcard.indexOf('export-unapplied-warning'),
        'inside the menu, above the warning line.');
});

test('every menu item is a submit dropdown-item that keeps the unapplied-dates guard hook', () => {
    const items = exportcard.match(/<button type="submit"[\s\S]*?<\/button>/g) || [];
    assert.equal(items.length, 2);
    items.forEach(item => {
        assert.match(item, /class="dropdown-item"/);
        assert.match(item, /data-region="export-button"/);
    });
    assert.doesNotMatch(exportcard, /btn-group|\$storybuttons/, 'no button groups and no story block any more.');
    const markup = exportcard.slice(exportcard.indexOf('}}\n<div'));
    const card = markup.indexOf('data-region="export-card"');
    assert.ok(card !== -1 && card < markup.indexOf('data-region="export-button"') &&
        card < markup.indexOf('data-region="export-unapplied-warning"'),
        'the items and the warning share the card that amd/src/filters.js finds with closest().');
});

test('viewheader.mustache includes the exportcard partial once per tab, each in its own view header', () => {
    for (const tab of TABS) {
        assert.match(
            viewheader,
            new RegExp(`data-region="view-header-${tab}"[\\s\\S]{0,600}local_datacurso_heatmap/exportcard`),
            `viewheader.mustache must include templates/exportcard.mustache inside [data-region="view-header-${tab}"].`
        );
    }
});

test('viewheader.mustache reads the calendar tab\'s export card from the nested calendar.filters context', () => {
    assert.match(
        viewheader,
        new RegExp('\\{\\{#calendar\\}\\}\\{\\{#filters\\}\\}[\\s\\S]{0,400}\\{\\{> local_datacurso_heatmap/exportcard\\}\\}' +
            '[\\s\\S]{0,400}\\{\\{/filters\\}\\}\\{\\{/calendar\\}\\}')
    );
});

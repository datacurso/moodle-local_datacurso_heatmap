/* Structural tests for the "Descargar" export card (the download options live in the right-hand column below the refresh control).
   The card's own markup now lives in templates/exportcard.mustache, ONE partial reused once per tab
   (map/calendar/compare/findings) from templates/infobar.mustache, in the right column, directly
   below the status card ("Actualizar ahora") and above the legend. templates/tabfilters.mustache
   (left column) keeps only the two hidden fields (`tab`, `cmpsort`) a button's own `form="..."`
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
const infobar = readTemplate('infobar.mustache');
const stylescss = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');

const TABS = ['map', 'calendar', 'compare', 'findings'];

test('tabfilters.mustache no longer defines the export card -- it moved to the infobar', () => {
    assert.equal(tabfilters.indexOf('data-region="export-card"'), -1,
        'templates/tabfilters.mustache must not define [data-region="export-card"] any more.');
    assert.ok(!tabfilters.includes('local_datacurso_heatmap/exportcard'),
        'tabfilters.mustache must not include the exportcard partial -- only infobar.mustache does.');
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

test('a no-group-access notice still renders inside the tabfilters form, using groupnoaccess', () => {
    const noaccessblockstart = tabfilters.indexOf('{{#noaccess}}');
    const noaccessend = tabfilters.indexOf('{{/noaccess}}');
    const formClose = tabfilters.lastIndexOf('</form>');
    assert.notEqual(noaccessblockstart, -1);
    assert.notEqual(noaccessend, -1);
    assert.ok(noaccessblockstart < formClose, 'the noaccess notice must stay inside the shared <form>.');
    const guarded = tabfilters.slice(noaccessblockstart, noaccessend);
    assert.match(guarded, /\{\{#str\}\}groupnoaccess, local_datacurso_heatmap\{\{\/str\}\}/);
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

test('both export buttons carry form="{{formid}}" plus formaction/formmethod=post, never the form\'s own action', () => {
    // POST keeps the export URL's own query (courseid, tab, sesskey); a GET submission would drop it.
    // The form attribute is guarded so a standalone example without a form stays valid HTML.
    const buttonpattern = new RegExp('<button type="submit" name="format" value="(xlsx|pdf)" ' +
        '\\{\\{#formid\\}\\}form="\\{\\{formid\\}\\}"\\{\\{/formid\\}\\} formaction="\\{\\{exporturl\\}\\}" formmethod="post"', 'g');
    const matches = [...exportcard.matchAll(buttonpattern)].map(match => match[1]);
    assert.deepEqual(matches.sort(), ['pdf', 'xlsx']);
});

test('both export buttons are disabled server-side while exportdisabled', () => {
    const disabledcount = (exportcard.match(/\{\{#exportdisabled\}\}disabled\{\{\/exportdisabled\}\}/g) || []).length;
    assert.equal(disabledcount, 2, 'each export button needs its own {{#exportdisabled}}disabled{{/exportdisabled}}.');
});

test('the export buttons use Font Awesome file icons, aria-hidden, with an accessible aria-label on the button', () => {
    assert.match(exportcard, /<i class="fa fa-file-excel" aria-hidden="true"><\/i>/);
    assert.match(exportcard, /<i class="fa fa-file-pdf" aria-hidden="true"><\/i>/);
    assert.match(exportcard, /aria-label="\{\{#str\}\}export:xlsxlabel, local_datacurso_heatmap\{\{\/str\}\}"/);
    assert.match(exportcard, /aria-label="\{\{#str\}\}export:pdflabel, local_datacurso_heatmap\{\{\/str\}\}"/);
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

test('infobar.mustache includes the exportcard partial once per tab, each in its own scoped wrapper', () => {
    for (const tab of TABS) {
        assert.match(
            infobar,
            new RegExp(`data-region="infobar-download-${tab}"[\\s\\S]{0,200}local_datacurso_heatmap/exportcard`),
            `infobar.mustache must include templates/exportcard.mustache inside a ` +
            `[data-region="infobar-download-${tab}"] wrapper.`
        );
    }
});

test('infobar.mustache reads the calendar tab\'s export card from the nested calendar.filters context', () => {
    assert.match(
        infobar,
        new RegExp('\\{\\{#calendar\\}\\}\\{\\{#filters\\}\\}\\{\\{> local_datacurso_heatmap/exportcard\\}\\}\\{\\{/filters\\}\\}\\{\\{/calendar\\}\\}')
    );
});

test('infobar.mustache puts the Ask Jedomi card of each tab at the end of the column, below the legends', () => {
    const contexts = {
        map: ['\\{\\{#mapfilters\\}\\}', '\\{\\{/mapfilters\\}\\}'],
        calendar: ['\\{\\{#calendar\\}\\}\\{\\{#filters\\}\\}', '\\{\\{/filters\\}\\}\\{\\{/calendar\\}\\}'],
        compare: ['\\{\\{#cmpfilters\\}\\}', '\\{\\{/cmpfilters\\}\\}'],
        findings: ['\\{\\{#fndfilters\\}\\}', '\\{\\{/fndfilters\\}\\}'],
    };
    const legendidx = infobar.lastIndexOf('data-region="sidebar-calendar-legend"');
    for (const tab of TABS) {
        const [open, close] = contexts[tab];
        const match = new RegExp(open + '\\{\\{> local_datacurso_heatmap/askjedomi\\}\\}' + close).exec(infobar);
        assert.ok(match, `infobar.mustache must include templates/askjedomi.mustache on its own for the ${tab} tab.`);
        assert.ok(match.index > legendidx, `The Ask Jedomi card of the ${tab} tab must come after the legends.`);
    }
    assert.doesNotMatch(infobar, /exportcard\}\}\{\{> local_datacurso_heatmap\/askjedomi/);
});

test('the download card sits below the status card and above the legend in infobar.mustache', () => {
    const statusidx = infobar.indexOf('data-region="status-section"');
    const downloadidx = infobar.indexOf('data-region="infobar-download-map"');
    const legendidx = infobar.indexOf('data-region="sidebar-legend"');
    assert.ok(statusidx !== -1 && downloadidx !== -1 && legendidx !== -1);
    assert.ok(statusidx < downloadidx && downloadidx < legendidx,
        'infobar order must be status, then download, then legend.');
});

test('styles.css scopes each of the four infobar download cards to its own tab via data-active-tab', () => {
    for (const tab of TABS) {
        const rule = `.local-datacurso-heatmap:not([data-active-tab="${tab}"]) [data-region="infobar-download-${tab}"]`;
        assert.ok(
            stylescss.includes(rule),
            `styles.css must hide [data-region="infobar-download-${tab}"] whenever data-active-tab ` +
            `is not "${tab}" (rule expected: ${rule}).`
        );
    }
});

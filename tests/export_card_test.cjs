/* Structural tests for the "Descargar" export card in templates/tabfilters.mustache (report-export
   change). This ONE partial is reused for all four tabs (map/calendar/compare/findings -- see its
   own docblock), so there is no per-tab markup to test separately: these assertions run against
   the shared source once, the same way tests/mustache_comments_test.cjs inspects raw template text
   (this plugin's Node toolchain has no Mustache engine or PHP interpreter available, per
   lang_parity_test.cjs's own docblock). */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(plugin, 'templates/tabfilters.mustache'), 'utf8');

const noscriptclose = source.indexOf('</noscript>');
const formclose = source.lastIndexOf('</form>');
const exportcardstart = source.indexOf('data-region="export-card"');
const noaccessblockstart = source.indexOf('{{#noaccess}}');

test('a </noscript> block exists before the closing </form>', () => {
    assert.notEqual(noscriptclose, -1);
    assert.notEqual(formclose, -1);
    assert.ok(noscriptclose < formclose);
});

test('the "Descargar" export card is present, placed after </noscript> and before </form>', () => {
    assert.notEqual(exportcardstart, -1, 'templates/tabfilters.mustache must define [data-region="export-card"]');
    assert.ok(exportcardstart > noscriptclose,
        'the export card must render AFTER <noscript> so its own buttons stay reachable without JS.');
    assert.ok(exportcardstart < formclose, 'the export card must stay INSIDE the shared <form> (it uses formaction).');
});

test('the export card carries a hidden "tab" input naming this partial\'s own tabname', () => {
    const cardsection = source.slice(exportcardstart, source.indexOf('{{#noaccess}}', exportcardstart) - 1);
    assert.match(cardsection, /<input type="hidden" name="tab" value="\{\{tabname\}\}">/);
});

test('the hidden cmpsort input only renders on the compare tab (hascomparerange), scoped to cmpsort-hidden', () => {
    const cardsection = source.slice(exportcardstart, noaccessblockstart);
    const guardstart = cardsection.indexOf('{{#hascomparerange}}');
    const guardend = cardsection.indexOf('{{/hascomparerange}}');
    assert.notEqual(guardstart, -1);
    assert.notEqual(guardend, -1);
    const guarded = cardsection.slice(guardstart, guardend);
    assert.match(guarded, /name="cmpsort"/);
    assert.match(guarded, /data-region="cmpsort-hidden"/);
});

test('both export buttons submit to {{exporturl}} via formaction/formmethod=get, never the form\'s own action', () => {
    const cardsection = source.slice(exportcardstart, noaccessblockstart);
    const buttonpattern = /<button type="submit" name="format" value="(xlsx|pdf)" formaction="\{\{exporturl\}\}" formmethod="get"/g;
    const matches = [...cardsection.matchAll(buttonpattern)].map(match => match[1]);
    assert.deepEqual(matches.sort(), ['pdf', 'xlsx']);
});

test('both export buttons are disabled server-side while exportdisabled', () => {
    const cardsection = source.slice(exportcardstart, noaccessblockstart);
    const disabledcount = (cardsection.match(/\{\{#exportdisabled\}\}disabled\{\{\/exportdisabled\}\}/g) || []).length;
    assert.equal(disabledcount, 2, 'each export button needs its own {{#exportdisabled}}disabled{{/exportdisabled}}.');
});

test('the export buttons use Font Awesome file icons, aria-hidden, with an accessible aria-label on the button', () => {
    const cardsection = source.slice(exportcardstart, noaccessblockstart);
    assert.match(cardsection, /<i class="fa fa-file-excel" aria-hidden="true"><\/i>/);
    assert.match(cardsection, /<i class="fa fa-file-pdf" aria-hidden="true"><\/i>/);
    assert.match(cardsection, /aria-label="\{\{#str\}\}export:xlsxlabel, local_datacurso_heatmap\{\{\/str\}\}"/);
    assert.match(cardsection, /aria-label="\{\{#str\}\}export:pdflabel, local_datacurso_heatmap\{\{\/str\}\}"/);
});

test('the export card heading and button labels use export:* language strings, never hardcoded text', () => {
    const cardsection = source.slice(exportcardstart, noaccessblockstart);
    assert.match(cardsection, /\{\{#str\}\}export:heading, local_datacurso_heatmap\{\{\/str\}\}/);
    assert.match(cardsection, /\{\{#str\}\}export:xlsx, local_datacurso_heatmap\{\{\/str\}\}/);
    assert.match(cardsection, /\{\{#str\}\}export:pdf, local_datacurso_heatmap\{\{\/str\}\}/);
});

test('a hidden warning line for the dirty-date JS guard exists, starting hidden', () => {
    const cardsection = source.slice(exportcardstart, noaccessblockstart);
    assert.match(cardsection, /data-region="export-unapplied-warning"[^>]*\bhidden\b/);
    assert.match(cardsection, /\{\{#str\}\}export:unapplied, local_datacurso_heatmap\{\{\/str\}\}/);
});

test('the pending note only renders while exportdisabled, using export:pendingnote', () => {
    const cardsection = source.slice(exportcardstart, noaccessblockstart);
    const noteindex = cardsection.indexOf('export-pending-note');
    assert.notEqual(noteindex, -1, 'expected [data-region="export-pending-note"] in the export card.');

    const guardstart = cardsection.lastIndexOf('{{#exportdisabled}}', noteindex);
    const guardend = cardsection.indexOf('{{/exportdisabled}}', noteindex);
    assert.notEqual(guardstart, -1);
    assert.notEqual(guardend, -1);
    const guarded = cardsection.slice(guardstart, guardend);
    assert.match(guarded, /export-pending-note/);
    assert.match(guarded, /\{\{#str\}\}export:pendingnote, local_datacurso_heatmap\{\{\/str\}\}/);
});

test('a no-group-access notice renders after the export card, guarded by {{#noaccess}}, using groupnoaccess', () => {
    assert.notEqual(noaccessblockstart, -1);
    assert.ok(noaccessblockstart > exportcardstart, 'the noaccess notice must come after the export card.');
    assert.ok(noaccessblockstart < formclose, 'the noaccess notice must stay inside the shared <form>.');
    const noaccessend = source.indexOf('{{/noaccess}}');
    assert.notEqual(noaccessend, -1);
    const guarded = source.slice(noaccessblockstart, noaccessend);
    assert.match(guarded, /\{\{#str\}\}groupnoaccess, local_datacurso_heatmap\{\{\/str\}\}/);
});

test('the docblock example context documents exporturl/exportdisabled/cmpsort/noaccess', () => {
    const docblockend = source.indexOf('}}\n<form');
    const docblock = source.slice(0, docblockend);
    assert.match(docblock, /"exporturl":/);
    assert.match(docblock, /"exportdisabled":/);
    assert.match(docblock, /"cmpsort":/);
    assert.match(docblock, /"noaccess":/);
});

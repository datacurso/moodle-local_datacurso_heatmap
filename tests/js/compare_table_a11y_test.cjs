/* Accessibility of the before/after compare table (task 3510): a screen reader must keep the
   table semantics, so every figure is announced with its activity, its column and its period. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const template = fs.readFileSync(path.join(plugin, 'templates/compare.mustache'), 'utf8');
const source = fs.readFileSync(path.join(plugin, 'amd/src/compare.js'), 'utf8');
const table = template.match(/<table[\s\S]*?<\/table>/)[0];
const head = table.match(/<thead[^>]*>[\s\S]*?<\/thead>/)[0];
const body = table.match(/<tbody[^>]*>[\s\S]*?<\/tbody>/)[0];

const stringsof = lang => {
    const file = fs.readFileSync(path.join(plugin, `lang/${lang}/local_datacurso_heatmap.php`), 'utf8');
    const match = file.match(/\$string\['compare:srpair'\] = '([^']*)';/);
    return match ? match[1] : null;
};

test('3510: no row, row header or column header is turned into a button role', () => {
    assert.doesNotMatch(table, /<tr[^>]*role="button"/, 'a row with role=button stops being a table row');
    assert.doesNotMatch(table, /<th[^>]*role="button"/, 'a header with role=button stops being a header');
    assert.doesNotMatch(table, /<tr[^>]*tabindex=/, 'rows are not focus stops; the activity button is');
});

test('3510: the sort header stays a column header and sorts through a real button inside it', () => {
    const sortcol = head.match(/<th[^>]*data-region="compare-sort-column"[^>]*>([\s\S]*?)<\/th>/);
    assert.ok(sortcol, 'the sortable column header is marked');
    assert.match(sortcol[0], /<th scope="col"[^>]*aria-sort="\{\{compare\.sortdirection\}\}"/);
    assert.match(sortcol[1], /<button type="button"[^>]*data-region="compare-sort-header"/);
});

test('3510: the activity name is the row header and holds the button that opens the detail panel', () => {
    assert.match(body, /<th scope="row"[^>]*role="rowheader"[^>]*>\s*<button type="button"[^>]*data-action="compare-open-activity"[^>]*>\{\{name\}\}<\/button>/);
});

test('3510: every before/after pair is read with its two periods, the pair is written in words', () => {
    for (const column of ['views', 'seconds']) {
        const cell = body.match(new RegExp(`<td[^>]*compare:column:${column}[^>]*>([\\s\\S]*?)</td>`))[1];
        assert.match(cell, /<span class="sr-only visually-hidden">\{\{#str\}\}compare:srpair, local_datacurso_heatmap,/);
        assert.match(cell, /<span aria-hidden="true">\{\{#str\}\}export:story:fromto[\s\S]*<\/span>/);
        assert.doesNotMatch(cell, /&rarr;/);
    }
    assert.match(stringsof('en'), /\{\$a->before\}[\s\S]*\{\$a->after\}/);
    assert.match(stringsof('es'), /\{\$a->before\}[\s\S]*\{\$a->after\}/);
});

test('3510: explicit table roles survive the stacked layout on narrow screens', () => {
    assert.match(table, /^<table[^>]*role="table"/);
    assert.match(head, /<tr role="row">/);
    assert.equal((head.match(/<th scope="col" role="columnheader"/g) || []).length, 7);
    assert.match(body, /<tr role="row" data-region="compare-row"/);
    assert.equal((body.match(/<td role="cell"/g) || []).length, 6);
    assert.equal((table.match(/role="rowgroup"/g) || []).length, 2);
});

test('3510: the script no longer handles Enter or Space itself, native buttons do it', () => {
    assert.doesNotMatch(source, /addEventListener\('keydown'/);
    assert.match(source, /compare-sort-column/);
});

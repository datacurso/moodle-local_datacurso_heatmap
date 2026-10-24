/* Student-consent change (task 2.7): templates/tabfilters.mustache renders the teacher-facing
   `privacynote` context key right after the "Mostrando" summary text, inside the SAME summary
   card -- for all four tabs (map/calendar/compare/findings all reuse this ONE partial). Static
   source assertions only (this plugin's Node toolchain has no Mustache renderer available), same
   technique as tabs_test.cjs/filters_test.cjs. */
'use strict';
// Cases: MDL-INT-050.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'templates/tabfilters.mustache'), 'utf8');

test('tabfilters.mustache renders {{#privacynote}} inside the summary card', () => {
    const cardstart = source.indexOf('data-region="tabfilters-summary-card"');
    assert.ok(cardstart !== -1, 'the "Mostrando" summary card region must exist');
    // The next card's own data-region marks where the summary card has closed (the summary card's
    // own closing </div> is not the FIRST </div> found after cardstart, since it nests another
    // <div> of its own around the text+reset row).
    const cardend = source.indexOf('data-region="period-filter-card"', cardstart);
    assert.ok(cardend !== -1, 'the next ("Periodo") card must exist right after the summary card');

    const noteopen = source.indexOf('{{#privacynote}}');
    const noteclose = source.indexOf('{{/privacynote}}');
    assert.ok(noteopen !== -1 && noteclose !== -1, 'a {{#privacynote}}...{{/privacynote}} block must exist');
    assert.ok(noteopen > cardstart && noteclose < cardend,
        'the privacynote block must live INSIDE the summary card, not some other card');
});

test('tabfilters.mustache: privacynote renders after the summary text/reset row, not before', () => {
    const summarytextpos = source.indexOf('data-region="tabfilters-summary-text"');
    const noteopen = source.indexOf('{{#privacynote}}');
    assert.ok(summarytextpos !== -1 && noteopen !== -1);
    assert.ok(noteopen > summarytextpos, 'privacynote must come AFTER the summary text');
});

test('tabfilters.mustache: the privacynote paragraph uses the shared CSS class and is a role="note"', () => {
    const noteopen = source.indexOf('{{#privacynote}}');
    const noteclose = source.indexOf('{{/privacynote}}');
    const block = source.slice(noteopen, noteclose);
    assert.match(block, /class="local-datacurso-heatmap-privacynote"/,
        'the note must use the shared local-datacurso-heatmap-privacynote CSS class');
    assert.match(block, /role="note"/, 'the note must carry role="note" for assistive tech');
    assert.match(block, /\{\{text\}\}/, 'the note must render the {text} field from report_page::privacy_note()');
});

test('tabfilters.mustache: the example context documents a privacynote shape', () => {
    assert.match(source, /"privacynote":\s*\{"text":/, 'the docblock Example context must show a sample privacynote value');
});

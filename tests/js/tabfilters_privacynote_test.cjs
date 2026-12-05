/* The note on students left out by the privacy policy changes how the figures read, so it sits
   below the folding filters panel (templates/filterspanel.mustache), never inside the closed
   panel. The filters form has no "Showing" card any more: the panel summary already says what is
   applied, and the reset link stays inside the form (task 3201). */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');
const panel = read('templates/filterspanel.mustache');
const filters = read('templates/tabfilters.mustache');

test('the privacy note is rendered below the panel, outside <details>', () => {
    const open = panel.indexOf('{{#privacynote}}');
    const close = panel.indexOf('{{/privacynote}}');
    assert.ok(open !== -1 && close > open, 'a {{#privacynote}} block in filterspanel.mustache');
    assert.ok(open > panel.indexOf('</details>'), 'after </details>, so a closed panel never hides it');
    const block = panel.slice(open, close);
    assert.match(block, /class="[^"]*local-datacurso-heatmap-privacynote[^"]*" role="note" data-region="tabfilters-privacynote"/);
    assert.match(block, /data-region="tabfilters-consentempty"/);
    assert.match(panel, /"privacynote":\s*\{"text":/, 'the example context documents the note');
});

test('the filters form no longer repeats the summary in a "Showing" card', () => {
    assert.doesNotMatch(filters, /\{\{#privacynote\}\}/);
    assert.doesNotMatch(filters, /tabfilters-summary-card|filtercard:showing|tabfilters-summary-text/);
    for (const lang of ['en', 'es']) {
        assert.doesNotMatch(read(`lang/${lang}/local_datacurso_heatmap.php`), /'filtercard:showing'/);
    }
});

test('the reset link stays inside the form with its view as target', () => {
    const link = filters.indexOf('data-region="reset-filters"');
    assert.ok(link > filters.indexOf('data-region="tab-filters-form"') && link < filters.lastIndexOf('</form>'));
    assert.match(filters, /<a href="\{\{reseturl\}\}"[^>]*data-region="reset-filters"\s+data-tab-target="\{\{tabname\}\}"/);
});

test('the privacy note and the comparison sentence keep the side margin of the panel body (task 3220)', () => {
    assert.match(panel, /<p class="local-datacurso-heatmap-comparesummary small px-3 mt-2 mb-0" data-region="compare-summary">/);
    assert.match(panel, /<p class="local-datacurso-heatmap-privacynote small text-muted px-3 mt-2 mb-0" role="note" data-region="tabfilters-privacynote">/);
    assert.match(panel, /<p class="local-datacurso-heatmap-privacynote small text-muted px-3 mt-1 mb-0" role="note" data-region="tabfilters-consentempty">/);
});

/* Structural tests for the course story buttons (task 3156): a PDF and an Excel button inside the
   map's own download card, posting the map's applied filters to story.php with the session key,
   and covered by the same unapplied-dates guard and disabled state as the other downloads. Plain
   source-text assertions, like export_card_test.cjs: the Node toolchain has no Mustache engine. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const readTemplate = name => fs.readFileSync(path.join(plugin, 'templates', name), 'utf8');

const exportcard = readTemplate('exportcard.mustache');
const viewheader = readTemplate('viewheader.mustache');
const storybuttons = readTemplate('storybuttons.mustache');

test('the export card offers a story block, empty by default', () => {
    assert.match(exportcard, /\{\{\$storybuttons\}\}\{\{\/storybuttons\}\}/);
    const block = exportcard.indexOf('{{$storybuttons}}');
    assert.ok(block > exportcard.indexOf('data-region="export-buttons"'), 'below the Excel and PDF buttons');
    assert.ok(block < exportcard.indexOf('data-region="export-unapplied-warning"'), 'above the unapplied-dates warning');
});

test('only the map card fills the story block', () => {
    const mapcard = /\{\{#mapfilters\}\}[\s\S]{0,300}\{\{< local_datacurso_heatmap\/exportcard\}\}\{\{\$storybuttons\}\}\{\{> local_datacurso_heatmap\/storybuttons\}\}\{\{\/storybuttons\}\}\{\{\/local_datacurso_heatmap\/exportcard\}\}\{\{\/mapfilters\}\}/;
    assert.match(viewheader, mapcard);
    assert.equal((viewheader.match(/local_datacurso_heatmap\/storybuttons/g) || []).length, 1);
});

test('both story buttons post the map form to story.php with the session key', () => {
    const buttons = storybuttons.match(/<button[\s\S]*?<\/button>/g) || [];
    assert.equal(buttons.length, 2);
    const formats = buttons.map(button => (button.match(/value="([a-z]+)"/) || [])[1]);
    assert.deepEqual(formats, ['xlsx', 'pdf']);
    buttons.forEach(button => {
        assert.match(button, /type="submit" name="format"/);
        assert.match(button, /\{\{#formid\}\}form="\{\{formid\}\}"\{\{\/formid\}\}/);
        assert.match(button,
            /formaction="\{\{config\.wwwroot\}\}\/local\/datacurso_heatmap\/story\.php\?courseid=\{\{courseid\}\}&amp;sesskey=\{\{config\.sesskey\}\}"/);
        assert.match(button, /formmethod="post"/);
        assert.match(button, /data-region="export-button"/, 'shares the unapplied-dates guard of amd/src/filters.js');
        assert.match(button, /\{\{#exportdisabled\}\}disabled\{\{\/exportdisabled\}\}/);
        assert.match(button, /aria-label="\{\{#str\}\}story:(pdf|xlsx)label, local_datacurso_heatmap\{\{\/str\}\}"/);
    });
});

test('the story buttons are a labelled group', () => {
    assert.match(storybuttons, /role="group" aria-labelledby="dchm-story-heading"/);
    assert.match(storybuttons, /id="dchm-story-heading"/);
    assert.match(storybuttons, /\{\{#str\}\}story:button, local_datacurso_heatmap\{\{\/str\}\}/);
});

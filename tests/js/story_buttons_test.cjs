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

const TABS = ['map', 'calendar', 'compare', 'findings'];

test('every tab\'s download menu holds the course story (task 3219)', () => {
    assert.match(exportcard, /\{\{> local_datacurso_heatmap\/storybuttons\}\}/);
    assert.doesNotMatch(viewheader, /storybuttons/, 'no header fills a story block any more.');
    for (const tab of TABS) {
        assert.match(viewheader,
            new RegExp(`data-region="view-header-${tab}"[\\s\\S]{0,900}\\{\\{> local_datacurso_heatmap/exportcard\\}\\}`));
    }
});

test('the story group renders only with the root story context and reads the map form from it', () => {
    const open = storybuttons.indexOf('{{#story}}');
    const close = storybuttons.lastIndexOf('{{/story}}');
    assert.ok(open !== -1 && close > open);
    const body = storybuttons.slice(open, close);
    assert.match(body, /<div class="dropdown-divider"><\/div>/);
    assert.match(body,
        /<h6 class="dropdown-header[^"]*" id="dchm-download-\{\{tabname\}\}-story">\{\{#str\}\}export:group:story, local_datacurso_heatmap\{\{\/str\}\}<\/h6>/);
    assert.match(body, /role="group" aria-labelledby="dchm-download-\{\{tabname\}\}-story"/);
    assert.ok((body.match(/<button/g) || []).length === 2, 'both items live inside {{#story}}.');
});

test('both story items post the map form to story.php with the session key', () => {
    const buttons = storybuttons.match(/<button[\s\S]*?<\/button>/g) || [];
    assert.equal(buttons.length, 2);
    const formats = buttons.map(button => (button.match(/value="([a-z]+)"/) || [])[1]);
    assert.deepEqual(formats, ['pdf', 'xlsx'], 'PDF first, then Excel.');
    buttons.forEach(button => {
        assert.match(button, /type="submit" name="format"/);
        assert.match(button, /class="dropdown-item"/);
        assert.match(button, /\{\{#formid\}\}form="\{\{formid\}\}"\{\{\/formid\}\}/, 'story.formid: the map form');
        assert.match(button,
            /formaction="\{\{config\.wwwroot\}\}\/local\/datacurso_heatmap\/story\.php\?courseid=\{\{courseid\}\}&amp;sesskey=\{\{config\.sesskey\}\}"/);
        assert.match(button, /formmethod="post"/);
        assert.match(button, /data-region="export-button"/, 'shares the unapplied-dates guard of amd/src/filters.js');
        assert.match(button, /\{\{#disabled\}\}disabled\{\{\/disabled\}\}/, 'story.disabled: the map is being calculated');
        assert.doesNotMatch(button, /exportdisabled/, 'never the current tab\'s state');
        assert.match(button, /aria-label="\{\{#str\}\}story:(pdf|xlsx)label, local_datacurso_heatmap\{\{\/str\}\}"/);
    });
});

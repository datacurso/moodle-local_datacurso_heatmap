/* H19: the calendar is named for what it shows (activity per hour, one row per date), and hours
   before the kept data read "outside the available period" instead of "no data". */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(plugin, file), 'utf8');

test('no visible string calls the calendar "7x24"', () => {
    for (const lang of ['en', 'es']) {
        assert.doesNotMatch(read(`lang/${lang}/local_datacurso_heatmap.php`), /7\s*[x×]\s*24/);
    }
});

test('the template marks out-of-period cells and says so', () => {
    const template = read('templates/calendar.mustache');
    assert.match(template, /data-outofperiod/);
    assert.match(template, /data-outofperiod-text=/);
    assert.match(template, /\{\{#hasoutofperiod\}\}/);
});

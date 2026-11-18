/* H19: the calendar is named for what it shows (activity per hour, one row per date), and hours
   before the kept data read "outside the available period" instead of "no data". */
'use strict';
// Cases: MDL-UNIT-030.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = (file) => fs.readFileSync(path.join(plugin, file), 'utf8');

test('no visible string calls the calendar "7x24"', () => {
    for (const lang of ['en', 'es']) {
        assert.doesNotMatch(read(`lang/${lang}/local_datacurso_heatmap.php`), /7\s*[x×]\s*24/);
    }
});

test('the template marks out-of-period cells and says so', () => {
    const template = read('templates/calendar.mustache');
    assert.match(template, /data-outofperiod/);
    // The hover status text of such a cell comes from core/str (calendar:statusoutofperiod).
    assert.match(read('amd/src/calendar.js'), /calendar:statusoutofperiod/);
    assert.match(template, /\{\{#hasoutofperiod\}\}/);
});

test('the period subtitle adds no period after a range that may end in an abbreviation', () => {
    // "Del 19 sept. al 18 oct." + "." read "oct.." and "Mostrando Del" read mid-sentence.
    for (const lang of ['en', 'es']) {
        const line = read(`lang/${lang}/local_datacurso_heatmap.php`).split('\n')
            .find((l) => l.startsWith("$string['calendar:subtitle']"));
        assert.ok(line, lang);
        assert.match(line, /: \{\$a\}';$/, `${lang}: "<label>: {$a}" with no trailing period`);
    }
});

test('the date column is wide enough for "Sáb 19 sept."', () => {
    const css = read('styles.css').replace(/\/\*[\s\S]*?\*\//g, '');
    const rule = css.match(/\.local-datacurso-heatmap-calendar-table th\[scope="row"\]\s*\{([^}]*)\}/);
    assert.ok(rule);
    const width = parseFloat((rule[1].match(/width:\s*([\d.]+)rem/) || [])[1]);
    assert.ok(width >= 5.5, `row header width ${width}rem`);
    const head = css.match(/\.local-datacurso-heatmap-calendar-table thead th:first-child\s*\{([^}]*)\}/);
    assert.equal(parseFloat(head[1].match(/width:\s*([\d.]+)rem/)[1]), width, 'header matches the rows');
});

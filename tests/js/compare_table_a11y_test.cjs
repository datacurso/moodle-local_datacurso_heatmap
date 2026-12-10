/* Accessibility of the before/after table (tasks 3510 and 3531): the table is a Report Builder system
   report, which writes real column headers (scope and aria-sort) and a caption itself, so the plugin
   only has to keep the activity name a real button and not break those semantics. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const template = fs.readFileSync(path.join(plugin, 'templates/compare.mustache'), 'utf8');
const entity = fs.readFileSync(path.join(plugin, 'classes/reportbuilder/local/entities/compare_row.php'), 'utf8');
const report = fs.readFileSync(path.join(plugin, 'classes/reportbuilder/local/systemreports/compare_activities.php'), 'utf8');
const source = fs.readFileSync(path.join(plugin, 'amd/src/compare.js'), 'utf8');

const stringsof = lang => fs.readFileSync(path.join(plugin, `lang/${lang}/local_datacurso_heatmap.php`), 'utf8');

test('3531: the template holds no hand-written table: Report Builder writes it', () => {
    assert.doesNotMatch(template.replace(/\{\{![\s\S]*?\}\}/g, ''), /<table|<th[ >]|<td[ >]/);
    assert.match(template, /data-region="compare-table-wrap"[^>]*>\{\{\{compare\.tablehtml\}\}\}/);
});

test('3531: the table is a Report Builder system report sorted by the biggest drop first', () => {
    // The real <th scope="col"> and aria-sort markup is asserted on the rendered table in
    // tests/reportbuilder/compare_activities_test.php.
    assert.match(report, /extends system_report/);
    assert.match(report, /set_initial_sort_column\('compare_row:change', SORT_ASC\)/);
});

test('3531: the activity name is a real button inside the first cell, never a role override', () => {
    assert.match(entity, /html_writer::tag\('button', s\(\$row->name\), \[\s*'type' => 'button'/);
    assert.match(entity, /'data-action' => 'compare-open-activity'/);
    assert.doesNotMatch(entity, /role="button"|'role' => 'button'/);
});

test('3530: views and time have one column for each period, no pair in a cell', () => {
    for (const column of ['viewsbefore', 'viewsafter', 'timebefore', 'timeafter', 'reachbefore', 'reachafter']) {
        assert.match(entity, new RegExp(`'${column}' => 'compare:column:${column}'`));
        for (const lang of ['en', 'es']) {
            assert.match(stringsof(lang), new RegExp(`\\$string\\['compare:column:${column}'\\]`));
        }
    }
    assert.doesNotMatch(entity, /→|&rarr;|fromto/);
});

test('3510: the script no longer sorts or handles Enter and Space itself, native buttons do it', () => {
    assert.doesNotMatch(source, /addEventListener\('keydown'/);
    assert.doesNotMatch(source, /initSort|cmpsort/);
});

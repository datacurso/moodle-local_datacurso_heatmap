/* Structural tests for the compare tab's own error message: when the comparison cannot run (an
   invalid or overlapping custom range), templates/compare.mustache says so in the middle panel
   instead of rendering nothing. Plain source-text assertions, like export_card_test.cjs: this
   plugin's Node toolchain has no Mustache engine. view.php passes the message as `cmperror`
   (tests/compare_view_test.php renders the real page). */
'use strict';
// Cases: MDL-UNIT-013.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const compare = fs.readFileSync(path.join(plugin, 'templates', 'compare.mustache'), 'utf8');
const view = fs.readFileSync(path.join(plugin, 'view.php'), 'utf8');

test('compare.mustache renders the comparison error in the middle panel', () => {
    const open = compare.indexOf('{{#cmperror}}');
    const close = compare.indexOf('{{/cmperror}}');
    assert.notEqual(open, -1, 'the panel must have a {{#cmperror}} section.');
    assert.ok(open < close, 'the {{#cmperror}} section must be closed.');
    const block = compare.slice(open, close);
    assert.match(block, /class="alert alert-danger"/);
    assert.match(block, /data-region="compare-panel-error"/);
    assert.ok(block.includes('{{cmperror}}'), 'the message itself must be printed (escaped).');
});

test('the error is outside the comparison section, which is empty when there is an error', () => {
    const error = compare.indexOf('{{#cmperror}}');
    const hascompare = compare.indexOf('{{#hascompare}}');
    assert.ok(error !== -1 && hascompare !== -1);
    assert.ok(error < hascompare, 'the error must render even without comparison data.');
});

test('view.php passes the compare tab error to the template', () => {
    assert.match(view, /'cmperror' => \$cmpdata\['raw'\]\['error'\]/);
});

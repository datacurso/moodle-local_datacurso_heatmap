/* The settings page uses Moodle's own admin rows (task 3199): styles.css keeps no option cards,
   no tone colours and no "current effect" box for it, and the templates use no custom classes
   that would need them. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');

test('styles.css has no settings cards, tone colours or effect box', () => {
    const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
    for (const needle of ['--dchm-avail-', 'availability-option', 'availability-headericon', '[data-tone=',
        'availability-summarycard', 'heatmap-cards-']) {
        assert.equal(css.includes(needle), false, `styles.css still contains ${needle}`);
    }
});

test('the settings templates use Moodle markup only', () => {
    for (const name of ['setting_availability', 'setting_consent_scope', 'setting_availability_summary',
        'setting_consent_legacy_extra', 'setting_choice_help']) {
        const template = fs.readFileSync(path.join(plugin, 'templates', `${name}.mustache`), 'utf8');
        assert.doesNotMatch(template, /type="radio"|data-tone|is-selected|class="fa |local-datacurso-heatmap-/);
    }
    assert.equal(fs.existsSync(path.join(plugin, 'templates/setting_cards.mustache')), false);
});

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

test('description lists keep the bottom margin core gives a description paragraph', () => {
    // Core ends a setting description with a <p> (1rem bottom margin). A list or block that closes
    // a description with mb-0 glues its last line to the next row's label (3199 QA follow-up).
    const help = fs.readFileSync(path.join(plugin, 'templates/setting_choice_help.mustache'), 'utf8');
    assert.match(help, /<ul class="[^"]*\bmb-3\b/);
    assert.doesNotMatch(help, /<ul class="[^"]*\bmb-0\b/);
    const summary = fs.readFileSync(path.join(plugin, 'templates/setting_availability_summary.mustache'), 'utf8');
    assert.doesNotMatch(summary, /<ul class="mb-0"/);
    const policy = fs.readFileSync(path.join(plugin, 'classes/admin/setting_consent_policy.php'), 'utf8');
    assert.match(policy, /html_writer::div\(\$link, 'mt-1 mb-3'\)/);
});

// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.

/**
 * Regression guard for the dark-tiles/black-buttons bug (report-export change): styles.css used
 * to key its dark colour variant off `@media (prefers-color-scheme: dark)`, which reacts to the
 * OPERATING SYSTEM's colour scheme regardless of what the current Moodle theme is actually
 * showing. Boost (and any theme that does not itself flip `[data-bs-theme="dark"]` in step with
 * the OS) keeps rendering a plain white page when the OS is set to dark mode, so that media query
 * turned the heatmap's own surface/text/border tokens dark (`--dchm-surface`/`--dchm-text`/
 * `--dchm-border`) while the surrounding page stayed light -- every course-map tile read as a
 * near-black hatch pattern, activity icons (already dark monochrome SVGs) vanished into it, and
 * the unselected "Estudiantes" segmented buttons (which paint themselves with those same tokens)
 * looked solid black. The fix (see the availability card's own comment in styles.css, and the new
 * comment right above `[data-bs-theme="dark"] .local-datacurso-heatmap`) keys the dark variant on
 * the THEME's own Bootstrap colour-mode attribute instead, so it only applies when the theme
 * itself has switched to dark -- never off the raw OS preference.
 *
 * Run: node --test public/local/datacurso_heatmap/tests/js/dark_mode_theme_test.cjs
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const stylescss = fs.readFileSync(path.resolve(__dirname, '..', '..', 'styles.css'), 'utf8');

test('styles.css never keys a rule on the OS colour-scheme preference', () => {
    assert.doesNotMatch(
        stylescss,
        /@media\s*\(\s*prefers-color-scheme\s*:/i,
        'styles.css must not contain a prefers-color-scheme media query: dark styling must ' +
        'follow the theme\'s own [data-bs-theme="dark"] attribute instead, never the OS setting ' +
        '(Boost and Moodle 4.5 ignore the OS preference and stay light regardless).'
    );
});

test('the dark colour-mode override is scoped to [data-bs-theme="dark"]', () => {
    assert.match(
        stylescss,
        /\[data-bs-theme="dark"\]\s*\.local-datacurso-heatmap\s*\{/,
        'expected a [data-bs-theme="dark"] .local-datacurso-heatmap block defining the dark ' +
        '--dchm-surface/--dchm-text/--dchm-border overrides.'
    );
});

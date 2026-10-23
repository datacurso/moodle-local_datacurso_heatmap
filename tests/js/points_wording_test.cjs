/* Reach changes read in "points"/"puntos" everywhere, like the compare page: the course compare
   export header and the detail panel trend sentence never say "pp" or "percentage points". Static
   source assertions over the lang files. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');

/**
 * One lang string value.
 *
 * @param {string} lang Language folder.
 * @param {string} key String id.
 * @returns {string}
 */
const langstring = (lang, key) => {
    const source = fs.readFileSync(path.join(plugin, `lang/${lang}/local_datacurso_heatmap.php`), 'utf8');
    const escaped = key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const match = source.match(new RegExp(`\\$string\\['${escaped}'\\] = '((?:[^'\\\\]|\\\\.)*)';`));
    assert.ok(match, `missing ${lang} string ${key}`);
    return match[1];
};

const keys = ['export:col:delta', 'detail:trenddown', 'detail:trendup'];

test('reach change texts say "points" in English, never "pp" or "percentage points"', () => {
    for (const key of keys) {
        const value = langstring('en', key);
        assert.match(value, /\bpoints\b/, key);
        assert.doesNotMatch(value, /\bpp\b|percentage points|Δ/, key);
    }
});

test('reach change texts say "puntos" in Spanish, never "pp" or "puntos porcentuales"', () => {
    for (const key of keys) {
        const value = langstring('es', key);
        assert.match(value, /\bpuntos\b/, key);
        assert.doesNotMatch(value, /\bpp\b|porcentuales|Δ/, key);
    }
});

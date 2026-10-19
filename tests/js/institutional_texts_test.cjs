/* Institutional view texts (H23): no empty "Entering/Leaving" values, an unambiguous cold total,
   a freshness text that reads "... ago", explained statuses, subcategory figures and a privacy
   note that matches the course table. Static source assertions (no Mustache renderer here). */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = (file) => fs.readFileSync(path.join(plugin, file), 'utf8');
const main = read('templates/institutional.mustache');
const sidebar = read('templates/institutional_sidebar.mustache');

/**
 * One lang string value.
 *
 * @param {string} lang Language folder.
 * @param {string} key String id.
 * @returns {string}
 */
const langstring = (lang, key) => {
    const source = read(`lang/${lang}/local_datacurso_heatmap.php`);
    const escaped = key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const match = source.match(new RegExp(`\\$string\\['${escaped}'\\] = '((?:[^'\\\\]|\\\\.)*)';`));
    assert.ok(match, `missing ${lang} string ${key}`);
    return match[1];
};

test('templates never use the unsupported {{../}} parent lookup', () => {
    assert.doesNotMatch(main, /\{\{\.\.\//);
    assert.match(main, /\{\{kpis\.entering\}\}/);
    assert.match(main, /\{\{kpis\.leaving\}\}/);
});

test('the cold KPI total is the tracked activities, not the aggregable courses', () => {
    const start = main.indexOf('data-region="kpi-cold"');
    const block = main.slice(start, main.indexOf('</div>', start));
    assert.doesNotMatch(block, /kpis\.aggregable/);
    assert.match(block, /kpis\.cms/);
});

test('subcategories show their figures, not only a name', () => {
    const start = main.indexOf('{{#children}}');
    const block = main.slice(start, main.indexOf('{{/children}}'));
    assert.match(block, /kpis\.participation/);
    assert.match(block, /kpis\.noactivity/);
});

test('every status in the legend has an explanation', () => {
    assert.match(sidebar, /\{\{help\}\}/);
    for (const status of ['notracked', 'outofperiod', 'nostudents', 'privacy', 'fewstudents', 'noactivity', 'active']) {
        for (const lang of ['en', 'es']) {
            assert.ok(langstring(lang, `inst:statushelp:${status}`).length > 10);
        }
    }
});

test('the freshness text reads "updated ... ago"', () => {
    assert.match(langstring('en', 'freshnessago'), /\{\$a\} ago/);
    assert.match(langstring('es', 'freshnessago'), /hace \{\$a\}/);
});

test('the privacy note no longer claims that no course can be singled out', () => {
    assert.doesNotMatch(langstring('es', 'inst:policy'), /ningún curso puede identificarse/);
    assert.doesNotMatch(langstring('en', 'inst:policy'), /no course can be singled out/);
    assert.match(langstring('es', 'inst:policy'), /\{\$a\}/);
    assert.match(langstring('en', 'inst:policy'), /\{\$a\}/);
});

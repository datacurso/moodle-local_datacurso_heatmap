/* Institutional view texts (H23, task 3157): one column without a right sidebar, four Moodle
   cards, explained statuses inside the collapsible policy, a freshness text that reads "... ago",
   a change written with its base, colour only with a written value, and a privacy note that
   matches the course table. Static source assertions (no Mustache renderer here). */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = (file) => fs.readFileSync(path.join(plugin, file), 'utf8');
const main = read('templates/institutional.mustache');
const card = read('templates/institutional_kpi_card.mustache');
const reachcell = read('templates/inst_reach_cell.mustache');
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
    for (const source of [main, card, reachcell]) {
        assert.doesNotMatch(source, /\{\{\.\.\//);
    }
});

test('the page has one column: no right sidebar, a collapsible policy and one download button', () => {
    assert.ok(!fs.existsSync(path.join(plugin, 'templates/institutional_sidebar.mustache')));
    assert.doesNotMatch(main, /institutional_sidebar|local-datacurso-heatmap-layout/);
    assert.match(main, /<details[^>]*data-region="institutional-policy"/);
    assert.match(main, /data-region="institutional-download"/);
    assert.match(main, /data-toggle="dropdown" data-bs-toggle="dropdown"/);
});

test('the summary is four Moodle cards', () => {
    assert.match(main, /institutional_kpi_card/);
    assert.match(card, /class="card h-100/);
    assert.match(card, /class="card-body"/);
});

test('every status is explained inside the policy', () => {
    const start = main.indexOf('<details');
    const block = main.slice(start, main.indexOf('</details>', start));
    assert.match(block, /\{\{#statuses\}\}/);
    assert.match(block, /\{\{help\}\}/);
    for (const status of ['notracked', 'outofperiod', 'nostudents', 'privacy', 'fewstudents', 'noactivity', 'active']) {
        for (const lang of ['en', 'es']) {
            assert.ok(langstring(lang, `inst:statushelp:${status}`).length > 10);
        }
    }
});

test('colour only comes with its value written next to it', () => {
    assert.match(reachcell, /data-bucket="\{\{bucket\}\}">\{\{text\}\}</);
    // The reach bar is decorative: the value is the card figure right above it.
    assert.match(card, /local-datacurso-heatmap-institutional-bar" aria-hidden="true"/);
    assert.doesNotMatch(main, /data-bucket=/);
});

test('the change says its base and its values when they differ from the card', () => {
    for (const lang of ['en', 'es']) {
        const base = langstring(lang, 'inst:trend:base');
        for (const placeholder of ['courses', 'total', 'prev', 'last', 'change']) {
            assert.match(base, new RegExp(`\\{\\$a->${placeholder}\\}`), `${lang} ${placeholder}`);
        }
    }
    assert.match(langstring('en', 'inst:trendpoints'), /percentage points/);
    assert.match(langstring('es', 'inst:trendpoints'), /puntos porcentuales/);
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

test('the example context of every institutional template is closed only by its own }}', () => {
    const names = fs.readdirSync(path.join(plugin, 'templates'))
        .filter(name => /^inst(itutional)?_?.*\.mustache$/.test(name));
    assert.ok(names.length >= 5);
    for (const name of names) {
        const source = read(`templates/${name}`);
        const start = source.indexOf('Example context (json):');
        assert.ok(start !== -1, name);
        const end = source.indexOf('}}', start);
        const json = source.slice(start + 'Example context (json):'.length, end);
        assert.doesNotThrow(() => JSON.parse(json), `${name}: a "}}" inside the example closes the comment early`);
    }
});

/*
 * Task 3459: the same criterion across the whole report. The data (the first chart or the map) is in the
 * first screen at 1366 x 768 on every tab; the explanations are one line; the side detail panel and the
 * Jedomi chat leave the data uncovered and never overlap each other.
 *
 * Plain source-text assertions, like the other template tests of this plugin.
 *
 * Run: node --test tests/js/data_first_test.cjs
 */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');
const map = read('templates/course_map.mustache');
const panel = read('templates/filterspanel.mustache');
const rawcss = read('styles.css');
const css = rawcss.replace(/\/\*[\s\S]*?\*\//g, '');
const withoutComments = source => source.replace(/\{\{!--?[\s\S]*?--?\}\}/g, '');

/**
 * Declarations of the rule whose selector list contains exactly `selector`.
 *
 * @param {string} selector
 * @returns {string}
 */
function ruleBody(selector) {
    for (const chunk of css.split('}')) {
        const brace = chunk.indexOf('{');
        if (brace === -1) {
            continue;
        }
        const selectors = chunk.slice(0, brace).split(',').map(s => s.trim().replace(/\s+/g, ' '));
        if (selectors.includes(selector)) {
            return chunk.slice(brace + 1);
        }
    }
    assert.fail(`expected a CSS rule for "${selector}"`);
    return '';
}

test('the change cards of the map are a one-line strip of tiles like the Summary ones', () => {
    const strip = ruleBody('.local-datacurso-heatmap-change-cards');
    assert.match(strip, /display:\s*grid/);
    assert.match(strip, /grid-template-columns:\s*repeat\(auto-fit,\s*minmax\(11rem,\s*1fr\)\)/);
    const tile = ruleBody('.local-datacurso-heatmap-change-cards .local-datacurso-heatmap-kpi');
    assert.match(tile, /min-height:\s*66px/);
    assert.match(ruleBody('.local-datacurso-heatmap-change-cards .card-body'), /padding:\s*\.3rem \.6rem/);
    assert.match(ruleBody('.local-datacurso-heatmap-change-cards .card-body .h4'), /font-size:\s*1\.25rem/);
});

test('the change cards carry no utility padding or margins that would override the compact tile', () => {
    const block = withoutComments(map).slice(withoutComments(map).indexOf('data-region="map-change-card"'),
        withoutComments(map).indexOf('data-region="map-change-bar"'));
    assert.doesNotMatch(block, /\bp-3\b|\bmb-1\b/);
});

test('the change cards keep their content: label, figure and the change with its arrow', () => {
    const body = withoutComments(map);
    assert.match(body, /data-region="map-change-card"[\s\S]*\{\{label\}\}[\s\S]*\{\{value\}\}/);
    assert.match(body, /data-region="map-change-card-change"[\s\S]*\{\{arrow\}\}[\s\S]*\{\{changetext\}\}/);
    assert.match(body, /data-region="map-change-sentence"/);
    assert.match(body, /data-region="map-change-toggle"/);
});

test('the reading sentence and the "Show on the map" switch share one line, the sentence on one line with its full text in a title', () => {
    const body = withoutComments(map);
    const bar = body.indexOf('data-region="map-change-bar"');
    assert.ok(bar > -1, 'a bar holds both');
    assert.ok(body.indexOf('data-region="map-change-sentence"') > bar);
    assert.ok(body.indexOf('data-region="map-change-toggle"') > bar);
    assert.match(body, /data-region="map-change-sentence"[^>]*title="\{\{sentence\}\}"/);
    assert.match(ruleBody('.local-datacurso-heatmap-change-bar'), /display:\s*flex/);
    const sentence = ruleBody('.local-datacurso-heatmap-change-sentence');
    assert.match(sentence, /text-overflow:\s*ellipsis/);
    assert.match(sentence, /white-space:\s*nowrap/);
    assert.match(sentence, /min-width:\s*0/);
});

test('the filters summary is cut by the layout only: its full text is the title of its line', () => {
    assert.match(withoutComments(panel), /data-region="filters-panel-summary"[^>]*title="\{\{summarytext\}\}"/);
});

test('with the side detail panel open the report keeps its own room: nothing is covered', () => {
    assert.match(css, /^body\.local-datacurso-heatmap-detail-noscroll\s*\{[^}]*padding-right:\s*26rem/m);
    assert.match(css, /@media \(max-width: 767\.98px\)\s*\{[^@]*body\.local-datacurso-heatmap-detail-noscroll\s*\{[^}]*padding-right:\s*0/);
});

test('with the Jedomi chat open (on either side) the report moves out of its way', () => {
    assert.match(ruleBody('body:has(.jedomi-sidebar.jedomi-open.jedomi-side-left)'), /padding-left:\s*400px/);
    assert.match(ruleBody('body:has(.jedomi-sidebar.jedomi-open.jedomi-side-right)'), /padding-right:\s*400px/);
});

test('the panel and the chat on the same side never overlap: the panel moves next to the chat', () => {
    const both = ruleBody('body:has(.jedomi-sidebar.jedomi-open.jedomi-side-right) .local-datacurso-heatmap-detail');
    assert.match(both, /right:\s*400px/);
    const pad = ruleBody('body.local-datacurso-heatmap-detail-noscroll:has(.jedomi-sidebar.jedomi-open.jedomi-side-right)');
    assert.match(pad, /padding-right:\s*calc\(26rem \+ 400px\)/);
});

test('with both open the narrow layout takes over, so the space left is never a squeezed two-column page', () => {
    const rule = ruleBody('body.local-datacurso-heatmap-detail-noscroll:has(.jedomi-sidebar.jedomi-open) .local-datacurso-heatmap-layout');
    assert.match(rule, /flex-direction:\s*column/);
    const tabs = ruleBody('body.jsenabled.local-datacurso-heatmap-detail-noscroll:has(.jedomi-sidebar.jedomi-open) .local-datacurso-heatmap-tablist');
    assert.match(tabs, /display:\s*none/);
    const select = ruleBody('body.jsenabled.local-datacurso-heatmap-detail-noscroll:has(.jedomi-sidebar.jedomi-open) .local-datacurso-heatmap-tabselect');
    assert.match(select, /display:\s*block/);
});

test('with the panel or the chat open the Summary tiles and charts use the narrow arrangement, never a squeezed row', () => {
    const tiles = ruleBody('body.local-datacurso-heatmap-detail-noscroll .local-datacurso-heatmap-sumkpis');
    assert.match(tiles, /grid-template-columns:\s*repeat\(3,\s*minmax\(0,\s*1fr\)\)/);
    const rows = ruleBody('body.local-datacurso-heatmap-detail-noscroll:has(.jedomi-sidebar.jedomi-open) .local-datacurso-heatmap-summary-firstrow');
    assert.match(rows, /grid-template-columns:\s*minmax\(0,\s*1fr\)/);
});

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

test('in Spanish the tile labels and the change lines of the strips fit in one line at 1366 px', () => {
    // Measured in the browser as a teacher: these were cut with an ellipsis before.
    assert.equal(langstring('es', 'summary:kpi:active'), 'Estudiantes activos');
    assert.equal(langstring('es', 'summary:kpi:change'), 'Vs. período anterior');
    assert.match(langstring('es', 'change:card:points'), /^\{\$a->points\} puntos vs\. \{\$a->period\}$/);
    assert.match(langstring('es', 'change:card:point'), /^\{\$a->points\} punto vs\. \{\$a->period\}$/);
    assert.equal(langstring('es', 'change:period:days'), 'los {$a} días previos');
    assert.equal(langstring('es', 'change:period:weeks'), 'las {$a} semanas previas');
    assert.match(ruleBody('.local-datacurso-heatmap-change-cards .card-body p'), /font-size:\s*\.8rem/);
});

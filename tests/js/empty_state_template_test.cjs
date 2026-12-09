/* The welcome shown instead of a loose sentence when a tab has no data yet: ONE template for
   the four tabs of the course report and the institutional view, with a pure CSS/SVG example
   drawing per tab, labelled as an example. These source-text guards cover what the PHPUnit render
   cannot: that every tab uses that same template and that none keeps its own sentence. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');
const template = read('templates/empty_state.mustache');

const tabs = ['map', 'calendar', 'compare', 'findings', 'institutional'];
const causes = ['notcomputed', 'nostudents', 'privacy', 'fewstudents', 'noactivity'];

test('the template has a valid example context for every tab flag', () => {
    const match = template.match(/Example context \(json\):\s*(\{[\s\S]*?\})\s*\}\}/);
    assert.ok(match, 'example context');
    const context = JSON.parse(match[1]);
    for (const key of ['tab', 'cause', 'headline', 'examplelabel', 'points', ...tabs.map(tab => `is${tab}`)]) {
        assert.ok(key in context, key);
    }
    assert.equal(context.points.length, 3);
    for (const point of context.points) {
        assert.deepEqual(Object.keys(point).sort(), ['number', 'text', 'title']);
    }
});

test('each tab has its own example drawing, labelled as an example and hidden from screen readers', () => {
    for (const tab of tabs) {
        const block = template.match(new RegExp(`\\{\\{#is${tab}\\}\\}([\\s\\S]*?)\\{\\{/is${tab}\\}\\}`));
        assert.ok(block, `${tab}: a drawing`);
        assert.match(block[1], /<svg\b|class="dchm-es-map"/, `${tab}: SVG or CSS`);
    }
    assert.match(template, /data-region="empty-state-example" data-example="\{\{tab\}\}" aria-hidden="true"/);
    assert.match(template, /<figcaption[^>]*>\{\{examplelabel\}\}<\/figcaption>/);
});

test('the drawings are pure CSS or SVG: no images, no scripts, no links', () => {
    assert.doesNotMatch(template, /<img\b|<script\b|<a\b|<iframe\b|url\(/i);
});

test('the three numbered points come from the exported data', () => {
    assert.match(template, /\{\{#points\}\}[\s\S]*?\{\{number\}\}[\s\S]*?\{\{title\}\}[\s\S]*?\{\{text\}\}[\s\S]*?\{\{\/points\}\}/);
    assert.match(template, /data-region="empty-state-point"/);
    assert.match(template, /<h\d[^>]*>\{\{headline\}\}<\/h\d>/);
});

test('every tab, and the institutional view, uses that one template and keeps no sentence of its own', () => {
    const uses = {
        'course_map': /\{\{#mapemptystate\}\}\{\{> local_datacurso_heatmap\/empty_state\}\}\{\{\/mapemptystate\}\}/,
        'calendar': /\{\{#emptystate\}\}\{\{> local_datacurso_heatmap\/empty_state\}\}\{\{\/emptystate\}\}/,
        'compare': /\{\{#compare\.emptystate\}\}\{\{> local_datacurso_heatmap\/empty_state\}\}\{\{\/compare\.emptystate\}\}/,
        'findings': /\{\{#fndemptystate\}\}\{\{> local_datacurso_heatmap\/empty_state\}\}\{\{\/fndemptystate\}\}/,
    };
    for (const [name, pattern] of Object.entries(uses)) {
        assert.match(read(`templates/${name}.mustache`), pattern, name);
    }
    assert.match(read('templates/institutional.mustache'), /\{\{> local_datacurso_heatmap\/empty_state\s*\}\}/);

    const map = read('templates/course_map.mustache');
    assert.doesNotMatch(map, /map-nostudents|map-consent-empty|suppressedmessage/);
    assert.doesNotMatch(read('templates/findings.mustache'), /findings-empty/);
});

test('the strings of every tab and cause exist in both languages', () => {
    const keys = [
        'empty:example', 'empty:point:see', 'empty:point:why', 'empty:point:todo', 'finding:nowarnings',
        ...tabs.flatMap(tab => [`empty:${tab}:headline`, `empty:${tab}:see`]),
        ...causes.flatMap(cause => [`empty:why:${cause}`, `empty:todo:${cause}`, `empty:inst:why:${cause}`, `empty:inst:todo:${cause}`]),
    ];
    for (const lang of ['en', 'es']) {
        const source = read(`lang/${lang}/local_datacurso_heatmap.php`);
        for (const key of keys) {
            assert.ok(source.includes(`$string['${key}'] = '`), `${lang}: ${key}`);
        }
    }
});

test('the welcome has its own styles, which follow the theme colours', () => {
    const css = read('styles.css');
    assert.match(css, /\.local-datacurso-heatmap-emptystate\s*\{/);
    assert.doesNotMatch(css.slice(css.indexOf('.local-datacurso-heatmap-emptystate')), /prefers-color-scheme/);
});

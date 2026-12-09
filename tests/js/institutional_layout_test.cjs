/* Institutional view follow-ups (task 3201): the Report Builder tables sit inside a responsive
   container so a phone never scrolls the page sideways, and a category with too little data
   shows one notice instead of four "too little data" cards. Static source assertions. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = (file) => fs.readFileSync(path.join(plugin, file), 'utf8');
const main = read('templates/institutional.mustache');

test('each Report Builder table is wrapped in a responsive container', () => {
    for (const report of ['subcategoriesreport', 'coursesreport']) {
        const pattern = new RegExp(`<div class="table-responsive"[^>]*>\\s*\\{\\{\\{${report}\\}\\}\\}\\s*</div>`);
        assert.match(main, pattern, report);
    }
});

test('too little data shows the welcome of an empty view instead of the four cards', () => {
    const notice = main.match(/\{\{#fewdata\}\}([\s\S]*?)\{\{\/fewdata\}\}/);
    assert.ok(notice, 'a fewdata block');
    assert.match(notice[1], /\{\{#emptystate\}\}\{\{> local_datacurso_heatmap\/empty_state\s*\}\}\{\{\/emptystate\}\}/);
    assert.doesNotMatch(main, /institutional-fewdata/);
    const cards = main.match(/\{\{\^fewdata\}\}([\s\S]*?)\{\{\/fewdata\}\}/);
    assert.ok(cards, 'the cards only when there is data');
    assert.match(cards[1], /\{\{#cards\}\}/);
});

test('the notice string still exists in both languages (the downloads use it)', () => {
    for (const lang of ['en', 'es']) {
        assert.match(read(`lang/${lang}/local_datacurso_heatmap.php`), /\$string\['inst:fewdatanotice'\] = '/);
    }
});

test('the four cards sit in a grid without the negative gutters of a Bootstrap row', () => {
    assert.match(main, /<div class="local-datacurso-heatmap-institutional-kpis mb-3" data-region="institutional-kpis">/);
    assert.doesNotMatch(main, /class="row" data-region="institutional-kpis"|col-xl-3/);
    const css = read('styles.css');
    assert.match(css, /\.local-datacurso-heatmap-institutional-kpis\s*\{[^}]*display:\s*grid;[^}]*grid-template-columns:\s*repeat\(auto-fit, minmax\(14rem, 1fr\)\)/);
});

test('the heat legend is left out when there are no figures to colour or no table', () => {
    assert.match(main, /\{\{\^fewdata\}\}\s*\{\{#hastables\}\}\s*\{\{#legend\}\}/);
});

test('task 3215: the legend sits just above the first table', () => {
    const legend = main.indexOf('data-region="institutional-legend"');
    assert.ok(legend > 0, 'a legend region');
    assert.ok(legend > main.indexOf('data-region="institutional-changes"'), 'after the changes line');
    assert.ok(legend < main.indexOf('data-region="institutional-subcategories"'), 'before the subcategories');
    assert.ok(legend < main.indexOf('data-region="institutional-courses"'), 'before the courses');
});

test('task 3215: the legend is one compact line', () => {
    const css = read('styles.css');
    const scope = '\\.local-datacurso-heatmap-institutional-legend \\.local-datacurso-heatmap-legend';
    assert.match(css, new RegExp(`${scope}\\s*\\{[^}]*display:\\s*flex;[^}]*flex-wrap:\\s*wrap;[^}]*align-items:\\s*center;`));
    assert.match(css, new RegExp(`${scope}-ends\\s*\\{[^}]*display:\\s*none;`));
    assert.doesNotMatch(css, new RegExp(`${scope}\\s*\\{[^}]*max-width:\\s*36rem`));
});

test('task 3215: each table has its own rows-per-page select next to its title', () => {
    for (const [region, list] of [['subcategories', 'perpagesubcategories'], ['courses', 'perpagecourses']]) {
        const section = main.match(new RegExp(`data-region="institutional-${region}"[\\s\\S]*?</section>`));
        assert.ok(section, region);
        const id = `institutional-perpage-${region}`;
        assert.match(section[0], new RegExp(`<h3[\\s\\S]*?</h3>[\\s\\S]*?<label[^>]*for="${id}"[^>]*>` +
            '\\{\\{#str\\}\\}inst:perpage, local_datacurso_heatmap\\{\\{/str\\}\\}</label>'));
        assert.match(section[0], new RegExp(`<select[^>]*id="${id}"[^>]*data-action="local_datacurso_heatmap-perpage"`));
        assert.match(section[0], new RegExp(`\\{\\{#${list}\\}\\}\\s*<option value="\\{\\{value\\}\\}"` +
            '\\s*\\{\\{#selected\\}\\}selected\\{\\{/selected\\}\\}>\\{\\{value\\}\\}</option>'));
        assert.ok(section[0].indexOf('<select') < section[0].indexOf('table-responsive'), `${region}: select before the table`);
    }
});

test('task 3215: the rows-per-page label exists in both languages and the module is loaded', () => {
    for (const lang of ['en', 'es']) {
        assert.match(read(`lang/${lang}/local_datacurso_heatmap.php`), /\$string\['inst:perpage'\] = '/);
    }
    assert.match(read('institutional.php'), /js_call_amd\('local_datacurso_heatmap\/institutional_perpage', 'init'\)/);
});

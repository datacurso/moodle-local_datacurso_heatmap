/* Structural guards for the HTML validation run by moodle-plugin-ci mustache on each template's
   rendered example context. The validator needs Java, so these source-text assertions catch the
   known failure classes locally: a dialog role on <aside>, an <img> with an empty src, a <p>
   inside a <button>, and a button form attribute pointing at a form the example does not render. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const templatesdir = path.join(plugin, 'templates');
const templates = fs.readdirSync(templatesdir)
    .filter(name => name.endsWith('.mustache'))
    .map(name => ({name, source: fs.readFileSync(path.join(templatesdir, name), 'utf8')}));

/**
 * The JSON example context of a template.
 *
 * @param {string} source Template source.
 * @returns {object} Parsed example context.
 */
const examplecontext = source => {
    const match = source.match(/Example context \(json\):\s*(\{[\s\S]*?\})\s*\}\}/);
    assert.ok(match, 'template must declare an example context');
    return JSON.parse(match[1]);
};

test('no template puts role="dialog" on an <aside>', () => {
    for (const {name, source} of templates) {
        assert.doesNotMatch(source, /<aside\b[^>]*role="dialog"/, `${name}: use a <div> for a dialog`);
    }
});

test('no template renders an <img> with an empty src', () => {
    for (const {name, source} of templates) {
        assert.doesNotMatch(source, /<img\b[^>]*\ssrc=""/, `${name}: an <img> needs a non-empty src`);
    }
});

test('the finding card button contains no <p> element', () => {
    const source = templates.find(t => t.name === 'findings.mustache').source;
    const start = source.indexOf('{{#hastarget}}<button');
    const end = source.indexOf('{{#hastarget}}</button>{{/hastarget}}');
    assert.ok(start !== -1 && end > start);
    assert.doesNotMatch(source.slice(start, end), /<p\b/);
});

test('every button form attribute only renders when its form id is set', () => {
    for (const {name, source} of templates) {
        const all = (source.match(/\bform="\{\{/g) || []).length;
        const guarded = (source.match(/\{\{#(\w+)\}\}form="\{\{\1\}\}"\{\{\/\1\}\}/g) || []).length;
        assert.equal(guarded, all, `${name}: wrap form="{{id}}" in {{#id}}...{{/id}}`);
    }
});

test('standalone card examples do not name a form they do not render', () => {
    const contexts = {
        'exportcard.mustache': ctx => ctx.formid,
        'infobar.mustache': ctx => ctx.mapfilters && ctx.mapfilters.formid,
        'institutional_sidebar.mustache': ctx => ctx.exportformid,
    };
    for (const [name, formid] of Object.entries(contexts)) {
        const ctx = examplecontext(templates.find(t => t.name === name).source);
        assert.equal(formid(ctx), undefined, `${name}: the example renders no form, so it must not name one`);
    }
});

test('the report example renders the map filter form its export buttons point at', () => {
    const ctx = examplecontext(templates.find(t => t.name === 'report.mustache').source);
    assert.ok(ctx.mapfilters.formid, 'mapfilters.formid gives the filter form a non-empty id');
    assert.ok(ctx.mapfilters.exporturl, 'mapfilters.exporturl gives the export buttons a non-empty formaction');
});

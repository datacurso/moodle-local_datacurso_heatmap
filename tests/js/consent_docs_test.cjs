/* Student-consent change (task 2.11/3.3): the plugin ships four bilingual model docs
   (docs/consent-notice.{en,es}.md, docs/dpia-template.{en,es}.md), each opening with the "not
   legal advice" disclaimer as its first visible line (spec: "Bilingual docs and disclaimers"),
   with the SAME heading count in both languages of a given doc (a structural parity check --
   nothing here asserts translation quality, only that neither language silently dropped or
   gained a whole section). */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const docsdir = path.join(plugin, 'docs');

const docs = [
    ['consent-notice.en.md', 'consent-notice.es.md'],
    ['dpia-template.en.md', 'dpia-template.es.md'],
];

function countHeadings(source) {
    return source.split('\n').filter(line => /^#/.test(line)).length;
}

for (const [en, es] of docs) {
    test(`docs/${en} exists and opens with the "not legal advice" disclaimer`, () => {
        const file = path.join(docsdir, en);
        assert.ok(fs.existsSync(file), `${en} must exist under docs/`);
        const firstline = fs.readFileSync(file, 'utf8').split('\n')[0];
        assert.match(firstline, /not (constitute )?legal advice/i, `${en}: disclaimer must be the first visible line`);
    });

    test(`docs/${es} exists and opens with the "no es asesoría legal" disclaimer`, () => {
        const file = path.join(docsdir, es);
        assert.ok(fs.existsSync(file), `${es} must exist under docs/`);
        const firstline = fs.readFileSync(file, 'utf8').split('\n')[0];
        assert.match(firstline, /no (constituye |es )?asesor[ií]a legal/i, `${es}: disclaimer must be the first visible line`);
    });

    test(`${en} and ${es} have the same heading count (structural parity)`, () => {
        const ensource = fs.readFileSync(path.join(docsdir, en), 'utf8');
        const essource = fs.readFileSync(path.join(docsdir, es), 'utf8');
        assert.equal(countHeadings(essource), countHeadings(ensource),
            `${en}/${es}: heading count must match between languages`);
    });
}

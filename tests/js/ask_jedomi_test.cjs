// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

'use strict';

// The "Ask Jedomi" button does nothing until its module listens to it, so it is rendered disabled and the module
// enables it: a click made while the page is still loading is never lost silently.

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', '..');
const template = fs.readFileSync(path.join(root, 'templates', 'askjedomi.mustache'), 'utf8');
const source = fs.readFileSync(path.join(root, 'amd', 'src', 'ask_jedomi.js'), 'utf8');

test('askjedomi.mustache renders the Ask Jedomi button disabled', () => {
    assert.match(template, /<button[^>]*data-action="local_datacurso_heatmap\/ask-jedomi"[^>]*\sdisabled[\s>]/);
});

test('ask_jedomi.js enables the Ask Jedomi buttons once it listens to them', () => {
    const init = source.slice(source.indexOf('export const init'));
    assert.match(init, /addEventListener\('click'/);
    assert.match(init, /querySelectorAll\(Selectors\.actions\.ask\)[\s\S]*disabled = false/);
});

test('styles.css shows only the Ask Jedomi card of the active tab', () => {
    const css = fs.readFileSync(path.join(root, 'styles.css'), 'utf8');
    for (const tab of ['map', 'calendar', 'compare', 'findings']) {
        assert.match(css, new RegExp(`\\.local-datacurso-heatmap:not\\(\\[data-active-tab="${tab}"\\]\\) ` +
            `\\[data-region="ask-jedomi"\\]\\[data-tab="${tab}"\\]`));
    }
});

test('askjedomi.mustache tags its card with the tab it belongs to', () => {
    assert.match(template, /data-region="ask-jedomi"[^>]*data-tab="\{\{tabname\}\}"/);
});

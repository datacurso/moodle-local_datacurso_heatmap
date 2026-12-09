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

/**
 * Every AMD source module declares the GNU GPL licence with its canonical URL.
 *
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const srcdir = path.join(__dirname, '..', '..', 'amd', 'src');
// Libraries of other projects (declared in thirdpartylibs.xml) keep their own licence.
const thirdparty = new Set([...fs.readFileSync(path.join(__dirname, '..', '..', 'thirdpartylibs.xml'), 'utf8')
    .matchAll(/<location>amd\/src\/([\w-]+\.js)<\/location>/g)].map(match => match[1]));
const modules = fs.readdirSync(srcdir).filter(name => name.endsWith('.js') && !thirdparty.has(name));

test('there are AMD source modules to check', () => {
    assert.ok(modules.length > 0);
});

for (const name of modules) {
    test(`amd/src/${name} uses the canonical GNU GPL licence URL`, () => {
        const source = fs.readFileSync(path.join(srcdir, name), 'utf8');
        const licence = source.match(/@license\s+(\S+)/);
        assert.ok(licence, `${name} has no @license tag`);
        assert.equal(licence[1], 'http://www.gnu.org/copyleft/gpl.html');
    });
}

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
 * Development-only files stay out of release archives (git archive, GitHub downloads).
 *
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const attributes = fs.readFileSync(path.join(__dirname, '..', '..', '.gitattributes'), 'utf8')
    .split('\n')
    .map(line => line.trim())
    .filter(line => line && !line.startsWith('#'));

const ignored = attributes.filter(line => /\sexport-ignore$/.test(line)).map(line => line.split(/\s+/)[0]);

for (const devpath of ['.github/', 'Jenkinsfile.moodleplugin', 'CLAUDE.md', 'tools/', 'cli/', 'tests/js/', 'tests/fixtures/*.json', 'tests/fixtures/*.html']) {
    test(`${devpath} is left out of release archives`, () => {
        assert.ok(ignored.includes(devpath), `${devpath} needs an export-ignore line in .gitattributes`);
    });
}

test('PHPUnit and Behat tests still ship with the plugin', () => {
    assert.ok(!ignored.some(entry => ['tests/', 'tests/behat/', 'tests/fixtures/'].includes(entry)));
});

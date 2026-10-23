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
 * PHPUnit tests get ready for PHPUnit 11 (Moodle 5.1) while still running on PHPUnit 9.6
 * (Moodle 4.5): every @dataProvider annotation has its DataProvider attribute twin and every
 * provider is static. PHPUnit 9.6 reads the annotation and ignores the attribute; PHPUnit 11
 * reads the attribute, and PHPUnit 12 no longer reads annotations at all.
 *
 * Class-level coverage stays as @covers annotations for now: the Moodle 4.5 code checker only
 * accepts coverage attributes from Moodle 5.0 on, and an attribute between the class docblock
 * and the class hides the docblock's @covers from it. Every test class must keep declaring its
 * coverage (or @coversNothing), so the attributes can be added once 4.5 support ends.
 *
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ATTR = '#[\\PHPUnit\\Framework\\Attributes\\';

/**
 * Every *_test.php file under tests/, recursively.
 *
 * @param {string} dir Directory to scan.
 * @returns {string[]} Absolute file paths.
 */
const testfiles = dir => fs.readdirSync(dir, {withFileTypes: true}).flatMap(entry => {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) {
        return testfiles(full);
    }
    return entry.name.endsWith('_test.php') ? [full] : [];
});

const files = testfiles(path.join(__dirname, '..'));

test('there are PHPUnit test files to check', () => {
    assert.ok(files.length > 50);
});

for (const file of files) {
    const name = path.relative(path.join(__dirname, '..', '..'), file);
    const source = fs.readFileSync(file, 'utf8');

    test(`${name}: the test class declares its coverage`, () => {
        const classmatch = source.match(/\/\*\*((?:(?!\*\/)[\s\S])*)\*\/\n(?:final |abstract )?class /);
        assert.ok(classmatch, 'class docblock not found right before the class');
        assert.match(classmatch[1], /@covers(Nothing)?\b/, 'missing @covers or @coversNothing');
    });

    test(`${name}: data provider annotations have attributes`, () => {
        const methods = source.matchAll(/\/\*\*((?:(?!\*\/)[\s\S])*)\*\/\n((?:\s*#\[.*\]\n)*)\s*(?:public |protected |private )/g);
        for (const [, docblock, attributes] of methods) {
            for (const [, provider] of docblock.matchAll(/@dataProvider\s+(\w+)/g)) {
                assert.ok(
                    attributes.includes(`${ATTR}DataProvider('${provider}')]`),
                    `missing DataProvider('${provider}') attribute`
                );
                assert.match(source, new RegExp(`public static function ${provider}\\(`), `${provider} must be static`);
            }
        }
    });
}

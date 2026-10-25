/* H32: the grade filter must not be called "cohort", a name Moodle uses for site-wide user
   cohorts. Only user-facing strings change; identifiers and stored settings keep their names. */
'use strict';
// Cases: MDL-UNIT-023.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

/**
 * Every string value of a language file whose text mentions a cohort.
 *
 * @param {string} lang Language folder.
 * @returns {string[]}
 */
const cohortstrings = (lang) => {
    const source = fs.readFileSync(path.resolve(__dirname, `../../lang/${lang}/local_datacurso_heatmap.php`), 'utf8');
    return [...source.matchAll(/\$string\['([^']+)'\] = '((?:[^'\\]|\\.)*)';/g)]
        .filter((match) => /cohort/i.test(match[2]))
        .map((match) => match[1]);
};

test('no user-facing English string calls the grade filter a cohort', () => {
    assert.deepEqual(cohortstrings('en'), []);
});

test('no user-facing Spanish string calls the grade filter a cohort', () => {
    assert.deepEqual(cohortstrings('es'), []);
});

test('the filter is called "Grade level" / "Nivel de calificación"', () => {
    const en = fs.readFileSync(path.resolve(__dirname, '../../lang/en/local_datacurso_heatmap.php'), 'utf8');
    const es = fs.readFileSync(path.resolve(__dirname, '../../lang/es/local_datacurso_heatmap.php'), 'utf8');
    assert.match(en, /\$string\['cohortfilter'\] = 'Grade level';/);
    assert.match(es, /\$string\['cohortfilter'\] = 'Nivel de calificación';/);
});

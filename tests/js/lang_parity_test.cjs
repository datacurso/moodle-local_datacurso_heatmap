/* EN/ES string-key parity for local_datacurso_heatmap (design task 2.1: "new lang_parity_test.cjs
   asserting en/es key sets are equal" -- none existed before this change). Parses both lang files
   as plain text (this plugin's Node toolchain has no PHP interpreter available), extracting every
   `$string['key'] = ...;` assignment key -- good enough since neither file uses any other way of
   populating $string, and this is exactly the shape plugin-lang-check already expects. */
'use strict';
// Cases: MDL-UNIT-040.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');

/**
 * Extract every `$string['key']` identifier assigned in a Moodle lang file.
 *
 * @param {string} file Absolute path to a lang/<lang>/local_datacurso_heatmap.php file.
 * @return {string[]} Every key found, in file order (duplicates kept as-is).
 */
function extractKeys(file) {
    const source = fs.readFileSync(file, 'utf8');
    const keys = [];
    const re = /\$string\[(['"])((?:(?!\1).)*)\1\]\s*=/g;
    let match;
    while ((match = re.exec(source)) !== null) {
        keys.push(match[2]);
    }
    return keys;
}

test('lang/en and lang/es define the exact same set of string keys', () => {
    const enkeys = extractKeys(path.join(plugin, 'lang/en/local_datacurso_heatmap.php'));
    const eskeys = extractKeys(path.join(plugin, 'lang/es/local_datacurso_heatmap.php'));

    assert.ok(enkeys.length > 0, 'sanity: the EN lang file must yield at least one key');

    const enset = new Set(enkeys);
    const esset = new Set(eskeys);
    const onlyinen = [...enset].filter(key => !esset.has(key)).sort();
    const onlyines = [...esset].filter(key => !enset.has(key)).sort();

    assert.deepEqual(onlyinen, [], `keys present in EN but missing from ES: ${onlyinen.join(', ')}`);
    assert.deepEqual(onlyines, [], `keys present in ES but missing from EN: ${onlyines.join(', ')}`);
});

test('neither lang file defines the same key twice', () => {
    for (const lang of ['en', 'es']) {
        const keys = extractKeys(path.join(plugin, `lang/${lang}/local_datacurso_heatmap.php`));
        const seen = new Set();
        const duplicates = [];
        keys.forEach(key => {
            if (seen.has(key)) {
                duplicates.push(key);
            }
            seen.add(key);
        });
        assert.deepEqual(duplicates, [], `lang/${lang}: duplicate key(s): ${duplicates.join(', ')}`);
    }
});

test('every new course/category availability string key exists in both languages', () => {
    const enkeys = new Set(extractKeys(path.join(plugin, 'lang/en/local_datacurso_heatmap.php')));
    const eskeys = new Set(extractKeys(path.join(plugin, 'lang/es/local_datacurso_heatmap.php')));
    const expected = [
        'errornotavailable',
        'notavailable:title', 'notavailable:body', 'notavailable:adminlink',
        'setting:tab:availability',
        'setting:courseavailability', 'setting:courseavailability_desc',
        'setting:categoryavailability', 'setting:categoryavailability_desc',
        'setting:availability:mode',
        'setting:availability:course:all', 'setting:availability:course:all_desc',
        'setting:availability:course:hide', 'setting:availability:course:hide_desc',
        'setting:availability:course:only', 'setting:availability:course:only_desc',
        'setting:availability:category:all', 'setting:availability:category:all_desc',
        'setting:availability:category:hide', 'setting:availability:category:hide_desc',
        'setting:availability:category:only', 'setting:availability:category:only_desc',
        'setting:availability:course:picker', 'setting:availability:course:search',
        'setting:availability:category:picker', 'setting:availability:category:search',
        'setting:availability:noselection', 'setting:availability:pickerhelp',
        'setting:availability:error:mode', 'setting:availability:error:toomany',
        'setting:availability:error:emptyonly',
        'setting:availabilitysummary',
        'setting:availability:summary:all', 'setting:availability:summary:course_hide',
        'setting:availability:summary:course_only', 'setting:availability:summary:category_hide',
        'setting:availability:summary:category_only', 'setting:availability:summary:override',
        'setting:availability:summary:rest_on', 'setting:availability:summary:rest_off',
        'setting:availability:summary:andmore',
        'setting:availability:effects:heading', 'setting:availability:effects:tracking',
        'setting:availability:effects:notice', 'setting:availability:effects:history',
        'setting:availability:effects:override', 'setting:availability:effects:skipped',
        'setting:availability:effects:lag',
    ];
    const missing = expected.filter(key => !enkeys.has(key) || !eskeys.has(key));
    assert.deepEqual(missing, [], `missing (from EN and/or ES): ${missing.join(', ')}`);
});

test('every new student-consent string key exists in both languages', () => {
    const enkeys = new Set(extractKeys(path.join(plugin, 'lang/en/local_datacurso_heatmap.php')));
    const eskeys = new Set(extractKeys(path.join(plugin, 'lang/es/local_datacurso_heatmap.php')));
    const expected = [
        'errornoconsent',
        'setting:tab:privacy',
        'setting:consent:status', 'setting:consent:enabled', 'setting:consent:enabled_desc',
        'setting:consent:off', 'setting:consent:off_desc', 'setting:consent:on', 'setting:consent:on_desc',
        'setting:consent:mode', 'setting:consent:mode_desc',
        'setting:consent:required', 'setting:consent:required_desc',
        'setting:consent:objection', 'setting:consent:objection_desc',
        'setting:consent:policy', 'setting:consent:policy_desc',
        'setting:consent:policy:none', 'setting:consent:policy:unavailable', 'setting:consent:policy:manage',
        'setting:consent:deleteonwithdrawal', 'setting:consent:deleteonwithdrawal_desc',
        'setting:consent:dow:delete', 'setting:consent:dow:delete_desc',
        'setting:consent:dow:keep', 'setting:consent:dow:keep_desc',
        'setting:consent:legacy', 'setting:consent:legacy_desc',
        'setting:consent:legacy:keep', 'setting:consent:legacy:keep_desc',
        'setting:consent:legacy:delete', 'setting:consent:legacy:delete_desc',
        'setting:consent:legacy:affected', 'setting:consent:legacy:confirm',
        'setting:consent:legacy:acceptancerate', 'setting:consent:legacy:done',
        'setting:consent:legacy:error:notready', 'setting:consent:legacy:error:confirm',
        'setting:consent:error:needsupgrade',
        'setting:consent:disclaimer', 'setting:consent:docs',
        'setting:consent:state:off', 'setting:consent:state:ok', 'setting:consent:state:nosource',
        'setting:consent:state:nohandler', 'setting:consent:state:nopolicy', 'setting:consent:state:missing',
        'setting:consent:state:nocurrent', 'setting:consent:state:notoptional', 'setting:consent:state:requiredwarning',
        'privacy:excluded:required', 'privacy:excluded:required:few',
        'privacy:excluded:objection', 'privacy:excluded:objection:few', 'consent:emptyreport',
        'export:filter:consent',
        'task:consentwithdrawn', 'task:consentlegacypurge',
    ];
    const missing = expected.filter(key => !enkeys.has(key) || !eskeys.has(key));
    assert.deepEqual(missing, [], `missing (from EN and/or ES): ${missing.join(', ')}`);
});

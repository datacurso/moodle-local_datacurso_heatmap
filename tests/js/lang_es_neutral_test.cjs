/* H21: the Spanish (international) pack uses a neutral register: no voseo and no informal
   second person, including the message students receive. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(path.resolve(__dirname, '../../lang/es/local_datacurso_heatmap.php'), 'utf8');

// A plain `\b` never matches after an accented letter ("revisá " has no word boundary without the
// `u` flag), so the words are delimited by "not a letter" with Unicode-aware lookarounds.
const word = (alternatives) => new RegExp('(?<!\\p{L})(' + alternatives + ')(?!\\p{L})', 'iu');
const markers = [
    // Voseo imperatives and present tense.
    word('obtené|volvé|aplicá|probá|elegí|escribí|consultá|activá|activalo|recargá|marcá|avisame|esperá|revisá|guardá|considerá|controlá'),
    word('recibís|podés|pertenecés|tenés|necesitás|deshabilitás|usás|querés|sabés|sos|abriste'),
    // Informal second person and regional words.
    word('vos|tu|tus|te|puedas|acá'),
];

test('the Spanish pack has no voseo nor informal second person', () => {
    const offenders = source.split('\n').filter((line) => markers.some((marker) => marker.test(line)));
    assert.deepEqual(offenders, []);
});

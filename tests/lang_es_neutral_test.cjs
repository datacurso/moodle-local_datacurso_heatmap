/* H21: the Spanish (international) pack uses a neutral register: no voseo and no informal
   second person, including the message students receive. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(path.resolve(__dirname, '../lang/es/local_datacurso_heatmap.php'), 'utf8');

const markers = [
    // Voseo imperatives and present tense.
    /\b(obtené|volvé|aplicá|probá|elegí|escribí|consultá|activá|activalo|recargá|marcá|avisame|esperá|revisá|guardá)\b/i,
    /\b(recibís|podés|pertenecés|tenés|necesitás|deshabilitás|usás|querés|sabés|sos|abriste)\b/i,
    // Informal second person and regional words.
    /\b(vos|tu|tus|te|puedas|acá)\b/i,
];

test('the Spanish pack has no voseo nor informal second person', () => {
    const offenders = source.split('\n').filter((line) => markers.some((marker) => marker.test(line)));
    assert.deepEqual(offenders, []);
});

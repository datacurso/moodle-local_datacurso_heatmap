/* Unit tests for the detail panel's texts: loaded through core/str, filled with an activity's values. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createLoader, coreStrStub, langPack} = require('./helpers/amd_module.cjs');

const NAME = 'local_datacurso_heatmap/local/detail_panel/strings';

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const load = (lang = 'es') => {
        const str = coreStrStub(langPack(lang));
        return {module: createLoader({}, {'core/str': str}, amd)(NAME), str};
    };

    test(`${implementation}: loadDetailStrings() returns every text of the panel in the page language`, async() => {
        const {module} = load('es');
        const strings = await module.loadDetailStrings();
        assert.equal(strings.nodata, 'Sin datos');
        assert.equal(strings.reachlabel, 'Alcance');
        assert.equal(strings.reachsub, '{$a->reach} de {$a->population} estudiantes');
        assert.equal(strings.cohorthigh, 'Notas altas');
        assert.equal(strings.sectionnotyet, '{$a} actividades sin visitas todavía.');
        assert.equal(strings.insection, 'Sección: {$a}');
    });

    test(`${implementation}: loadDetailStrings() asks core/str once for all of them`, async() => {
        const {module, str} = load('en');
        await module.loadDetailStrings();
        assert.equal(str.requests.length, 21);
        assert.ok(str.requests.every(request => request.component === 'local_datacurso_heatmap'));
    });

    test(`${implementation}: fill() puts a single value into every {$a}`, () => {
        const {module} = load();
        assert.equal(module.fill('{$a} of {$a}', 3), '3 of 3');
        assert.equal(module.fill('{$a} activities', 0), '0 activities');
    });

    test(`${implementation}: fill() puts named values into {$a->name} and {name}`, () => {
        const {module} = load();
        assert.equal(module.fill('{$a->reach} of {$a->population} students', {reach: 13, population: 21}),
            '13 of 21 students');
        assert.equal(module.fill('Sent to {count} student(s) until {date}', {count: 2, date: '18/10'}),
            'Sent to 2 student(s) until 18/10');
    });

    test(`${implementation}: fill() leaves unknown placeholders and plain text as they are`, () => {
        const {module} = load();
        assert.equal(module.fill('{$a->other} and {x}', {reach: 1}), '{$a->other} and {x}');
        assert.equal(module.fill('No placeholders', {reach: 1}), 'No placeholders');
        assert.equal(module.fill('$ {$a}', '$&'), '$ $&', 'replacement patterns are never interpreted');
    });
}

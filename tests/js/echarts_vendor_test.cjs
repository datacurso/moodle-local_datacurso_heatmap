/* Apache ECharts ships as a third-party AMD module: declared, licensed and reproducible. */
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');

test('thirdpartylibs.xml declares ECharts with its location, licence and the version of the file', () => {
    const xml = read('thirdpartylibs.xml');
    const library = xml.match(/<library>[\s\S]*?<location>amd\/src\/echarts\.js<\/location>[\s\S]*?<\/library>/);
    assert.ok(library, 'amd/src/echarts.js is not declared');
    assert.match(library[0], /<name>Apache ECharts<\/name>/);
    assert.match(library[0], /<license>Apache-2\.0<\/license>/);
    assert.match(library[0], /<licenseversion>2\.0<\/licenseversion>/);
    const declared = library[0].match(/<version>([^<]+)<\/version>/)[1];
    assert.match(declared, /^5\.\d+\.\d+$/);
    const source = read('amd/src/echarts.js');
    assert.ok(source.includes(`t.version="${declared}"`), `the file is not ECharts ${declared}`);
});

test('the Apache licence notice travels with the library', () => {
    assert.match(read('amd/src/echarts.js').slice(0, 1200), /Apache License, Version 2\.0/);
    assert.match(read('thirdparty/echarts/LICENSE'), /Apache License\s+Version 2\.0/);
    assert.match(read('thirdparty/echarts/NOTICE'), /Apache ECharts/);
    assert.match(read('thirdparty/echarts/readme_moodle.txt'), /echarts/i);
});

test('the build registers the module the report loads lazily', () => {
    const build = read('amd/build/echarts.min.js');
    let defined = null;
    const define = (name, dependencies) => {
        defined = {name, dependencies};
    };
    define.amd = {};
    const sandbox = {define, window: {}};
    vm.runInNewContext(build, sandbox);
    assert.equal(defined.name, 'local_datacurso_heatmap/echarts');
    assert.deepEqual([...defined.dependencies], ['exports']);
    assert.ok(fs.existsSync(path.join(plugin, 'amd/build/echarts.min.js.map')));
});

test('ECharts is loaded on demand and never listed as a dependency of the modules every page loads', () => {
    const charts = read('amd/src/charts.js');
    assert.match(charts, /import\('local_datacurso_heatmap\/echarts'\)/);
    assert.doesNotMatch(charts, /^import .*echarts/m);
    assert.doesNotMatch(read('amd/src/tabs.js'), /echarts/);
});

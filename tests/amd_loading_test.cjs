// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const plugin = path.resolve(__dirname, '..');

// Model the file selection in Moodle public/lib/requirejs.php, not a browser/HTTP acceptance test.
const served = (name, development) => {
    const build = path.join(plugin, `amd/build/${name}.min.js`);
    const file = development && !fs.existsSync(build + '.map') ? path.join(plugin, `amd/src/${name}.js`) : build;
    return fs.readFileSync(file, 'utf8');
};

for (const name of ['report', 'tracker', 'map', 'filters', 'detail_panel', 'tabs', 'availability_setting']) {
    for (const development of [true, false]) {
        test(`${name}: Moodle ${development ? 'development' : 'production'} selection defines AMD without ES export`, () => {
            let exported;
            vm.runInNewContext(served(name, development), {
                define(component, dependencies, factory) {
                    assert.equal(component, `local_datacurso_heatmap/${name}`);
                    assert.equal(dependencies.length, 0);
                    exported = factory();
                },
            });
            assert.equal(typeof exported.init, 'function');
        });
    }
    test(`${name}: authored distribution includes a valid source map with resolvable source`, () => {
        const build = path.join(plugin, `amd/build/${name}.min.js`);
        const map = JSON.parse(fs.readFileSync(build + '.map', 'utf8'));
        assert.equal(map.version, 3);
        assert.equal(map.file, `${name}.min.js`);
        assert.ok(Array.isArray(map.names));
        assert.equal(typeof map.mappings, 'string');
        assert.ok(map.sources.length > 0);
        for (const source of map.sources) {
            assert.equal(fs.existsSync(path.resolve(path.dirname(build), source)), true);
        }
        assert.match(fs.readFileSync(build, 'utf8'), new RegExp(`//# sourceMappingURL=${name}\\.min\\.js\\.map`));
    });
    test(`${name}: mapped line starts match the actual source text`, () => {
        const build = path.join(plugin, `amd/build/${name}.min.js`);
        const map = JSON.parse(fs.readFileSync(build + '.map', 'utf8'));
        const source = fs.readFileSync(path.resolve(path.dirname(build), map.sources[0]), 'utf8').split(/\r?\n/);
        const runtime = fs.readFileSync(build, 'utf8').split(/\r?\n/);
        const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
        let sourceindex = 0;
        let sourceline = 0;
        let sourcecolumn = 0;
        let checked = 0;
        map.mappings.split(';').forEach((segment, line) => {
            if (!segment) {
                return;
            }
            const fields = [];
            let value = 0;
            let shift = 0;
            for (const char of segment) {
                const digit = alphabet.indexOf(char);
                assert.notEqual(digit, -1);
                value |= (digit & 31) << shift;
                if (digit & 32) {
                    shift += 5;
                } else {
                    fields.push(value & 1 ? -(value >>> 1) : value >>> 1);
                    value = 0;
                    shift = 0;
                }
            }
            assert.equal(fields.length, 4);
            sourceindex += fields[1];
            sourceline += fields[2];
            sourcecolumn += fields[3];
            assert.equal(sourceindex, 0);
            assert.equal(runtime[line].slice(fields[0]), source[sourceline].slice(sourcecolumn));
            checked++;
        });
        assert.ok(checked > 20, 'shared code, not just a cosmetic map header, is mapped');
    });
}

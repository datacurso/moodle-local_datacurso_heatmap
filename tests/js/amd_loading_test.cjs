// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const plugin = path.resolve(__dirname, '..', '..');

// Model the file selection in Moodle public/lib/requirejs.php, not a browser/HTTP acceptance test.
const served = (name, development) => {
    const build = path.join(plugin, `amd/build/${name}.min.js`);
    const file = development && !fs.existsSync(build + '.map') ? path.join(plugin, `amd/src/${name}.js`) : build;
    return fs.readFileSync(file, 'utf8');
};

for (const name of ['report', 'tracker', 'map', 'filters', 'detail_panel', 'tabs', 'availability_setting', 'calendar', 'calendar_view', 'charts']) {
    for (const development of [true, false]) {
        test(`${name}: Moodle ${development ? 'development' : 'production'} selection defines AMD without ES export`, () => {
            let exported;
            vm.runInNewContext(served(name, development), {
                // Grunt's real AMD build calls the factory with an `exports` object as its first
                // argument and mutates it, rather than returning it, and depends on `['exports']`
                // rather than nothing.
                define(component, dependencies, factory) {
                    assert.equal(component, `local_datacurso_heatmap/${name}`);
                    assert.equal(dependencies[0], 'exports');
                    // Besides `exports`, a module may only depend on core/str, the core modules the map uses to
                    // remember its view (user preference and error notification) and the plugin's own
                    // submodules (by full or relative name), each handed in as an empty stand-in here.
                    dependencies.slice(1).forEach(dependency => {
                        assert.ok(['core/str', 'core/notification', 'core_user/repository'].includes(dependency) ||
                            dependency.startsWith('local_datacurso_heatmap/local/') ||
                            dependency.startsWith('./local/'),
                            `unexpected dependency ${dependency}`);
                    });
                    const exportsobj = {};
                    const standins = dependencies.slice(1).map(() => ({}));
                    exported = factory(exportsobj, ...standins) || exportsobj;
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
    test(`${name}: source map decodes to well-formed, densely mapped positions in the one source file`, () => {
        // A real minifier renames/mangles local identifiers, so a mapped generated position's own
        // text is NOT expected to match the source text at its mapped source position (e.g.
        // `initialized` legitimately becomes a single mangled letter) -- unlike the old
        // hand-generated build, which only ever wrapped source verbatim and so happened to keep
        // identical text at every mapped position. What is still worth asserting about a REAL
        // sourcemap: it decodes without corruption, every mapping points at the same single source
        // file, mapped positions are real (in-range) generated/source coordinates, and there is
        // real per-token density (not just a cosmetic single mapping at the file header).
        const build = path.join(plugin, `amd/build/${name}.min.js`);
        const map = JSON.parse(fs.readFileSync(build + '.map', 'utf8'));
        assert.equal(map.sources.length, 1);
        const source = fs.readFileSync(path.resolve(path.dirname(build), map.sources[0]), 'utf8').split(/\r?\n/);
        const runtime = fs.readFileSync(build, 'utf8').split(/\r?\n/);
        const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
        // Decode one VLQ-encoded (comma-free) segment into its raw field deltas.
        const decodeVlq = str => {
            const fields = [];
            let value = 0;
            let shift = 0;
            for (const char of str) {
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
            return fields;
        };
        let sourceindex = 0;
        let sourceline = 0;
        let sourcecolumn = 0;
        let checked = 0;
        // Lines are ';'-separated; EACH line can carry several comma-separated segments (a real,
        // densely-mapped build emits far more than one mapping per generated line, unlike the old
        // hand-generated build's near-1:1 line mapping).
        map.mappings.split(';').forEach((line, generatedline) => {
            if (!line) {
                return;
            }
            let generatedcolumn = 0;
            line.split(',').forEach(segment => {
                if (!segment) {
                    return;
                }
                const fields = decodeVlq(segment);
                generatedcolumn += fields[0];
                if (fields.length === 1) {
                    // A segment with no source mapping at all (valid per the spec, just unusual).
                    return;
                }
                // A name-index field (5th) is optional and not needed here.
                assert.ok(fields.length === 4 || fields.length === 5);
                sourceindex += fields[1];
                sourceline += fields[2];
                sourcecolumn += fields[3];
                assert.equal(sourceindex, 0, 'every mapping must point at the same single source file');
                assert.ok(generatedcolumn >= 0 && generatedcolumn <= (runtime[generatedline] || '').length,
                    `mapped generated column out of range on line ${generatedline}`);
                assert.ok(sourceline >= 0 && sourceline < source.length, 'mapped source line out of range');
                assert.ok(sourcecolumn >= 0 && sourcecolumn <= (source[sourceline] || '').length,
                    'mapped source column out of range');
                checked++;
            });
        });
        assert.ok(checked > 20, 'shared code, not just a cosmetic map header, is mapped');
    });
}

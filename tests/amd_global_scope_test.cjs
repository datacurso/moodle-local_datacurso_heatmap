// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..');
const buildDir = path.join(plugin, 'amd/build');

// Regression for the browser reality vanilla per-file tests miss: public/lib/requirejs.php with
// rev=-1 (or any dev/no-build-cache path) serves EVERY amd/build/*.min.js as a plain classic
// <script>, and the browser loads all scripts on a page into ONE shared top-level lexical scope --
// not one scope per file. amd_loading_test.cjs runs each module in its own vm.runInNewContext(),
// which can never see a second file's clashing top-level `const`/`let` name. Here every build file
// is compiled and run in ONE shared vm.Script/vm.createContext, exactly like a browser page that
// happens to load the course map, filters, and detail panel together, so a name collision between
// files throws here the same way it throws in the browser.
test('every amd/build/*.min.js loads together in one shared top-level scope without SyntaxError', () => {
    const files = fs.readdirSync(buildDir).filter(name => name.endsWith('.min.js')).sort();
    assert.ok(files.length > 0, 'expected at least one amd/build/*.min.js file');

    const registered = new Map();
    const sandbox = {
        define(component, dependencies, factory) {
            registered.set(component, factory());
        },
    };
    vm.createContext(sandbox);

    for (const file of files) {
        const code = fs.readFileSync(path.join(buildDir, file), 'utf8');
        // A classic script: compiling it as such is exactly what would throw
        // "Identifier '...' has already been declared" if two files share a top-level
        // const/let/class/function name in the same scope.
        const script = new vm.Script(code, {filename: file});
        assert.doesNotThrow(
            () => script.runInContext(sandbox),
            undefined,
            `${file} threw when loaded into the shared top-level scope (likely a top-level ` +
                'const/let/class/function name collision with another build file)'
        );
    }

    for (const file of files) {
        const name = file.replace(/\.min\.js$/, '');
        const component = `local_datacurso_heatmap/${name}`;
        assert.ok(registered.has(component), `${file} did not call define('${component}', ...)`);
        const exported = registered.get(component);
        assert.equal(typeof exported.init, 'function', `${component}'s export is missing init()`);
    }
});

// Belt-and-suspenders static check: no build file may declare a top-level const/let/class/function
// OUTSIDE its define(...) factory. This is what actually causes the collision above, and catching
// it statically points straight at the offending line instead of just "some file threw".
test('no amd/build/*.min.js declares a top-level binding outside its define(...) wrapper', () => {
    const files = fs.readdirSync(buildDir).filter(name => name.endsWith('.min.js')).sort();
    const topLevelDeclaration = /^(?:const|let|class|function)\s+\w/;

    for (const file of files) {
        const lines = fs.readFileSync(path.join(buildDir, file), 'utf8').split(/\r?\n/);
        let depth = 0; // 0 = outside define(...) factory body, >0 = inside it.
        let sawDefine = false;
        for (const line of lines) {
            const trimmed = line.trim();
            if (!sawDefine) {
                if (trimmed.startsWith('define(')) {
                    sawDefine = true;
                    depth = 1; // The factory's opening "{" is on this same line.
                } else if (topLevelDeclaration.test(trimmed)) {
                    assert.fail(
                        `${file}: top-level "${trimmed}" appears before define(...) -- it will leak ` +
                            'into the shared classic-script scope every other build file also loads into'
                    );
                }
                continue;
            }
            // Track factory nesting depth via naive brace counting once inside define(...); good
            // enough here since these build files never emit braces inside string/regex literals.
            for (const char of trimmed) {
                if (char === '{') {
                    depth++;
                } else if (char === '}') {
                    depth--;
                }
            }
            if (depth === 0 && topLevelDeclaration.test(trimmed)) {
                assert.fail(`${file}: top-level "${trimmed}" appears after the define(...) wrapper closed`);
            }
        }
        assert.ok(sawDefine, `${file}: no define(...) call found`);
    }
});

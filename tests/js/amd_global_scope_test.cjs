// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const buildDir = path.join(plugin, 'amd/build');

// Libraries of other projects declared in thirdpartylibs.xml (Apache ECharts) are shipped as they were
// published: they are not this plugin's modules and have no init().
const thirdparty = new Set([...fs.readFileSync(path.join(plugin, 'thirdpartylibs.xml'), 'utf8')
    .matchAll(/<location>amd\/src\/([\w-]+)\.js<\/location>/g)].map(match => `${match[1]}.min.js`));
const ownBuildFiles = () => fs.readdirSync(buildDir).filter(name => name.endsWith('.min.js') && !thirdparty.has(name)).sort();

// Regression for the browser reality vanilla per-file tests miss: public/lib/requirejs.php with
// rev=-1 (or any dev/no-build-cache path) serves EVERY amd/build/*.min.js as a plain classic
// <script>, and the browser loads all scripts on a page into ONE shared top-level lexical scope --
// not one scope per file. amd_loading_test.cjs runs each module in its own vm.runInNewContext(),
// which can never see a second file's clashing top-level `const`/`let` name. Here every build file
// is compiled and run in ONE shared vm.Script/vm.createContext, exactly like a browser page that
// happens to load the course map, filters, and detail panel together, so a name collision between
// files throws here the same way it throws in the browser.
test('every amd/build/*.min.js loads together in one shared top-level scope without SyntaxError', () => {
    const files = ownBuildFiles();
    assert.ok(files.length > 0, 'expected at least one amd/build/*.min.js file');

    const registered = new Map();
    const sandbox = {
        // Grunt's real AMD build calls the factory with an `exports` object as its first argument
        // and mutates it, rather than returning it.
        define(component, dependencies, factory) {
            const exportsobj = {};
            registered.set(component, factory(exportsobj) || exportsobj);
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

/**
 * Scan one file's source for its top-level (depth-0) brace nesting, skipping over characters
 * inside string/template literals, comments and regex literals so a brace-like character in a
 * string (e.g. grunt's real minified output embeds literal placeholder text like `"{$a}"`) is
 * never mistaken for real code structure. Good enough for this diagnostic, not a full JS parser:
 * template-literal `${...}` interpolation is tracked as real code (its braces DO count), everything
 * else inside a template/string/comment is skipped outright.
 *
 * @param {string} code Full file source.
 * @return {{index: number, depth: number}[]} One entry per character position where depth changes,
 *      in order; only the running depth after each top-level-relevant character is needed by the
 *      caller, so this instead returns the depth immediately after processing each character.
 */
function scanDepth(code) {
    const depths = new Array(code.length);
    let depth = 0;
    let state = 'normal'; // normal | string | template | comment-line | comment-block | regex
    let quote = '';
    let templateDepthStack = []; // brace depth at which each open "${" started, while in a template.
    let prevSignificant = '';
    for (let i = 0; i < code.length; i++) {
        const c = code[i];
        const next = code[i + 1];
        if (state === 'comment-line') {
            if (c === '\n') {
                state = 'normal';
            }
        } else if (state === 'comment-block') {
            if (c === '*' && next === '/') {
                state = 'normal';
                depths[i] = depth;
                depths[++i] = depth;
                continue;
            }
        } else if (state === 'string') {
            if (c === '\\') {
                depths[i] = depth;
                depths[++i] = depth;
                continue;
            }
            if (c === quote) {
                state = 'normal';
            }
        } else if (state === 'template') {
            if (c === '\\') {
                depths[i] = depth;
                depths[++i] = depth;
                continue;
            }
            if (c === '`') {
                state = 'normal';
            } else if (c === '$' && next === '{') {
                templateDepthStack.push(depth);
                depth++;
                state = 'normal';
                depths[i] = depth;
                depths[++i] = depth;
                continue;
            }
        } else if (state === 'regex') {
            if (c === '\\') {
                depths[i] = depth;
                depths[++i] = depth;
                continue;
            }
            if (c === '/') {
                state = 'normal';
            }
        } else {
            // state === 'normal': real code, braces here genuinely affect nesting.
            if (c === '/' && next === '/') {
                state = 'comment-line';
            } else if (c === '/' && next === '*') {
                state = 'comment-block';
            } else if (c === '"' || c === "'") {
                state = 'string';
                quote = c;
            } else if (c === '`') {
                state = 'template';
            } else if (c === '/' && !/[\w)\]]/.test(prevSignificant)) {
                // A '/' after an operator/keyword/start-of-expression context is a regex literal,
                // not division -- the classic lexer ambiguity, resolved with the usual heuristic.
                state = 'regex';
            } else if (c === '{') {
                depth++;
            } else if (c === '}') {
                if (templateDepthStack.length && depth === templateDepthStack[templateDepthStack.length - 1] + 1) {
                    // Closing a template's "${...}" interpolation: back into template text, not
                    // real top-level code, and the "}" itself does not belong to define(...)'s own
                    // nesting.
                    templateDepthStack.pop();
                    depth--;
                    state = 'template';
                    depths[i] = depth;
                    continue;
                }
                depth--;
            }
            if (!/\s/.test(c)) {
                prevSignificant = c;
            }
        }
        depths[i] = depth;
    }
    return depths;
}

// Belt-and-suspenders static check: no build file may declare a top-level const/let/class/function
// OUTSIDE its define(...) factory. This is what actually causes the collision above, and catching
// it statically points straight at the offending line instead of just "some file threw".
test('no amd/build/*.min.js declares a top-level binding outside its define(...) wrapper', () => {
    const files = ownBuildFiles();
    const topLevelDeclaration = /(?:^|[;}])\s*(?:const|let|class|function)\s+\w/;

    for (const file of files) {
        const code = fs.readFileSync(path.join(buildDir, file), 'utf8');
        const defineat = code.indexOf('define(');
        assert.notEqual(defineat, -1, `${file}: no define(...) call found`);
        const before = code.slice(0, defineat);
        if (topLevelDeclaration.test(before)) {
            assert.fail(
                `${file}: a top-level const/let/class/function appears before define(...) -- it ` +
                    'will leak into the shared classic-script scope every other build file also loads into'
            );
        }

        const depths = scanDepth(code);
        // Find the factory's opening "{" (depth goes above 0) after define(...) starts, then the
        // matching point where depth FIRST returns back to 0 -- that is where the wrapper closes.
        let enteredat = -1;
        let closedat = -1;
        for (let i = defineat; i < code.length; i++) {
            if (enteredat === -1) {
                if (depths[i] > 0) {
                    enteredat = i;
                }
                continue;
            }
            if (depths[i] === 0) {
                closedat = i;
                break;
            }
        }
        assert.notEqual(enteredat, -1, `${file}: define(...) factory body never opens a "{"`);
        assert.notEqual(closedat, -1, `${file}: define(...) wrapper never closes`);
        const after = code.slice(closedat + 1);
        if (topLevelDeclaration.test(after)) {
            assert.fail(`${file}: a top-level const/let/class/function appears after the define(...) wrapper closed`);
        }
    }
});

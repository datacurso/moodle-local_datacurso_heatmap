/* Load a plugin AMD module in a Node sandbox, from amd/src (ES module turned into a script) or
   from amd/build (through a define() that resolves dependencies like RequireJS). Core modules
   come from the stubs given by the test. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const COMPONENT = 'local_datacurso_heatmap';

/**
 * Turn one ES module source into a script that reads its imports from `__import` and writes its
 * exports to `__exports`.
 *
 * @param {string} code ES module source.
 * @returns {string} Script source.
 */
const toScript = code => code
    .replace(/^import\s+(\w+)\s+from\s+'([^']+)';$/gm, "const $1 = __import('$2').default;")
    .replace(/^import\s+\{([^}]+)\}\s+from\s+'([^']+)';$/gm,
        (match, names, name) => `const {${names.replace(/\s+as\s+/g, ': ')}} = __import('${name}');`)
    .replace(/^export const (\w+)/gm, 'const $1 = __exports.$1')
    .replace(/^export default /m, '__exports.default = ');

/**
 * Load a module from amd/src, resolving plugin-relative imports from amd/src as well.
 *
 * @param {string} plugin Plugin root.
 * @param {string} file Path under amd/src without extension.
 * @param {object} stubs Core module stubs.
 * @param {object} globals Globals of the sandbox.
 * @returns {object} The module exports.
 */
const loadSource = (plugin, file, stubs, globals) => {
    const code = fs.readFileSync(path.join(plugin, 'amd/src', `${file}.js`), 'utf8');
    const exportsobj = {__esModule: true};
    const importer = name => {
        if (name.startsWith('./')) {
            return loadSource(plugin, path.join(path.dirname(file), name), stubs, globals);
        }
        assert.ok(stubs[name], `unexpected import ${name}`);
        return stubs[name];
    };
    vm.runInNewContext(toScript(code), {...globals, __exports: exportsobj, __import: importer}, {filename: file});
    return exportsobj;
};

/**
 * Load a module from amd/build the way RequireJS does, resolving plugin dependencies from amd/build.
 *
 * @param {string} plugin Plugin root.
 * @param {string} name AMD module name.
 * @param {object} stubs Core module stubs.
 * @param {object} globals Globals of the sandbox.
 * @returns {object} The module exports.
 */
const loadBuild = (plugin, name, stubs, globals) => {
    const file = name.replace(`${COMPONENT}/`, '');
    const code = fs.readFileSync(path.join(plugin, 'amd/build', `${file}.min.js`), 'utf8');
    const exportsobj = {};
    const define = (defined, dependencies, factory) => {
        assert.equal(defined, name);
        const args = dependencies.map(dependency => {
            if (dependency === 'exports') {
                return exportsobj;
            }
            if (dependency.startsWith('./')) {
                // RequireJS resolves a relative id against the id of the module that asks for it.
                const resolved = path.posix.join(path.posix.dirname(name), dependency);
                return loadBuild(plugin, resolved, stubs, globals);
            }
            if (dependency.startsWith(`${COMPONENT}/`)) {
                return loadBuild(plugin, dependency, stubs, globals);
            }
            assert.ok(stubs[dependency], `unexpected dependency ${dependency}`);
            return stubs[dependency];
        });
        factory(...args);
    };
    vm.runInNewContext(code, {...globals, define}, {filename: `${file}.min.js`});
    return exportsobj;
};

module.exports = {loadSource, loadBuild};

// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

'use strict';

/**
 * Loads one of the plugin's AMD modules inside a vm sandbox, either from its ES source
 * (amd/src) or from its Grunt build (amd/build), with the core modules it imports replaced by
 * test doubles. The plugin's own submodules it imports are loaded the same way, from the same
 * side (source or build), so a test exercises the real module graph.
 */

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const PLUGIN = path.resolve(__dirname, '..', '..', '..');
const COMPONENT = 'local_datacurso_heatmap';

/**
 * Path of a plugin module's file, from its AMD name.
 *
 * @param {string} name AMD module name, e.g. 'local_datacurso_heatmap/local/detail_panel/elements'.
 * @param {boolean} build True for the built file, false for the ES source.
 * @return {string} Absolute file path.
 */
const moduleFile = (name, build) => {
    const relative = name.slice(COMPONENT.length + 1);
    if (build) {
        return path.join(PLUGIN, 'amd', 'build', `${relative}.min.js`);
    }
    return path.join(PLUGIN, 'amd', 'src', `${relative}.js`);
};

/**
 * Whether an import names one of this plugin's own modules.
 *
 * @param {string} name AMD module name.
 * @return {boolean} True for local_datacurso_heatmap/*.
 */
const isPluginModule = name => name.startsWith(COMPONENT + '/');

/**
 * Turn the named-import list of an ES import into a destructuring pattern.
 *
 * @param {string} names The text between the braces, e.g. 'getStrings, getString as get'.
 * @return {string} The destructuring pattern, e.g. '{getStrings, getString: get}'.
 */
const destructuring = names => {
    const parts = names.split(',').map(part => part.trim()).filter(part => part !== '');
    const mapped = parts.map(part => part.replace(/^(\w+)\s+as\s+(\w+)$/, '$1: $2'));
    return `{${mapped.join(', ')}}`;
};

/**
 * Rewrite one ES module's source into a script the sandbox can run: imports become calls to
 * `__import()`, exports become properties of `__exports`.
 *
 * @param {string} source ES module source.
 * @return {string} Script body.
 */
const transform = source => {
    const exported = [];
    let code = source.replace(/^import\s+\{([^}]*)\}\s+from\s+'([^']+)';$/gm,
        (match, names, from) => `const ${destructuring(names)} = __import('${from}');`);
    code = code.replace(/^import\s+(\w+)\s+from\s+'([^']+)';$/gm,
        (match, local, from) => `const ${local} = __import('${from}').default;`);
    code = code.replace(/^export\s+const\s+(\w+)/gm, (match, name) => {
        exported.push(name);
        return `const ${name}`;
    });
    code = code.replace(/^export\s+default\s+/m, '__exports.default = ');
    const assignments = exported.map(name => `__exports.${name} = ${name};`);
    return `${code}\n${assignments.join('\n')}`;
};

/**
 * Create a module loader bound to one sandbox context.
 *
 * @param {Object} globals Globals for the sandbox (document, CustomEvent, ...).
 * @param {Object<string, Object>} stubs Test doubles keyed by AMD name (e.g. 'core/str').
 * @param {boolean} build True to load the Grunt build, false for the ES source.
 * @return {function(string): Object} Loads a module by AMD name and returns its exports.
 */
const createLoader = (globals, stubs, build) => {
    const context = vm.createContext(Object.assign({console}, globals));
    const cache = new Map();

    const resolve = name => {
        if (Object.prototype.hasOwnProperty.call(stubs, name)) {
            return stubs[name];
        }
        if (!isPluginModule(name)) {
            throw new Error(`No test double for '${name}'`);
        }
        return load(name);
    };

    const loadSource = name => {
        const exportsobj = {};
        cache.set(name, exportsobj);
        const script = `(function(__import, __exports) {\n${transform(fs.readFileSync(moduleFile(name, false), 'utf8'))}\n})`;
        const factory = vm.runInContext(script, context, {filename: moduleFile(name, false)});
        factory(resolve, exportsobj);
        return exportsobj;
    };

    const loadBuild = name => {
        const exportsobj = {};
        cache.set(name, exportsobj);
        let definition = null;
        context.define = (defined, dependencies, factory) => {
            definition = {defined, dependencies, factory};
        };
        vm.runInContext(fs.readFileSync(moduleFile(name, true), 'utf8'), context, {filename: moduleFile(name, true)});
        if (!definition || definition.defined !== name) {
            throw new Error(`${name} did not define itself`);
        }
        const args = definition.dependencies.map(dependency => {
            if (dependency === 'exports') {
                return exportsobj;
            }
            return resolve(dependency);
        });
        const returned = definition.factory(...args);
        if (returned) {
            Object.assign(exportsobj, returned);
        }
        return exportsobj;
    };

    const load = name => {
        if (cache.has(name)) {
            return cache.get(name);
        }
        if (build) {
            return loadBuild(name);
        }
        return loadSource(name);
    };

    return load;
};

/**
 * The AMD names a built module depends on, as Grunt wrote them.
 *
 * @param {string} name AMD module name.
 * @return {string[]} Its dependency list.
 */
const buildDependencies = name => {
    let dependencies = null;
    vm.runInNewContext(fs.readFileSync(moduleFile(name, true), 'utf8'), {
        define(defined, deps) {
            dependencies = deps;
        },
    });
    return dependencies;
};

/**
 * A `core/str` test double. `getString`/`getStrings` answer from the given language pack exactly
 * like Moodle does without a parameter (the raw string) and record every request they get.
 *
 * @param {Object<string, string>} pack Strings keyed by '<key>' of local_datacurso_heatmap.
 * @return {{getString: Function, getStrings: Function, requests: Object[]}} The double.
 */
const coreStrStub = pack => {
    const requests = [];
    const lookup = ({key, component}) => {
        requests.push({key, component});
        if (component !== COMPONENT || !Object.prototype.hasOwnProperty.call(pack, key)) {
            return `[[${key},${component}]]`;
        }
        return pack[key];
    };
    return {
        requests,
        getString: async(key, component) => lookup({key, component}),
        getStrings: async list => list.map(lookup),
    };
};

/**
 * Read the single-quoted strings of one of the plugin's language files, as get_string() returns
 * them without a parameter (placeholders left as they are).
 *
 * @param {string} lang Language code, 'en' or 'es'.
 * @return {Object<string, string>} Strings keyed by their identifier.
 */
const langPack = lang => {
    const source = fs.readFileSync(path.join(PLUGIN, 'lang', lang, `${COMPONENT}.php`), 'utf8');
    const pattern = /^\$string\['([^']+)'\]\s*=\s*'((?:[^'\\]|\\.)*)';/gm;
    const pack = {};
    for (const match of source.matchAll(pattern)) {
        pack[match[1]] = match[2].replace(/\\(['\\])/g, '$1');
    }
    return pack;
};

/**
 * Wait until every pending promise callback has run.
 *
 * @return {Promise<void>}
 */
const flush = () => new Promise(resolve => setImmediate(resolve));

module.exports = {COMPONENT, PLUGIN, createLoader, buildDependencies, coreStrStub, flush, langPack, transform};

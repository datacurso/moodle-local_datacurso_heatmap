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

/**
 * Loads one of this plugin's AMD modules, with its own dependencies, into a Node vm context.
 *
 * Two forms of the same module can be loaded: the ES source in amd/src (its import and export
 * statements are rewritten into plain assignments) and the grunt build in amd/build (its define()
 * call is answered with the requested dependencies). Core modules such as core/ajax are never
 * loaded: the caller passes stand-ins for them. Only the import and export forms this plugin uses
 * are understood.
 *
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const COMPONENT = 'local_datacurso_heatmap';
const PLUGIN = path.resolve(__dirname, '..', '..', '..');

/**
 * Loads modules of this plugin into one vm context.
 */
class AmdModuleLoader {
    /**
     * @param {Object} context A vm context (from vm.createContext()).
     * @param {Object} stubs Stand-ins for core modules, by module name (e.g. {'core/ajax': {...}}).
     * @param {boolean} built True to load amd/build/*.min.js, false to load amd/src/*.js.
     */
    constructor(context, stubs, built) {
        this.context = context;
        this.stubs = stubs;
        this.built = built;
        this.loaded = new Map();
    }

    /**
     * Load a module of this plugin and return its exports.
     *
     * @param {string} name Module name inside the plugin, e.g. 'tracker' or 'local/tracker/repository'.
     * @return {Object} The module's exports.
     */
    require(name) {
        if (this.loaded.has(name)) {
            return this.loaded.get(name);
        }
        let exported = null;
        if (this.built) {
            exported = this.runBuild(name);
        } else {
            exported = this.runSource(name);
        }
        this.loaded.set(name, exported);
        return exported;
    }

    /**
     * Run a grunt build file, answering its define() call.
     *
     * @param {string} name Module name inside the plugin.
     * @return {Object} The module's exports.
     */
    runBuild(name) {
        const code = fs.readFileSync(path.join(PLUGIN, 'amd', 'build', name + '.min.js'), 'utf8');
        const exported = {};
        this.context.define = (component, dependencies, factory) => {
            const resolved = dependencies.map(dependency => this.resolveBuildDependency(name, dependency, exported));
            factory(...resolved);
        };
        vm.runInContext(code, this.context, {filename: name + '.min.js'});
        delete this.context.define;
        return exported;
    }

    /**
     * The value a build file receives for one of its define() dependencies.
     *
     * @param {string} name Module requesting the dependency.
     * @param {string} dependency Dependency as written in the build.
     * @param {Object} exported The requesting module's own exports object.
     * @return {Object}
     */
    resolveBuildDependency(name, dependency, exported) {
        if (dependency === 'exports') {
            return exported;
        }
        if (dependency.startsWith('.')) {
            const target = path.posix.join(path.posix.dirname(name), dependency);
            return this.require(target);
        }
        if (dependency.startsWith(COMPONENT + '/')) {
            return this.require(dependency.slice(COMPONENT.length + 1));
        }
        return this.stub(dependency);
    }

    /**
     * Run an ES source file after rewriting its imports and exports.
     *
     * @param {string} name Module name inside the plugin.
     * @return {Object} The module's exports.
     */
    runSource(name) {
        const source = fs.readFileSync(path.join(PLUGIN, 'amd', 'src', name + '.js'), 'utf8');
        const exported = {};
        const exportnames = [];
        const rewritten = source
            .replace(/^import\s+(\w+)\s+from\s+'([^']+)';$/gm, (line, local, from) =>
                `const ${local} = __import(${JSON.stringify(from)}).default;`)
            .replace(/^import\s+\{([^}]+)\}\s+from\s+'([^']+)';$/gm, (line, names, from) =>
                `const {${names.replace(/\s+as\s+/g, ': ')}} = __import(${JSON.stringify(from)});`)
            .replace(/^export\s+default\s+/gm, '__exports.default = ')
            .replace(/^export\s+(const|let|class|function)\s+(\w+)/gm, (line, kind, exportname) => {
                exportnames.push(exportname);
                return `${kind} ${exportname}`;
            });
        const assignments = exportnames.map(exportname => `__exports.${exportname} = ${exportname};`).join('\n');
        const wrapped = `(function(__import, __exports) {\n${rewritten}\n${assignments}\n})`;
        const run = vm.runInContext(wrapped, this.context, {filename: name + '.js'});
        run(dependency => this.resolveSourceImport(name, dependency), exported);
        return exported;
    }

    /**
     * The ES module namespace a source file receives for one of its imports.
     *
     * @param {string} name Module requesting the import.
     * @param {string} dependency Import specifier as written in the source.
     * @return {Object}
     */
    resolveSourceImport(name, dependency) {
        if (dependency.startsWith('.')) {
            return this.require(path.posix.join(path.posix.dirname(name), dependency));
        }
        const stub = this.stub(dependency);
        return {...stub, default: stub};
    }

    /**
     * The stand-in for a core module.
     *
     * @param {string} dependency Module name.
     * @return {Object}
     */
    stub(dependency) {
        if (!Object.prototype.hasOwnProperty.call(this.stubs, dependency)) {
            throw new Error('No stand-in for ' + dependency);
        }
        return this.stubs[dependency];
    }
}

module.exports = {AmdModuleLoader};

// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.

/**
 * The report's web service repository: each call goes through core/ajax with the method name and
 * arguments its external function declares in db/services.php.
 * Run: node --test tests/js/report_repository_test.cjs
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const pluginroot = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(pluginroot, 'amd/src/local/report/repository.js'), 'utf8');
const runtime = fs.readFileSync(path.join(pluginroot, 'amd/build/local/report/repository.min.js'), 'utf8');
const services = fs.readFileSync(path.join(pluginroot, 'db/services.php'), 'utf8');

/**
 * Load the repository with a fake core/ajax that records every request.
 *
 * @param {boolean} amd Whether to load the AMD build instead of the ES source.
 * @return {{repository: Object, requests: Array}}
 */
const load = amd => {
    const requests = [];
    const fetchMany = calls => {
        requests.push(...JSON.parse(JSON.stringify(calls)));
        return calls.map(call => Promise.resolve({answered: call.methodname}));
    };
    const context = {};
    if (amd) {
        let repository;
        context.define = (name, dependencies, factory) => {
            assert.equal(name, 'local_datacurso_heatmap/local/report/repository');
            assert.deepEqual(Array.from(dependencies), ['exports', 'core/ajax']);
            const exportsobj = {};
            repository = factory(exportsobj, {call: fetchMany}) || exportsobj;
        };
        vm.runInNewContext(runtime, context, {filename: 'repository.min.js'});
        return {repository, requests};
    }
    context.fetchMany = fetchMany;
    vm.createContext(context);
    const code = source.replace(/^import [^;]+;$/gm, '').replace(/^export const /gm, 'const ');
    vm.runInContext(code + '\nthis.module = {requestRefresh, getRefreshStatus, getSnapshotStatus};', context);
    return {repository: context.module, requests};
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    test(`${implementation}: requestRefresh calls the refresh function for one course`, async() => {
        const {repository, requests} = load(amd);
        const answer = await repository.requestRefresh(2);
        assert.deepEqual(requests, [{methodname: 'local_datacurso_heatmap_request_refresh', args: {courseid: 2}}]);
        assert.deepEqual({...answer}, {answered: 'local_datacurso_heatmap_request_refresh'});
    });

    test(`${implementation}: getRefreshStatus sends the course and the page groups`, async() => {
        const {repository, requests} = load(amd);
        await repository.getRefreshStatus(2, [7, 9]);
        assert.deepEqual(requests, [{methodname: 'local_datacurso_heatmap_get_refresh_status', args: {courseid: 2, groupids: [7, 9]}}]);
    });

    test(`${implementation}: getSnapshotStatus sends course, group, page time and keys`, async() => {
        const {repository, requests} = load(amd);
        await repository.getSnapshotStatus(2, 5, 1700000000, ['matrix:last30']);
        assert.deepEqual(requests, [{
            methodname: 'local_datacurso_heatmap_get_snapshot_status',
            args: {courseid: 2, groupid: 5, since: 1700000000, keys: ['matrix:last30']},
        }]);
    });
}

test('every method the repository calls is declared in db/services.php for ajax', () => {
    const methods = [...source.matchAll(/methodname: '([a-z_]+)'/g)].map(match => match[1]);
    assert.equal(methods.length, 3);
    for (const method of methods) {
        const start = services.indexOf(`'${method}' => [`);
        assert.ok(start > -1, `${method} is declared`);
        const declaration = services.slice(start, services.indexOf('],', start));
        assert.match(declaration, /'ajax' => true/, `${method} is callable from core/ajax`);
    }
});

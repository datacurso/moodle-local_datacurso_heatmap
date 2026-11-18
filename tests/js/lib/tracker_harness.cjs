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
 * Shared harness of the browser tracker tests: a fake page, a stand-in for core/ajax that behaves
 * like it over the harness fetch, and helpers to read what the tracker sent.
 *
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const vm = require('node:vm');
const {webcrypto} = require('node:crypto');
const {AmdModuleLoader} = require('./amd_module_loader.cjs');

const WWWROOT = 'https://lms.example';
const METHOD = 'local_datacurso_heatmap_save_visits';
const SERVICE = WWWROOT + '/lib/ajax/service.php?sesskey=test-key&info=' + METHOD + '&nosessionupdate=true';

/**
 * What lib/ajax/service.php answers for one call.
 *
 * @param {Object|null} exception Exception of a failed call, or null for success.
 * @param {number} status HTTP status.
 * @return {Object} A fetch() response.
 */
const serviceAnswer = (exception = null, status = 200) => ({
    ok: status >= 200 && status < 300,
    status,
    json: async () => (exception ? [{error: true, exception}] : [{error: false, data: {accepted: 1}}]),
});

function harness(code = null, amd = false) {
    let now = 0;
    const requests = [];
    const beacons = [];
    const ajaxcalls = [];
    const timers = [];
    const listeners = new Map();
    const listen = (target, name, fn) => {
        const key = target + ':' + name;
        listeners.set(key, [...(listeners.get(key) || []), fn]);
    };
    // Frustration detection only ever looks inside '#region-main'. Its `contains()` is
    // exposed on the harness (`h.regionEl.contains`) so a test can simulate a click landing
    // outside the activity content region.
    const regionEl = {contains: () => true};
    const document = {
        visibilityState: 'visible',
        hasFocus: () => true,
        documentElement: {scrollHeight: 2000, clientHeight: 1000, scrollTop: 0},
        scrollingElement: {scrollHeight: 2000, clientHeight: 1000, scrollTop: 0},
        addEventListener: (name, fn) => listen('document', name, fn),
        querySelector: selector => (selector === '#region-main' ? regionEl : null),
    };
    const window = {
        innerHeight: 1000,
        addEventListener: (name, fn) => listen('window', name, fn),
        setInterval: fn => timers.push(fn),
    };
    window.self = window;
    window.top = window;
    const context = {
        document, window, URLSearchParams, Blob, crypto: webcrypto,
        performance: {now: () => now},
        navigator: {sendBeacon: (url, body) => {beacons.push({url, body}); return true;}},
        fetch: async (url, options) => {
            requests.push({url, options});
            return serviceAnswer();
        },
        setInterval: fn => timers.push(fn),
        setTimeout: fn => fn(),
        console,
    };
    const coreconfig = {wwwroot: WWWROOT, sesskey: 'test-key'};
    // A stand-in for core/ajax that behaves like it: one POST of the JSON call list to
    // lib/ajax/service.php (through the harness fetch), a rejection with the server's exception,
    // and a redirect to the login page on "service requires login" unless nosessionupdate is set.
    const coreajax = {
        call: (calls, async = true, loginrequired = true, nosessionupdate = false) => {
            ajaxcalls.push({calls, loginrequired, nosessionupdate});
            const info = calls.map(call => call.methodname).sort().join();
            const url = WWWROOT + '/lib/ajax/service.php?sesskey=' + coreconfig.sesskey + '&info=' + info +
                (nosessionupdate ? '&nosessionupdate=true' : '');
            const body = JSON.stringify(calls.map((call, index) => ({index, methodname: call.methodname, args: call.args})));
            const answer = (async () => {
                const response = await context.fetch(url, {method: 'POST', body, headers: {'Content-Type': 'application/json'}});
                const responses = await response.json();
                if (!Array.isArray(responses)) {
                    throw responses;
                }
                if (responses[0].error) {
                    if (responses[0].exception.errorcode === 'servicerequireslogin' && !nosessionupdate) {
                        window.location = '/login/index.php';
                        return new Promise(() => null);
                    }
                    throw responses[0].exception;
                }
                return responses[0].data;
            })();
            return [answer];
        },
    };
    vm.createContext(context);
    const loader = new AmdModuleLoader(context, {'core/ajax': coreajax, 'core/config': coreconfig}, amd);
    context.module = loader.require('tracker');
    const init = (overrides = {}) => context.module.init({
        courseid: 2, cmid: 0, sesskey: 'test-key',
        ...overrides,
    });
    const event = (target, name, value = {}) => (listeners.get(target + ':' + name) || []).forEach(fn => fn(value));
    // The tracker only runs on one activity's own page now (server-injected cmid), so a
    // click is always attributed to that page's cmid. An optional fake `target` element (see
    // `fakeElement()` below) exercises the rage/dead-click detection; existing calls with no
    // target are unaffected (`handleFrustrationClick` no-ops on an undefined target).
    const click = target => event('document', 'click', {target});
    const tick = async milliseconds => {
        now += milliseconds;
        for (const timer of timers) {timer();}
        await new Promise(resolve => setImmediate(resolve));
    };
    // The call list of one request, as lib/ajax/service.php reads it.
    const payload = index => JSON.parse(requests[index].options.body);
    // Every summary sent by fetch, in order; `visits(i)` reads one request's list.
    const visits = index => JSON.parse(payload(index)[0].args.visits);
    const allVisits = () => requests.flatMap((request, index) => visits(index));
    const beaconVisits = index => JSON.parse(JSON.parse(beacons[index].body)[0].args.visits);
    // Frustration readings across every sent summary, each tagged with its summary's cmid.
    const readings = () => allVisits().flatMap(v => (v.frustration || []).map(r => ({...r, cmid: v.cmid})));
    const scrollTo = top => {
        document.scrollingElement.scrollTop = top;
        event('document', 'scroll');
    };
    return {
        context, document, regionEl, requests, beacons, ajaxcalls, timers, init, event, click, tick,
        payload, visits, allVisits, beaconVisits, readings, scrollTo,
    };
}

/**
 * Build a minimal fake DOM element sufficient for tracker.js's own tag/attribute/ancestor-walk
 * classification logic (no real DOM/jsdom involved, matching this plugin's existing Node test
 * convention).
 *
 * @param {string} tagName e.g. 'p', 'a', 'button'.
 * @param {Object} attrs Attribute map, e.g. {href: '#', role: 'button'}.
 * @param {Object|null} parent Parent fake element, or null for a root node.
 * @return {Object}
 */
function fakeElement(tagName, attrs = {}, parent = null) {
    return {
        tagName,
        parentElement: parent,
        getAttribute: name => (Object.prototype.hasOwnProperty.call(attrs, name) ? attrs[name] : null),
    };
}


const sum = (list, key) => list.reduce((total, item) => total + item[key], 0);

/**
 * A minimal in-memory stand-in for window.localStorage.
 *
 * @param {Map} map Backing entries, shareable between two harnesses to model two page visits.
 * @return {Object}
 */
function fakeStorage(map = new Map()) {
    return {
        map,
        get length() {
            return map.size;
        },
        key: index => [...map.keys()][index] ?? null,
        getItem: key => (map.has(key) ? map.get(key) : null),
        setItem: (key, value) => map.set(key, String(value)),
        removeItem: key => map.delete(key),
    };
}

const offlineFetch = h => async (url, options) => {
    h.requests.push({url, options});
    throw new Error('offline');
};

// Every behaviour test runs against the ES source and against the grunt build.
const VARIANTS = [['source', null, false], ['distribution', null, true]];

module.exports = {
    WWWROOT, METHOD, SERVICE, VARIANTS, serviceAnswer, harness, fakeElement, sum, fakeStorage, offlineFetch,
};

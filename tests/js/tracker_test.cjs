/* Unit tests for the browser tracker, using only the Node standard library. */
// Cases: MDL-UNIT-015, MDL-UNIT-016, MDL-UNIT-017, MDL-UNIT-018, MDL-UNIT-019.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {webcrypto} = require('node:crypto');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/tracker.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/tracker.min.js'), 'utf8');

test('amd/build is a real grunt/rollup AMD build of amd/src, not a hand-generated stand-in', () => {
    // amd/build is now produced by Moodle's own `grunt amd` (rollup + terser), so it is genuinely
    // minified and no longer a byte-for-byte, line-for-line wrap of the source the way the old
    // hand-written tools/gen_amd_build.cjs produced -- there is nothing left here to usefully
    // compare source and runtime line by line. The exhaustive `distribution:` behavioural tests
    // below (running the actual built file through this same harness) are the real regression net
    // that the build still behaves identically to the source; this test only checks the build
    // artifact's own shape.
    assert.match(runtime, /^define\("local_datacurso_heatmap\/tracker",\["exports"\]/);
    assert.ok(runtime.length < source.length, 'a real minified build must be smaller than its source');
    assert.match(runtime, /sourceMappingURL=tracker\.min\.js\.map/);
});

function harness(code = source, amd = false) {
    let now = 0;
    const requests = [];
    const beacons = [];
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
            return {ok: true, status: 200, json: async () => ({success: true})};
        },
        setInterval: fn => timers.push(fn),
        setTimeout: fn => fn(),
        console,
    };
    if (amd) {
        // Grunt's real AMD build (rollup, exports-interop) calls the factory with an `exports`
        // object as its first argument and mutates it, rather than returning the exports object
        // the way the module's own source-level `export` statements might suggest --
        // `define("local_datacurso_heatmap/tracker", ["exports"], function(_exports) {...})`.
        context.define = (name, dependencies, factory) => {
            const exportsobj = {};
            context.module = factory(exportsobj) || exportsobj;
        };
    }
    vm.createContext(context);
    vm.runInContext(amd ? code : code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
    const init = (overrides = {}) => context.module.init({
        courseid: 2, cmid: 0, sesskey: 'test-key', endpoint: '/local/datacurso_heatmap/ajax/save_batch.php',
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
    // Every summary sent by fetch, in order; `visits(i)` reads one request's list.
    const visits = index => JSON.parse(requests[index].options.body.get('visits'));
    const allVisits = () => requests.flatMap((request, index) => visits(index));
    const beaconVisits = index => JSON.parse(beacons[index].body.get('visits'));
    // Frustration readings across every sent summary, each tagged with its summary's cmid.
    const readings = () => allVisits().flatMap(v => (v.frustration || []).map(r => ({...r, cmid: v.cmid})));
    const scrollTo = top => {
        document.scrollingElement.scrollTop = top;
        event('document', 'scroll');
    };
    return {
        context, document, regionEl, requests, beacons, timers, init, event, click, tick,
        visits, allVisits, beaconVisits, readings, scrollTo,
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

for (const [name, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    test(name + ': sends one visit summary with the activity, visit id and session key, and no clicks', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11}); h.click(); h.click(); h.click();
        assert.equal(h.requests.length, 0);
        await h.tick(60000);
        assert.equal(h.requests.length, 1);
        const body = h.requests[0].options.body;
        assert.equal(body.get('sesskey'), 'test-key');
        assert.equal(body.has('userid'), false);
        assert.equal(body.has('events'), false, 'the per-gesture event list is gone');
        const visits = h.visits(0);
        assert.equal(visits.length, 1);
        assert.match(visits[0].visitid, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        assert.equal(visits[0].seq, 1);
        assert.equal(visits[0].cmid, 11);
        assert.equal(visits[0].seconds, 30);
        assert.equal(visits[0].scroll, null);
        assert.doesNotMatch(body.get('visits'), /click/);
    });

    test(name + ': a book chapter page sends its chapter; other pages send none', async () => {
        const book = harness(code, amd);
        book.init({cmid: 11, chapterid: 5});
        await book.tick(60000);
        assert.equal(book.visits(0)[0].chapterid, 5);

        const page = harness(code, amd);
        page.init({cmid: 12, chapterid: 0});
        await page.tick(60000);
        assert.equal('chapterid' in page.visits(0)[0], false);
    });

    test(name + ': a stored book chapter summary keeps its chapter on the next visit', async () => {
        const map = new Map();
        const first = harness(code, amd);
        first.context.window.localStorage = fakeStorage(map);
        first.context.navigator.onLine = false;
        first.context.fetch = offlineFetch(first);
        first.init({cmid: 11, chapterid: 5, userid: 5});
        await first.tick(20000);
        first.event('window', 'pagehide');

        const next = harness(code, amd);
        next.context.window.localStorage = fakeStorage(map);
        next.init({cmid: 12, userid: 5});
        await new Promise(resolve => setImmediate(resolve));
        assert.deepEqual(next.visits(0).map(v => [v.cmid, v.chapterid]), [[11, 5]]);
    });

    test(name + ': the course page (no cmid) is summarised without an activity', async () => {
        const h = harness(code, amd);
        h.init({cmid: 0});
        await h.tick(60000);
        assert.equal(h.visits(0)[0].cmid, null);
    });

    test(name + ': hidden page sends a keepalive request and excludes hidden time', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        h.scrollTo(1000);
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        assert.equal(h.requests.length, 1);
        assert.equal(h.requests[0].options.keepalive, true);
        assert.equal(h.visits(0)[0].scroll, 100);
        h.event('window', 'pagehide');
        assert.equal(h.requests.length, 1, 'lifecycle signals do not repeat an exit request');
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
        assert.equal(h.beacons.length, 0);
    });

    test(name + ': idle time is bounded to 30 seconds without interactions', async () => {
        const h = harness(code, amd);
        h.init();
        await h.tick(20000);
        await h.tick(20000);
        assert.equal(sum(h.allVisits(), 'seconds'), 30);
    });

    test(name + ': moving the mouse counts as activity, so reading without clicking keeps time', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        for (let i = 0; i < 6; i++) {
            await h.tick(10000);
            h.event('document', 'mousemove');
        }
        assert.equal(sum(h.allVisits(), 'seconds'), 60, 'the default 30-second idle timeout never cut in');
    });

    test(name + ': mouse movement is throttled and never sends anything by itself', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['scroll']});
        for (let i = 0; i < 500; i++) {
            h.event('document', 'mousemove');
        }
        await h.tick(20000);
        assert.equal(h.requests.length, 0);
    });

    test(name + ': mouse movement on a hidden page does not resume time', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        h.event('document', 'mousemove');
        await h.tick(20000);
        assert.equal(sum(h.allVisits(), 'seconds'), 0);
    });

    test(name + ': accumulated time is capped at 3600 seconds', async () => {
        const h = harness(code, amd);
        // A large idle timeout means a long, unexplained gap between sends (e.g. a background tab
        // whose timers were throttled for hours) is not itself reduced by the idle cap; only the
        // 3600-second safety cap in accrue() bounds the reported value.
        h.init({idle: 10 * 3600 * 1000});
        await h.tick(2 * 3600 * 1000);
        assert.equal(h.allVisits().length, 1);
        assert.equal(h.allVisits()[0].seconds, 3600);
    });

    test(name + ': scroll is a bounded page maximum and not a per-pixel reading', async () => {
        const h = harness(code, amd);
        h.init();
        for (let i = 0; i < 100; i++) {
            h.scrollTo(1000);
        }
        await h.tick(20000);
        const visits = h.visits(0);
        assert.equal(visits.length, 1);
        assert.equal(visits[0].scroll, 100);
        assert.equal(visits[0].cmid, null);
    });

    test(name + ': scroll is only reported again once it grows', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        h.scrollTo(500);
        await h.tick(20000);
        h.scrollTo(200);
        await h.tick(20000);
        h.scrollTo(1000);
        await h.tick(20000);
        assert.deepEqual(h.allVisits().map(v => v.scroll), [75, null, 100]);
    });

    test(name + ': a page that fits the viewport counts as fully read without any scroll', async () => {
        const h = harness(code, amd);
        h.document.scrollingElement.scrollHeight = 800;
        h.init({cmid: 11});
        await h.tick(20000);
        assert.equal(h.visits(0)[0].scroll, 100);
    });

    test(name + ': a page that only fits the viewport after loading counts as fully read', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        h.document.scrollingElement.scrollHeight = 900;
        h.event('window', 'load');
        await h.tick(20000);
        assert.deepEqual(h.allVisits().map(v => v.scroll), [100]);
    });

    test(name + ': a page that fits the viewport, opened in a background tab, counts as fully read once shown', async () => {
        const h = harness(code, amd);
        h.document.scrollingElement.scrollHeight = 800;
        h.document.visibilityState = 'hidden';
        h.init({cmid: 11});
        h.document.visibilityState = 'visible';
        h.event('document', 'visibilitychange');
        await h.tick(20000);
        assert.ok(h.allVisits().some(v => v.scroll === 100), 'the full-view reading is sent');
    });

    test(name + ': a page that fits the viewport, opened in an unfocused window, counts as fully read once focused', async () => {
        const h = harness(code, amd);
        h.document.scrollingElement.scrollHeight = 800;
        h.document.hasFocus = () => false;
        h.init({cmid: 11});
        h.document.hasFocus = () => true;
        h.event('window', 'focus');
        await h.tick(20000);
        assert.ok(h.allVisits().some(v => v.scroll === 100), 'the full-view reading is sent');
    });

    test(name + ': a long page that is never scrolled sends no scroll reading', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        await h.tick(20000);
        assert.ok(h.allVisits().every(v => v.scroll === null));
    });

    test(name + ': a failed send is retried unchanged and new time goes into a new segment', async () => {
        const h = harness(code, amd);
        h.context.fetch = async (url, options) => {h.requests.push({url, options}); throw new Error('offline');};
        h.init({cmid: 11});
        await h.tick(20000);
        await h.tick(20000);
        const [first, second] = [h.visits(0), h.visits(1)];
        assert.deepEqual(first, [{visitid: first[0].visitid, seq: 1, cmid: 11, seconds: 20, scroll: null}]);
        assert.deepEqual(second[0], first[0], 'a transmitted segment is frozen and resent as is');
        assert.deepEqual(second.slice(1).map(v => [v.seq, v.seconds]), [[2, 10]]);
    });

    test(name + ': pending segments stay bounded while the network keeps failing', async () => {
        const h = harness(code, amd);
        h.context.fetch = async (url, options) => {h.requests.push({url, options}); throw new Error('offline');};
        h.init({cmid: 11, idle: 10 * 3600 * 1000});
        for (let i = 0; i < 40; i++) {
            await h.tick(20000);
        }
        assert.ok(h.requests.every((request, index) => h.visits(index).length <= 20));
        assert.ok(h.requests.every(request => request.options.body.toString().length <= 32768));
    });

    test(name + ': leaving the page sends every pending segment in one request, by beacon when keepalive fails', async () => {
        const h = harness(code, amd);
        h.context.fetch = async (url, options) => {h.requests.push({url, options}); throw new Error('offline');};
        h.init({cmid: 11});
        for (let i = 0; i < 5; i++) {
            h.event('document', 'pointerdown');
            await h.tick(20000);
        }
        h.event('window', 'pagehide');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(h.beacons.length, 1);
        assert.deepEqual(h.beaconVisits(0).map(v => v.seq), [1, 2, 3, 4, 5]);
    });

    test(name + ': does not initialize twice or inside an iframe', () => {
        const h = harness(code, amd);
        h.context.window.top = {};
        h.init();
        assert.equal(h.timers.length, 0);
        h.context.window.top = h.context.window;
        h.init(); h.init();
        assert.equal(h.timers.length, 1);
    });

    test(name + ': leaving the page sends a same-origin keepalive request', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        h.scrollTo(1000);
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(h.requests.length, 1);
        assert.equal(h.requests[0].options.keepalive, true);
        assert.equal(h.requests[0].options.credentials, 'same-origin');
        assert.equal(h.beacons.length, 0);
    });

    test(name + ': a forbidden response stops tracking rather than retrying forever', async () => {
        const h = harness(code, amd);
        h.context.fetch = async (url, options) => {
            h.requests.push({url, options});
            return {ok: false, status: 403};
        };
        h.init({cmid: 11});
        await h.tick(20000);
        h.scrollTo(1000);
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
    });

    test(name + ': a configured send interval overrides the default 60-second tick', async () => {
        const h = harness(code, amd);
        h.init({interval: 5000, cmid: 11});
        await h.tick(5000);
        assert.equal(h.requests.length, 1);
    });

    test(name + ': a configured idle timeout overrides the default 30-second cap', async () => {
        const h = harness(code, amd);
        h.init({idle: 5000});
        await h.tick(20000);
        await h.tick(20000);
        assert.equal(sum(h.allVisits(), 'seconds'), 5);
    });

    test(name + ': an out-of-range configured interval falls back to the default constant', async () => {
        const h = harness(code, amd);
        h.init({interval: 0, cmid: 11});
        await h.tick(20000);
        assert.equal(h.requests.length, 1, 'the default 60-second interval, not an infinite/zero one, must still fire');
    });

    test(name + ': a disabled type is never reported', async () => {
        const h = harness(code, amd);
        h.init({types: ['time'], cmid: 11});
        h.scrollTo(1000);
        await h.tick(20000);
        assert.equal(h.requests.length, 1, 'time is still tracked, so the backup send still happens');
        assert.equal(h.visits(0)[0].scroll, null, 'scroll is disabled and must not appear');
        const s = harness(code, amd);
        s.init({types: ['scroll'], cmid: 11});
        await s.tick(20000);
        assert.equal(s.requests.length, 0, 'time is disabled and nothing else was measured');
    });

    test(name + ': disabling all types stops the tracker from sending anything', async () => {
        const h = harness(code, amd);
        h.init({types: [], cmid: 11});
        h.click();
        for (let i = 0; i < 100; i++) {
            h.scrollTo(1000);
        }
        await h.tick(20000);
        await h.tick(20000);
        assert.equal(h.requests.length, 0);
    });

    test(name + ': an exit while a backup send is in flight resends the same segments for server deduplication', async () => {
        const h = harness(code, amd);
        const answers = [];
        h.context.fetch = (url, options) => {
            h.requests.push({url, options});
            return new Promise(resolve => answers.push(resolve));
        };
        h.init({cmid: 11});
        await h.tick(20000);
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        assert.equal(h.requests.length, 2);
        assert.equal(h.requests[1].options.keepalive, true);
        assert.deepEqual(h.visits(1), h.visits(0));
        h.event('window', 'pagehide');
        assert.equal(h.requests.length, 2, 'lifecycle signals do not repeat an exit request');
        answers.forEach(resolve => resolve({ok: true, status: 200, json: async () => ({success: true})}));
        await new Promise(resolve => setImmediate(resolve));
        await h.tick(20000);
        assert.equal(h.requests.length, 2);
    });

    // --- Unsent summaries kept in the browser (closing the tab offline) ----------------

    test(name + ': a summary left unsent when the tab closed offline is sent on the next visit', async () => {
        const map = new Map();
        const first = harness(code, amd);
        first.context.window.localStorage = fakeStorage(map);
        first.context.navigator.onLine = false;
        first.context.fetch = offlineFetch(first);
        first.init({cmid: 11, userid: 5});
        await first.tick(20000);
        first.scrollTo(1000);
        first.event('window', 'pagehide');
        assert.equal(first.beacons.length, 0, 'no beacon is wasted while the browser is offline');
        assert.equal(map.size, 1);

        const next = harness(code, amd);
        next.context.window.localStorage = fakeStorage(map);
        next.init({cmid: 12, userid: 5});
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(next.requests.length, 1, 'sent right away on the next visit');
        const sent = next.visits(0);
        assert.deepEqual(sent.map(v => [v.cmid, v.seq, v.seconds, v.scroll]), [[11, 1, 20, null], [11, 2, 0, 100]]);
        assert.equal(sent[0].visitid, first.visits(0)[0].visitid, 'the same visit id, so the server stores it once');
        assert.equal(map.size, 0, 'acknowledged summaries leave the browser');
    });

    test(name + ': an acknowledged summary is not kept in the browser', async () => {
        const map = new Map();
        const h = harness(code, amd);
        h.context.window.localStorage = fakeStorage(map);
        h.init({cmid: 11, userid: 5});
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
        assert.equal(map.size, 0);
    });

    test(name + ': an acknowledged exit summary leaves nothing stored and is not sent again', async () => {
        // Case: MDL-UNIT-018.
        const map = new Map();
        const h = harness(code, amd);
        h.context.window.localStorage = fakeStorage(map);
        h.init({cmid: 11, userid: 5});
        h.scrollTo(1000);
        h.event('window', 'pagehide');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(h.requests.length, 1);
        assert.equal(map.size, 0);

        const next = harness(code, amd);
        next.context.window.localStorage = fakeStorage(map);
        next.init({cmid: 12, userid: 5});
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(next.requests.length, 0, 'a summary the site stored is not sent twice');
    });

    for (const [label, status, payload] of [
        ['retry later', 429, {success: false, errorcode: 'retrylater'}],
        ['save failed', 500, {success: false}],
    ]) {
        test(name + ': an exit summary the site rejects with "' + label + '" stays stored for the next visit', async () => {
            // Case: MDL-UNIT-018.
            const map = new Map();
            const first = harness(code, amd);
            first.context.window.localStorage = fakeStorage(map);
            first.context.fetch = async (url, options) => {
                first.requests.push({url, options});
                return {ok: false, status, json: async () => payload};
            };
            first.init({cmid: 11, userid: 5});
            first.scrollTo(1000);
            first.event('window', 'pagehide');
            await new Promise(resolve => setImmediate(resolve));
            assert.equal(map.size, 1, 'the rejected summary is still stored');

            const next = harness(code, amd);
            next.context.window.localStorage = fakeStorage(map);
            next.init({cmid: 12, userid: 5});
            await new Promise(resolve => setImmediate(resolve));
            assert.equal(next.requests.length, 1, 'sent again on the next visit');
            assert.deepEqual(next.visits(0).map(v => [v.cmid, v.scroll]), [[11, 100]]);
            assert.equal(map.size, 0, 'once acknowledged it leaves the browser');
        });
    }

    test(name + ': stored summaries of another student or course are never sent', async () => {
        const map = new Map();
        const first = harness(code, amd);
        first.context.window.localStorage = fakeStorage(map);
        first.context.fetch = offlineFetch(first);
        first.init({cmid: 11, userid: 5, courseid: 2});
        await first.tick(20000);
        for (const overrides of [{userid: 6, courseid: 2}, {userid: 5, courseid: 3}]) {
            const other = harness(code, amd);
            other.context.window.localStorage = fakeStorage(map);
            other.init({cmid: 11, ...overrides});
            await new Promise(resolve => setImmediate(resolve));
            assert.equal(other.requests.length, 0);
        }
        assert.equal(map.size, 1);
    });

    test(name + ': stored summaries older than seven days are dropped, not sent', async () => {
        const map = new Map();
        map.set('local_datacurso_heatmap/pending/5/2/cccccccc-cccc-4ccc-8ccc-000000000001', JSON.stringify({
            updated: Date.now() - 8 * 24 * 3600 * 1000,
            segments: [{visitid: 'cccccccc-cccc-4ccc-8ccc-000000000001', seq: 1, cmid: 11, seconds: 5, scroll: null, sent: true}],
        }));
        const h = harness(code, amd);
        h.context.window.localStorage = fakeStorage(map);
        h.init({cmid: 11, userid: 5});
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(h.requests.length, 0);
        assert.equal(map.size, 0);
    });

    test(name + ': a malformed stored entry is dropped without breaking tracking', async () => {
        const map = new Map([['local_datacurso_heatmap/pending/5/2/x', '{not json']]);
        const h = harness(code, amd);
        h.context.window.localStorage = fakeStorage(map);
        h.init({cmid: 11, userid: 5});
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
        assert.equal(map.size, 0);
    });

    test(name + ': browser storage that throws never stops tracking', async () => {
        const h = harness(code, amd);
        const fail = () => {
            throw new Error('SecurityError');
        };
        h.context.window.localStorage = {length: 0, key: fail, getItem: fail, setItem: fail, removeItem: fail};
        h.init({cmid: 11, userid: 5});
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
    });

    test(name + ': without a user id nothing is written to browser storage', async () => {
        const map = new Map();
        const h = harness(code, amd);
        h.context.window.localStorage = fakeStorage(map);
        h.context.fetch = offlineFetch(h);
        h.init({cmid: 11});
        await h.tick(20000);
        assert.equal(map.size, 0);
    });

    // --- Frustration capture (rage/dead clicks) --------------------------------------

    test(name + ': without the "frustration" type no click listener exists at all', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['scroll', 'time']});
        h.click(fakeElement('p'));
        h.click(fakeElement('p'));
        h.click(fakeElement('p'));
        await h.tick(60000);
        assert.equal(h.readings().length, 0);
        assert.ok(h.allVisits().every(v => !('frustration' in v)));
    });

    test(name + ': 3 clicks under 1 second on the same non-interactive element is one rageclick', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['scroll', 'time', 'frustration']});
        const target = fakeElement('p');
        h.click(target); h.click(target); h.click(target);
        await h.tick(60000);
        const rage = h.readings().filter(e => e.event_type === 'rageclick');
        assert.equal(rage.length, 1, 'exactly one rageclick per burst, not one per click');
        assert.equal(rage[0].value, 3);
        assert.equal(rage[0].element_kind, 'text');
        assert.equal(rage[0].cmid, 11);
    });

    test(name + ': fewer than 3 clicks on an element that looks clickable are dead clicks, not rage', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('a');
        h.click(target); h.click(target);
        await h.tick(60000);
        const dead = h.readings().filter(e => e.event_type === 'deadclick');
        assert.equal(dead.length, 2);
        assert.ok(dead.every(e => e.element_kind === 'link' && e.value === 1));
        assert.equal(h.readings().filter(e => e.event_type === 'rageclick').length, 0);
    });

    // Case: MDL-UNIT-017.
    test(name + ': a click on plain text or an image without a link is not an unanswered click', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        h.click(fakeElement('p'));
        h.click(fakeElement('img'));
        h.click(fakeElement('span', {}, fakeElement('p')));
        await h.tick(60000);
        assert.equal(h.readings().length, 0);
    });

    // Case: MDL-UNIT-017.
    test(name + ': an image the page styles as clickable (pointer cursor) is an unanswered click', async () => {
        const h = harness(code, amd);
        h.context.window.getComputedStyle = el => ({cursor: el.cursor || 'auto'});
        h.init({cmid: 11, types: ['frustration']});
        const image = fakeElement('img');
        image.cursor = 'pointer';
        h.click(image);
        h.click(fakeElement('img'));
        await h.tick(60000);
        assert.deepEqual(h.readings().map(e => [e.event_type, e.element_kind]), [['deadclick', 'image']]);
    });

    // Case: MDL-UNIT-017.
    test(name + ': a burst that ends as a repeated click is one repeated click and no unanswered clicks', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('button', {disabled: ''});
        h.click(target); h.click(target); h.click(target);
        await h.tick(60000);
        assert.deepEqual(h.readings().map(e => [e.event_type, e.value]), [['rageclick', 3]]);
    });

    // Case: MDL-UNIT-017.
    test(name + ': an unanswered click still waiting for its burst window is sent when the student leaves', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        h.click(fakeElement('a'));
        h.event('window', 'pagehide');
        await h.tick(0);
        const sent = [...h.requests.map((r, i) => h.visits(i)), ...h.beacons.map((b, i) => h.beaconVisits(i))].flat();
        assert.deepEqual(sent.flatMap(v => (v.frustration || []).map(r => r.event_type)), ['deadclick']);
    });

    test(name + ': a click on an interactive element never produces rage or dead-click readings', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('button');
        h.click(target); h.click(target); h.click(target); h.click(target);
        await h.tick(60000);
        assert.equal(h.readings().length, 0);
    });

    test(name + ': a disabled button is non-interactive and classifies as the "button" kind', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        h.click(fakeElement('button', {disabled: ''}));
        await h.tick(60000);
        assert.deepEqual(h.readings().map(e => [e.event_type, e.element_kind]), [['deadclick', 'button']]);
    });

    test(name + ': an anchor with no href is non-interactive and classifies as the "link" kind', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        h.click(fakeElement('a'));
        await h.tick(60000);
        assert.deepEqual(h.readings().map(e => [e.event_type, e.element_kind]), [['deadclick', 'link']]);
    });

    test(name + ': a click nested inside a real link is interactive, even on an inner icon element', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const link = fakeElement('a', {href: '/somewhere'});
        const icon = fakeElement('svg', {}, link);
        h.click(icon); h.click(icon); h.click(icon);
        await h.tick(60000);
        assert.equal(h.readings().length, 0, 'the icon is inside an operable link, so it is interactive');
    });

    test(name + ': classifies headings, media and embeds correctly', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        for (const element of [fakeElement('h2'), fakeElement('video'), fakeElement('iframe')]) {
            h.click(element); h.click(element); h.click(element);
        }
        await h.tick(60000);
        assert.deepEqual(h.readings().map(e => e.element_kind), ['heading', 'media', 'embed']);
    });

    test(name + ': a click outside the activity content region is ignored entirely', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        h.regionEl.contains = () => false;
        h.click(fakeElement('p'));
        await h.tick(60000);
        assert.equal(h.readings().length, 0);
    });

    test(name + ': a burst is only reported once, even if the click rate stays high past the threshold', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('span');
        for (let i = 0; i < 6; i++) {h.click(target);}
        await h.tick(60000);
        const rage = h.readings().filter(e => e.event_type === 'rageclick');
        assert.equal(rage.length, 1, 'reported once, the moment the burst first crosses the threshold');
        assert.equal(rage[0].value, 3, 'reports the burst size at detection time (click 3), not its eventual full size');
    });

    test(name + ': the rage-click burst window resets once clicks are more than 1 second apart', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('a');
        h.click(target); h.click(target);
        await h.tick(2000); // Past the 1-second burst window: the two earlier clicks fall off.
        h.click(target);
        await h.tick(60000);
        assert.equal(h.readings().filter(e => e.event_type === 'deadclick').length, 3);
        assert.equal(h.readings().filter(e => e.event_type === 'rageclick').length, 0);
    });

    test(name + ': frustration readings per segment are bounded', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        for (let i = 0; i < 50; i++) {
            h.click(fakeElement('a'));
        }
        await h.tick(60000);
        assert.ok(h.allVisits().every(v => (v.frustration || []).length <= 20));
    });
}

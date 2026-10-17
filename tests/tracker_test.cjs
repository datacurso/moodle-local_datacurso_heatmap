/* Unit tests for the browser tracker, using only the Node standard library. */
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {webcrypto} = require('node:crypto');

const plugin = path.resolve(__dirname, '..');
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
    const events = index => JSON.parse(requests[index].options.body.get('events'));
    return {context, document, regionEl, requests, beacons, timers, init, event, click, tick, events};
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

for (const [name, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    test(name + ': batches clicks tied to the current activity, canonical selectors and session key on each flush', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11}); h.click(); h.click(); h.click();
        assert.equal(h.requests.length, 0);
        await h.tick(60000);
        assert.equal(h.requests.length, 1);
        assert.equal(h.requests[0].options.body.get('sesskey'), 'test-key');
        assert.equal(h.requests[0].options.body.has('userid'), false);
        const clicks = h.events(0).filter(e => e.event_type === 'click');
        assert.deepEqual(clicks.map(e => e.cmid), [11, 11, 11]);
        assert.equal(clicks[0].element_selector, '#module-11');
        assert.match(clicks[0].eventid, /^[0-9a-f-]{36}$/);
    });

    test(name + ': a click on the course page (no cmid) is never recorded', async () => {
        const h = harness(code, amd);
        h.init({cmid: 0}); h.click();
        await h.tick(60000);
        const clicks = h.requests.length ? h.events(0).filter(e => e.event_type === 'click') : [];
        assert.equal(clicks.length, 0);
    });

    test(name + ': hidden page flushes via beacon and excludes hidden time', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11}); h.click();
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        assert.equal(h.beacons.length, 1);
        h.event('window', 'pagehide');
        assert.equal(h.beacons.length, 1, 'lifecycle signals do not repeat a queued beacon');
        await h.tick(20000);
        assert.equal(h.requests.length, 0);
    });

    test(name + ': idle time is bounded to 30 seconds without interactions', async () => {
        const h = harness(code, amd);
        h.init();
        await h.tick(20000);
        await h.tick(20000);
        const times = h.requests.flatMap((r, i) => h.events(i)).filter(e => e.event_type === 'time');
        assert.equal(times.reduce((sum, e) => sum + e.value, 0), 30);
    });

    test(name + ': accumulated time is capped at 3600 seconds', async () => {
        const h = harness(code, amd);
        // A large idle timeout means a long, unexplained gap between flush ticks (e.g. a
        // background tab whose timers were throttled for hours) is not itself reduced by the
        // idle cap; only the 3600-second safety cap in accrue() should bound the reported value.
        h.init({idle: 10 * 3600 * 1000});
        await h.tick(2 * 3600 * 1000);
        const times = h.events(0).filter(e => e.event_type === 'time');
        assert.equal(times.length, 1);
        assert.equal(times[0].value, 3600);
    });

    test(name + ': scroll is a bounded page maximum and not a per-pixel event', async () => {
        const h = harness(code, amd);
        h.init();
        for (let i = 0; i < 100; i++) {
            h.document.scrollingElement.scrollTop = 1000;
            h.event('document', 'scroll');
        }
        await h.tick(20000);
        const scrolls = h.events(0).filter(e => e.event_type === 'scroll');
        assert.equal(scrolls.length, 1);
        assert.equal(scrolls[0].value, 100);
        assert.equal(scrolls[0].cmid, null);
    });

    test(name + ': a page that fits the viewport counts as fully read without any scroll', async () => {
        const h = harness(code, amd);
        h.document.scrollingElement.scrollHeight = 800;
        h.init({cmid: 11});
        await h.tick(20000);
        const scrolls = h.events(0).filter(e => e.event_type === 'scroll');
        assert.equal(scrolls.length, 1);
        assert.equal(scrolls[0].value, 100);
    });

    test(name + ': a page that only fits the viewport after loading counts as fully read', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        h.document.scrollingElement.scrollHeight = 900;
        h.event('window', 'load');
        await h.tick(20000);
        const scrolls = h.events(0).filter(e => e.event_type === 'scroll');
        assert.deepEqual(scrolls.map(e => e.value), [100]);
    });

    test(name + ': a long page that is never scrolled sends no scroll reading', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        await h.tick(20000);
        const scrolls = h.requests.length ? h.events(0).filter(e => e.event_type === 'scroll') : [];
        assert.equal(scrolls.length, 0);
    });

    test(name + ': failed network retries stable IDs and limits batch size', async () => {
        const h = harness(code, amd);
        h.context.fetch = async (url, options) => {h.requests.push({url, options}); throw new Error('offline');};
        h.init({cmid: 11});
        for (let i = 0; i < 400; i++) {h.click();}
        await h.tick(20000);
        const first = h.events(0);
        assert.ok(first.length <= 100);
        await h.tick(20000);
        assert.equal(h.events(1)[0].eventid, first[0].eventid);
        assert.ok(h.requests[1].options.body.toString().length <= 60000);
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

    test(name + ': rejected beacon falls back to same-origin keepalive', async () => {
        const h = harness(code, amd);
        h.context.navigator.sendBeacon = () => false;
        h.init({cmid: 11}); h.click();
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(h.requests.length, 1);
        assert.equal(h.requests[0].options.keepalive, true);
        assert.equal(h.requests[0].options.credentials, 'same-origin');
    });

    test(name + ': a forbidden response stops tracking rather than retrying forever', async () => {
        const h = harness(code, amd);
        h.context.fetch = async (url, options) => {
            h.requests.push({url, options});
            return {ok: false, status: 403};
        };
        h.init({cmid: 11}); h.click();
        await h.tick(20000);
        h.click();
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
    });

    test(name + ': a configured flush interval overrides the default 60-second tick', async () => {
        const h = harness(code, amd);
        h.init({interval: 5000, cmid: 11});
        h.click();
        await h.tick(5000);
        assert.equal(h.requests.length, 1);
    });

    test(name + ': a configured idle timeout overrides the default 30-second cap', async () => {
        const h = harness(code, amd);
        h.init({idle: 5000});
        await h.tick(20000);
        await h.tick(20000);
        const times = h.requests.flatMap((r, i) => h.events(i)).filter(e => e.event_type === 'time');
        assert.equal(times.reduce((sum, e) => sum + e.value, 0), 5);
    });

    test(name + ': an out-of-range configured interval falls back to the default constant', async () => {
        const h = harness(code, amd);
        h.init({interval: 0, cmid: 11});
        h.click();
        await h.tick(20000);
        assert.equal(h.requests.length, 1, 'the default 60-second interval, not an infinite/zero one, must still fire');
    });

    test(name + ': a disabled event type is never enqueued, even when explicitly triggered', async () => {
        const h = harness(code, amd);
        h.init({types: ['scroll', 'time'], cmid: 11});
        h.click(); h.click();
        await h.tick(20000);
        assert.equal(h.requests.length, 1, 'time is still tracked, so the periodic flush still sends a request');
        assert.equal(h.events(0).some(e => e.event_type === 'click'), false, 'click is disabled and must not appear');
    });

    test(name + ': disabling all types stops the tracker from sending anything', async () => {
        const h = harness(code, amd);
        h.init({types: [], cmid: 11});
        h.click();
        for (let i = 0; i < 100; i++) {
            h.document.scrollingElement.scrollTop = 1000;
            h.event('document', 'scroll');
        }
        await h.tick(20000);
        await h.tick(20000);
        assert.equal(h.requests.length, 0);
    });

    test(name + ': in-flight fetch and exit beacon preserve event IDs for server deduplication', async () => {
        const h = harness(code, amd);
        let complete;
        h.context.fetch = (url, options) => {
            h.requests.push({url, options});
            return new Promise(resolve => {complete = resolve;});
        };
        h.init({cmid: 11}); h.click();
        await h.tick(20000);
        h.document.visibilityState = 'hidden';
        h.event('document', 'visibilitychange');
        assert.equal(h.beacons.length, 1);
        const beaconevents = JSON.parse(h.beacons[0].body.get('events'));
        assert.equal(beaconevents[0].eventid, h.events(0)[0].eventid);
        complete({ok: true, status: 200, json: async () => ({success: true})});
        await new Promise(resolve => setImmediate(resolve));
        await h.tick(20000);
        assert.equal(h.requests.length, 1);
    });

    // --- Frustration capture (rage/dead clicks) --------------------------------------

    test(name + ': frustration capture is a strict no-op unless the server enabled the "frustration" type', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['click', 'scroll', 'time']});
        h.click(fakeElement('p'));
        h.click(fakeElement('p'));
        h.click(fakeElement('p'));
        await h.tick(60000);
        const kinds = h.events(0).map(e => e.event_type);
        assert.ok(!kinds.includes('rageclick') && !kinds.includes('deadclick'));
    });

    test(name + ': 3 clicks under 1 second on the same non-interactive element is one rageclick', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['click', 'scroll', 'time', 'frustration']});
        const target = fakeElement('p');
        h.click(target); h.click(target); h.click(target);
        await h.tick(60000);
        const rage = h.events(0).filter(e => e.event_type === 'rageclick');
        assert.equal(rage.length, 1, 'exactly one rageclick per burst, not one per click');
        assert.equal(rage[0].value, 3);
        assert.equal(rage[0].element_kind, 'text');
        assert.equal(rage[0].cmid, 11);
    });

    test(name + ': fewer than 3 clicks on a non-interactive element are reported as dead clicks, not rage', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('img');
        h.click(target); h.click(target);
        await h.tick(60000);
        const dead = h.events(0).filter(e => e.event_type === 'deadclick');
        const rage = h.events(0).filter(e => e.event_type === 'rageclick');
        assert.equal(dead.length, 2);
        assert.ok(dead.every(e => e.element_kind === 'image' && e.value === 1));
        assert.equal(rage.length, 0);
    });

    test(name + ': a click on an interactive element never produces rage or dead-click events', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('button');
        h.click(target); h.click(target); h.click(target); h.click(target);
        await h.tick(60000);
        const frustration = h.requests.length ?
            h.events(0).filter(e => e.event_type === 'rageclick' || e.event_type === 'deadclick') : [];
        assert.equal(frustration.length, 0);
    });

    test(name + ': a disabled button is non-interactive and classifies as the "button" kind', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('button', {disabled: ''});
        h.click(target);
        await h.tick(60000);
        const dead = h.events(0).filter(e => e.event_type === 'deadclick');
        assert.equal(dead.length, 1);
        assert.equal(dead[0].element_kind, 'button');
    });

    test(name + ': an anchor with no href is non-interactive and classifies as the "link" kind', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('a');
        h.click(target);
        await h.tick(60000);
        const dead = h.events(0).filter(e => e.event_type === 'deadclick');
        assert.equal(dead.length, 1);
        assert.equal(dead[0].element_kind, 'link');
    });

    test(name + ': a click nested inside a real link is interactive, even on an inner icon element', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const link = fakeElement('a', {href: '/somewhere'});
        const icon = fakeElement('svg', {}, link);
        h.click(icon); h.click(icon); h.click(icon);
        await h.tick(60000);
        const frustration = h.requests.length ?
            h.events(0).filter(e => e.event_type === 'rageclick' || e.event_type === 'deadclick') : [];
        assert.equal(frustration.length, 0, 'the icon is inside an operable link, so it is interactive');
    });

    test(name + ': classifies headings, media and embeds correctly', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        h.click(fakeElement('h2'));
        h.click(fakeElement('video'));
        h.click(fakeElement('iframe'));
        await h.tick(60000);
        const kinds = h.events(0).filter(e => e.event_type === 'deadclick').map(e => e.element_kind);
        assert.deepEqual(kinds, ['heading', 'media', 'embed']);
    });

    test(name + ': a click outside the activity content region is ignored entirely', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        h.regionEl.contains = () => false;
        h.click(fakeElement('p'));
        await h.tick(60000);
        const frustration = h.requests.length ?
            h.events(0).filter(e => e.event_type === 'rageclick' || e.event_type === 'deadclick') : [];
        assert.equal(frustration.length, 0);
    });

    test(name + ': a burst is only reported once, even if the click rate stays high past the threshold', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('span');
        for (let i = 0; i < 6; i++) {h.click(target);}
        await h.tick(60000);
        const rage = h.events(0).filter(e => e.event_type === 'rageclick');
        assert.equal(rage.length, 1, 'reported once, the moment the burst first crosses the threshold');
        assert.equal(rage[0].value, 3, 'reports the burst size at detection time (click 3), not its eventual full size');
    });

    test(name + ': the rage-click burst window resets once clicks are more than 1 second apart', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['frustration']});
        const target = fakeElement('li');
        h.click(target); h.click(target);
        await h.tick(2000); // Past the 1-second burst window: the two earlier clicks fall off (and flushes them).
        h.click(target);
        await h.tick(60000);
        const dead = h.requests.flatMap((r, i) => h.events(i)).filter(e => e.event_type === 'deadclick');
        const rage = h.requests.flatMap((r, i) => h.events(i)).filter(e => e.event_type === 'rageclick');
        assert.equal(dead.length, 3, 'all 3 clicks are below the burst threshold once the window resets');
        assert.equal(rage.length, 0);
    });

    test(name + ': normal click accrual is unaffected by frustration capture running alongside it', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11, types: ['click', 'frustration']});
        const target = fakeElement('p');
        h.click(target); h.click(target); h.click(target);
        await h.tick(60000);
        const clicks = h.events(0).filter(e => e.event_type === 'click');
        assert.equal(clicks.length, 3, 'the generic per-cm click metric is untouched by kind classification');
    });
}

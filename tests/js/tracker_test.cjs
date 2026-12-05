/* Unit tests for the browser tracker, using only the Node standard library. */
// Cases: MDL-UNIT-015, MDL-UNIT-016, MDL-UNIT-017, MDL-UNIT-018, MDL-UNIT-019.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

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
    assert.match(runtime, /^define\("local_datacurso_heatmap\/tracker",\["exports",/);
    assert.ok(runtime.length < source.length, 'a real minified build must be smaller than its source');
    assert.match(runtime, /sourceMappingURL=tracker\.min\.js\.map/);
});

const {VARIANTS, METHOD, SERVICE, serviceAnswer, harness, sum, fakeStorage, offlineFetch} = require('./lib/tracker_harness.cjs');

for (const [name, code, amd] of VARIANTS) {
    test(name + ': sends one visit summary with the activity, visit id and session key, and no clicks', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11}); h.click(); h.click(); h.click();
        assert.equal(h.requests.length, 0);
        await h.tick(60000);
        assert.equal(h.requests.length, 1);
        assert.equal(h.requests[0].url, SERVICE, 'the session key travels in the service address');
        const [call] = h.payload(0);
        assert.equal(call.methodname, METHOD);
        assert.deepEqual(Object.keys(call.args).sort(), ['courseid', 'visits'], 'no user id and no event list');
        assert.equal(call.args.courseid, 2);
        const visits = h.visits(0);
        assert.equal(visits.length, 1);
        assert.match(visits[0].visitid, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        assert.equal(visits[0].seq, 1);
        assert.equal(visits[0].cmid, 11);
        assert.equal(visits[0].seconds, 30);
        assert.equal(visits[0].scroll, null);
        assert.doesNotMatch(call.args.visits, /click/);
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
        assert.ok(h.requests.every((request, index) => h.payload(index)[0].args.visits.length <= 32768));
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
            return serviceAnswer({errorcode: 'nopermissions'});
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
        answers.forEach(resolve => resolve(serviceAnswer()));
        await new Promise(resolve => setImmediate(resolve));
        await h.tick(20000);
        assert.equal(h.requests.length, 2);
    });

}

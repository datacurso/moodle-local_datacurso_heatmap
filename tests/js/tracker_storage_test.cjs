/* Tracker tests: unsent summaries kept in the browser. */
// Cases: MDL-UNIT-015, MDL-UNIT-016, MDL-UNIT-017, MDL-UNIT-018, MDL-UNIT-019.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {VARIANTS, serviceAnswer, harness, fakeStorage, offlineFetch} = require('./lib/tracker_harness.cjs');

for (const [name, code, amd] of VARIANTS) {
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

    for (const [label, answer] of [
        ['retry later', serviceAnswer({errorcode: 'errorratelimit'})],
        ['busy', serviceAnswer({errorcode: 'errorbusy'})],
        ['database error', serviceAnswer({errorcode: 'dmlwriteexception'})],
        ['server error', {ok: false, status: 500, json: async () => {
            throw new SyntaxError('not JSON');
        }}],
    ]) {
        test(name + ': an exit summary the site rejects with "' + label + '" stays stored for the next visit', async () => {
            // Case: MDL-UNIT-018.
            const map = new Map();
            const first = harness(code, amd);
            first.context.window.localStorage = fakeStorage(map);
            first.context.fetch = async (url, options) => {
                first.requests.push({url, options});
                return answer;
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

}

/* Tracker tests: sending to the save visits web service (core/ajax, keepalive, beacon, answers). */
// Cases: MDL-UNIT-015, MDL-UNIT-016, MDL-UNIT-017, MDL-UNIT-018, MDL-UNIT-019.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {VARIANTS, METHOD, SERVICE, serviceAnswer, harness, fakeStorage, offlineFetch} = require('./lib/tracker_harness.cjs');

for (const [name, code, amd] of VARIANTS) {
    // --- Transport: the save visits web service ---------------------------------------

    test(name + ': the periodic send calls the save visits web service through core/ajax', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        await h.tick(60000);
        assert.equal(h.ajaxcalls.length, 1);
        const [{calls, loginrequired, nosessionupdate}] = h.ajaxcalls;
        assert.equal(calls.length, 1);
        assert.equal(calls[0].methodname, METHOD);
        assert.equal(calls[0].args.courseid, 2);
        assert.equal(typeof calls[0].args.visits, 'string', 'the summaries travel as one JSON text');
        assert.equal(loginrequired, true);
        assert.equal(nosessionupdate, true, 'a background send neither extends the session nor redirects to login');
    });

    test(name + ': leaving the page posts the same call to the web service endpoint with keepalive', async () => {
        const h = harness(code, amd);
        h.init({cmid: 11});
        h.scrollTo(1000);
        h.event('window', 'pagehide');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(h.ajaxcalls.length, 0, 'core/ajax cannot outlive the page, so the exit send does not use it');
        assert.equal(h.requests.length, 1);
        const [request] = h.requests;
        assert.equal(request.url, SERVICE);
        assert.equal(request.options.method, 'POST');
        assert.equal(request.options.keepalive, true);
        assert.equal(request.options.credentials, 'same-origin');
        assert.equal(request.options.headers['Content-Type'], 'application/json');
        const calls = h.payload(0);
        assert.deepEqual(calls.map(call => [call.index, call.methodname, call.args.courseid]), [[0, METHOD, 2]]);
        assert.deepEqual(h.visits(0).map(v => [v.cmid, v.scroll]), [[11, 100]]);
    });

    test(name + ': when keepalive is refused the beacon carries the same call as plain JSON text', async () => {
        const h = harness(code, amd);
        h.context.fetch = offlineFetch(h);
        h.init({cmid: 11});
        h.scrollTo(1000);
        h.event('window', 'pagehide');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(h.beacons.length, 1);
        assert.equal(h.beacons[0].url, SERVICE);
        assert.equal(typeof h.beacons[0].body, 'string', 'a text body is a CORS-safelisted beacon in every browser');
        assert.equal(h.beacons[0].body, h.requests[0].options.body);
        assert.deepEqual(h.beaconVisits(0).map(v => [v.cmid, v.scroll]), [[11, 100]]);
    });

    test(name + ': an exit summary the service stored leaves the queue', async () => {
        const map = new Map();
        const h = harness(code, amd);
        h.context.window.localStorage = fakeStorage(map);
        h.init({cmid: 11, userid: 5});
        h.scrollTo(1000);
        h.event('window', 'pagehide');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(map.size, 0);
    });

    test(name + ': an invalid summary is dropped and tracking goes on', async () => {
        const h = harness(code, amd);
        let answer = serviceAnswer({errorcode: 'invalidparameter'});
        h.context.fetch = async (url, options) => {
            h.requests.push({url, options});
            return answer;
        };
        h.init({cmid: 11});
        await h.tick(20000);
        answer = serviceAnswer();
        h.event('document', 'pointerdown');
        await h.tick(20000);
        assert.equal(h.requests.length, 2, 'tracking goes on');
        assert.deepEqual(h.visits(1).map(v => v.seq), [2], 'the rejected segment is not sent again');
    });

    test(name + ': "retry later" from the service keeps the segment and sends it again', async () => {
        const h = harness(code, amd);
        let answer = serviceAnswer({errorcode: 'errorratelimit'});
        h.context.fetch = async (url, options) => {
            h.requests.push({url, options});
            return answer;
        };
        h.init({cmid: 11});
        await h.tick(20000);
        answer = serviceAnswer();
        await h.tick(20000);
        assert.deepEqual(h.visits(1)[0], h.visits(0)[0], 'resent unchanged');
    });

    for (const errorcode of ['servicerequireslogin', 'requireloginerror', 'invalidsesskey', 'nopermissions',
        'errornotavailable', 'errornoconsent', 'servicenotavailable', 'sitepolicynotagreed']) {
        test(name + ': a "' + errorcode + '" answer stops tracking without leaving the page', async () => {
            const map = new Map();
            const h = harness(code, amd);
            h.context.window.localStorage = fakeStorage(map);
            h.context.fetch = async (url, options) => {
                h.requests.push({url, options});
                return serviceAnswer({errorcode});
            };
            h.init({cmid: 11, userid: 5});
            await h.tick(20000);
            h.scrollTo(1000);
            await h.tick(20000);
            h.event('window', 'pagehide');
            await new Promise(resolve => setImmediate(resolve));
            assert.equal(h.requests.length, 1, 'nothing is sent after access is refused');
            assert.equal(h.context.window.location, undefined, 'never redirected to the login page');
            assert.equal(map.size, 0, 'nothing is kept for a later visit');
        });
    }

    test(name + ': an access error answered to the exit send also stops tracking', async () => {
        const map = new Map();
        const h = harness(code, amd);
        h.context.window.localStorage = fakeStorage(map);
        h.context.fetch = async (url, options) => {
            h.requests.push({url, options});
            return serviceAnswer({errorcode: 'nopermissions'});
        };
        h.init({cmid: 11, userid: 5});
        h.scrollTo(1000);
        h.event('window', 'pagehide');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(map.size, 0);
        h.event('window', 'pageshow');
        await h.tick(60000);
        assert.equal(h.requests.length, 1);
    });

}

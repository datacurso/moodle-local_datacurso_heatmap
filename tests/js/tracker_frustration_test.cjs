/* Tracker tests: frustration capture (rage and dead clicks). */
// Cases: MDL-UNIT-015, MDL-UNIT-016, MDL-UNIT-017, MDL-UNIT-018, MDL-UNIT-019.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {VARIANTS, harness, fakeElement} = require('./lib/tracker_harness.cjs');

for (const [name, code, amd] of VARIANTS) {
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

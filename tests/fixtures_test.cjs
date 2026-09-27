/*
 * Spike evidence check (task 3.1, Batch B12). These fixtures are NOT parsed as a DOM (this
 * plugin's Node tests deliberately avoid a jsdom dependency); this test only pins down, as plain
 * substrings, the structural facts the spike found and that tracker.js's rage/dead-click
 * detection depends on: activity content always renders inside '#region-main', wrapped in a
 * '.generalbox', regardless of module type. If a future Moodle core change breaks one of these
 * assumptions, this is the test that should start failing first.
 */
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const fixturesDir = path.resolve(__dirname, 'fixtures');

for (const name of ['page_boost51.html', 'book_boost51.html', 'lesson_boost51.html']) {
    test(name + ': activity content renders inside #region-main > .generalbox', () => {
        const html = fs.readFileSync(path.join(fixturesDir, name), 'utf8');
        assert.match(html, /id="region-main"/, 'the tracker only ever looks inside #region-main');
        assert.match(html, /class="[^"]*\bgeneralbox\b/, 'every module wraps its content in .generalbox');
    });
}

test('page_boost51.html: matches the real, live-captured mod_page content (course 15, cmid 15)', () => {
    const html = fs.readFileSync(path.join(fixturesDir, 'page_boost51.html'), 'utf8');
    assert.match(html, /<p>Prueba<\/p>/);
});

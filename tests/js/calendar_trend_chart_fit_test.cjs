/* Daily trend chart fit (task 3196): Moodle core sizes `.chart-area .chart-image` from the window
   (`width: 46vw; height: 48vh` from 992px, theme/boost/scss/moodle/core.scss), not from its column.
   In the report's middle column (521px at a 1280px window, 602px at 1400px) the chart came out 589px
   and 644px wide, overflowing under the right column and cutting the last date labels. The plugin
   rule must size the chart from its own column with a fixed height, and must not target the
   `.chart-container` class, which core 4.5 chart markup never renders. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');

/**
 * Declarations of the rule whose selector list contains exactly `selector`.
 *
 * @param {string} selector
 * @returns {string}
 */
function ruleBody(selector) {
    for (const chunk of css.split('}')) {
        const brace = chunk.indexOf('{');
        if (brace === -1) {
            continue;
        }
        const selectors = chunk.slice(0, brace).split(',').map(s => s.trim().replace(/\s+/g, ' '));
        if (selectors.includes(selector)) {
            return chunk.slice(brace + 1);
        }
    }
    assert.fail(`expected a CSS rule for "${selector}"`);
    return '';
}

const IMAGE = '.local-datacurso-heatmap-calendar-trend .chart-area .chart-image';

test('the trend chart takes the width of its own column, not of the window', () => {
    assert.match(ruleBody(IMAGE), /(^|;|\s)width:\s*100%/);
});

test('the trend chart has a fixed height that does not depend on the window', () => {
    const body = ruleBody(IMAGE);
    const height = body.match(/(^|;|\s)height:\s*([^;]+)/);
    assert.ok(height, 'height declared');
    assert.match(height[2].trim(), /^\d+(\.\d+)?rem$/);
});

test('no rule targets the chart-container class that core chart markup does not render', () => {
    assert.ok(!css.includes('.local-datacurso-heatmap-calendar-trend .chart-container'),
        'the chart-container selector is gone');
});

test('task 3216: the daily trend is open on entry and redraws its chart when shown again', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/calendar.mustache'), 'utf8');
    assert.match(template,
        /<details class="local-datacurso-heatmap-calendar-trend" data-region="calendar-trend" open>\s*<summary class="h6" data-region="calendar-trend-heading">/);
    assert.ok(template.indexOf('{{{trendchart}}}') > template.indexOf('</summary>'), 'the chart is inside the details');
    assert.ok(template.indexOf('{{{trendchart}}}') < template.indexOf('</details>'), 'the chart is inside the details');
    for (const file of ['amd/src/calendar.js', 'amd/build/calendar.min.js']) {
        const source = fs.readFileSync(path.join(plugin, file), 'utf8');
        assert.match(source, /calendar-trend/, file);
        assert.match(source, /"toggle"|'toggle'/, file);
        assert.match(source, /new Event\(["']resize["']\)/, file);
    }
});

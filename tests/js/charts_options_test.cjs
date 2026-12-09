/* Unit tests for the ECharts options built from the chart data the server renders. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createLoader} = require('./helpers/amd_module.cjs');

const theme = {
    text: '#222', muted: '#666', border: '#ccc', surface: '#fff', accent: '#0f6cbf',
    seq: ['#e8f1fb', '#c3dbf4', '#8dbbe9', '#4f93d6', '#1f6cb8', '#0b4a8a'],
    palette: ['#0f6cbf'],
    reducedmotion: false,
};

const {buildOption} = createLoader({}, {}, false)('local_datacurso_heatmap/local/charts/options');

const heatmap = {
    kind: 'heatmap', hiddenlabel: 'No data', unit: 'active students', name: 'Active students',
    xlabels: ['00', '01'], ylabels: ['Mon', 'Tue'], max: 9,
    cells: [[0, 0, 4.5], [1, 0, 9], [0, 1, 0], [1, 1, null]],
};

test('heatmap: a single-hue sequential scale from zero to the maximum, no legend of its own', () => {
    const option = buildOption(heatmap, theme);
    assert.equal(option.series[0].type, 'heatmap');
    assert.deepEqual(option.xAxis.data, ['00', '01']);
    assert.deepEqual(option.yAxis.data, ['Mon', 'Tue']);
    assert.equal(option.yAxis.inverse, true);
    assert.equal(option.visualMap.show, false);
    assert.equal(option.visualMap.min, 0);
    assert.equal(option.visualMap.max, 9);
    assert.deepEqual(option.visualMap.inRange.color, theme.seq);
    assert.equal(option.legend, undefined);
});

test('heatmap: a cell without a figure is a hatched cell of its own series, with no number', () => {
    const option = buildOption(heatmap, theme);
    assert.equal(option.series.length, 2);
    assert.deepEqual(option.series[0].data, [[0, 0, 4.5], [1, 0, 9], [0, 1, 0]]);
    const hidden = option.series[1];
    assert.equal(hidden.type, 'heatmap');
    assert.deepEqual(JSON.parse(JSON.stringify(hidden.data)), [[1, 1, 0]]);
    assert.ok(hidden.itemStyle.decal, 'a hatching pattern');
    assert.equal(hidden.itemStyle.color, theme.surface);
    assert.deepEqual(JSON.parse(JSON.stringify(option.visualMap.seriesIndex)), [0], 'the scale colours only the figures');
});

test('heatmap: the tooltip names the day, the hour and the figure, or the no-data text', () => {
    const {formatter} = buildOption(heatmap, theme).tooltip;
    assert.match(formatter({seriesIndex: 0, value: [1, 0, 9]}), /Mon 01:00.*9/);
    const hidden = formatter({seriesIndex: 1, value: [1, 1, 0]});
    assert.match(hidden, /Tue 01:00/);
    assert.match(hidden, /No data/);
    assert.doesNotMatch(hidden, /\d+ active/);
});

test('heatmap: a maximum of zero still gives a valid scale', () => {
    assert.equal(buildOption({...heatmap, max: 0}, theme).visualMap.max, 1);
});

test('bar: bars in the accent colour; a bar without a figure is a hatched placeholder named No data', () => {
    const option = buildOption({
        kind: 'bar', hiddenlabel: 'No data', name: 'Average active students',
        labels: ['Mon', 'Tue'], values: [8, null],
    }, theme);
    assert.equal(option.series[0].type, 'bar');
    assert.equal(option.series[0].name, 'Average active students');
    assert.deepEqual(option.series[0].data, [8, null]);
    assert.equal(option.series[0].itemStyle.color, theme.accent);
    const hidden = option.series[1];
    assert.equal(hidden.name, 'No data');
    assert.equal(hidden.data[0], null);
    assert.ok(hidden.data[1] > 0, 'a stub tall enough to see');
    assert.ok(hidden.itemStyle.decal);
});

test('bar: the tooltip shows the figure, or only the no-data text for a hidden bar', () => {
    const option = buildOption({
        kind: 'bar', hiddenlabel: 'No data', name: 'Students', labels: ['Mon', 'Tue'], values: [8, null],
    }, theme);
    const shown = option.tooltip.formatter([{dataIndex: 0, axisValueLabel: 'Mon', marker: '', seriesName: 'Students', value: 8}]);
    assert.match(shown, /Mon/);
    assert.match(shown, /Students: 8/);
    const hidden = option.tooltip.formatter([{dataIndex: 1, axisValueLabel: 'Tue', marker: '', seriesName: 'No data', value: 2}]);
    assert.match(hidden, /Tue: No data/);
    assert.doesNotMatch(hidden, /\b2\b/, 'the stub height is never shown');
});

test('every chart animates unless the reader asks for reduced motion and describes itself to screen readers', () => {
    const option = buildOption(heatmap, theme);
    assert.equal(option.animation, true);
    assert.equal(option.aria.enabled, true);
    assert.equal(buildOption(heatmap, {...theme, reducedmotion: true}).animation, false);
});

test('an unknown kind is refused', () => {
    assert.throws(() => buildOption({kind: 'radar'}, theme), /Unknown chart kind/);
});

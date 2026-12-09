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

test('heatmap: a cell without a figure is drawn hatched and carries no number', () => {
    const option = buildOption(heatmap, theme);
    const data = option.series[0].data;
    assert.deepEqual(data[0], [0, 0, 4.5]);
    assert.deepEqual(data[2], [0, 1, 0]);
    const hidden = data[3];
    assert.equal(hidden.hidden, true);
    assert.equal(hidden.value[2], '-');
    assert.ok(hidden.itemStyle.decal, 'a hatching pattern');
    assert.equal(hidden.itemStyle.color, theme.surface);
});

test('heatmap: the tooltip names the day, the hour and the figure, or the no-data text', () => {
    const {formatter} = buildOption(heatmap, theme).tooltip;
    assert.match(formatter({value: [1, 0, 9]}), /Mon 01:00.*9/);
    const hidden = formatter({value: [1, 1, '-'], data: {hidden: true}});
    assert.match(hidden, /Tue 01:00/);
    assert.match(hidden, /No data/);
    assert.doesNotMatch(hidden, /\d+ active/);
});

test('heatmap: a maximum of zero still gives a valid scale', () => {
    assert.equal(buildOption({...heatmap, max: 0}, theme).visualMap.max, 1);
});

test('bar: weekday or hour bars in the accent colour; a hidden bar is hatched and labelled in the tooltip', () => {
    const option = buildOption({
        kind: 'bar', hiddenlabel: 'No data', name: 'Average active students',
        labels: ['Mon', 'Tue'], values: [8, null],
    }, theme);
    assert.equal(option.series[0].type, 'bar');
    assert.equal(option.series[0].name, 'Average active students');
    assert.equal(option.series[0].data[0], 8);
    const hidden = option.series[0].data[1];
    assert.equal(hidden.value, 0);
    assert.equal(hidden.hidden, true);
    assert.ok(hidden.itemStyle.decal);
    assert.equal(option.series[0].itemStyle.color, theme.accent);
    const text = option.tooltip.formatter([{axisValueLabel: 'Tue', marker: '', seriesName: 'Average active students', value: 0, data: hidden}]);
    assert.match(text, /No data/);
});

test('bar: a bar with a figure shows it in the tooltip', () => {
    const option = buildOption({kind: 'bar', hiddenlabel: 'No data', name: 'Students', labels: ['Mon'], values: [8]}, theme);
    const text = option.tooltip.formatter([{axisValueLabel: 'Mon', marker: '', seriesName: 'Students', value: 8, data: 8}]);
    assert.match(text, /Mon/);
    assert.match(text, /Students: 8/);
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

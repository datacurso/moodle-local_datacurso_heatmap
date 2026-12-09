/* Unit tests for the ECharts options built from the chart data the server renders. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createLoader} = require('./helpers/amd_module.cjs');

const theme = {
    text: '#222', muted: '#666', border: '#ccc', surface: '#fff', accent: '#0f6cbf',
    seq: ['#e8f1fb', '#c3dbf4', '#8dbbe9', '#4f93d6', '#1f6cb8', '#0b4a8a'],
    danger: '#b02a37',
    categorical: ['#257de0', '#f47230', '#00b894', '#f2a600'],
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

const line = {
    kind: 'line', mode: 'day', hiddenlabel: 'No data',
    names: {current: 'This period', previous: 'Previous period'},
    modes: {
        day: {labels: ['d1', 'd2', 'd3'], current: [6, null, 9], previous: [5, 5, null]},
        week: {labels: ['w1'], current: [12], previous: [10]},
    },
};

test('line: the period in the accent colour, the previous one dashed and grey, a hidden point is a gap', () => {
    const option = buildOption(line, theme, 'day');
    assert.deepEqual(option.xAxis.data, ['d1', 'd2', 'd3']);
    assert.equal(option.series.length, 2);
    assert.deepEqual(option.series[0].data, [6, null, 9]);
    assert.equal(option.series[0].type, 'line');
    assert.equal(option.series[0].lineStyle.color, theme.accent);
    assert.equal(option.series[0].connectNulls, false);
    assert.equal(option.series[1].lineStyle.type, 'dashed');
    assert.equal(option.series[1].lineStyle.color, theme.muted);
    assert.deepEqual(option.series[1].data, [5, 5, null]);
});

test('line: the Per week mode swaps the data of the same chart and the mode defaults to the config one', () => {
    assert.deepEqual(buildOption(line, theme, 'week').series[0].data, [12]);
    assert.deepEqual(buildOption(line, theme).series[0].data, [6, null, 9]);
});

test('line: the legend filters on click and the chart animates and describes itself', () => {
    const option = buildOption(line, theme, 'day');
    assert.ok(option.legend);
    assert.notEqual(option.legend.selectedMode, false);
    assert.equal(option.animation, true);
    assert.equal(option.aria.enabled, true);
    assert.equal(buildOption(line, {...theme, reducedmotion: true}, 'day').animation, false);
});

test('line: the tooltip names a hidden point with the no-data text instead of a figure', () => {
    const text = buildOption(line, theme, 'day').tooltip.formatter([
        {axisValueLabel: 'd2', marker: '', seriesName: 'This period', value: null},
        {axisValueLabel: 'd2', marker: '', seriesName: 'Previous period', value: 5},
    ]);
    assert.match(text, /This period: No data/);
    assert.match(text, /Previous period: 5/);
});

const donut = {
    kind: 'donut', hiddenlabel: 'No data',
    items: [{name: 'Tasks', value: 30}, {name: 'Quizzes', value: null}, {name: 'Forums', value: 10}],
};

test('donut: the validated palette, direct labels with the percentage, hidden slices only in the legend', () => {
    const option = buildOption(donut, theme);
    const series = option.series[0];
    assert.equal(series.type, 'pie');
    assert.deepEqual(series.data.map(item => item.value), [30, 0, 10]);
    assert.deepEqual(option.legend.data, ['Tasks', 'Quizzes', 'Forums']);
    assert.equal(series.data[0].itemStyle.color, theme.categorical[0]);
    assert.equal(series.data[2].itemStyle.color, theme.categorical[2]);
    assert.equal(series.label.show, true);
    assert.equal(series.label.overflow, 'none');
});

test('donut: the labels are whole percentages and a hidden slice has no label at all (never "0 %")', () => {
    const option = buildOption(donut, theme);
    const series = option.series[0];
    assert.equal(series.label.formatter({percent: 62.81}), '63 %');
    assert.equal(series.label.formatter({percent: 17.5}), '18 %');
    assert.equal(series.label.formatter({percent: 0.2}), '0 %');
    assert.equal(series.data[0].label, undefined);
    assert.equal(series.data[1].label.show, false);
    assert.equal(series.data[1].labelLine.show, false);
});

test('line: no smoothing, so a curve never dips below a real zero or invents a value between a point and a gap', () => {
    const option = buildOption(line, theme, 'day');
    assert.equal(option.series[0].smooth, false);
    assert.equal(option.series[1].smooth, false);
    assert.equal(option.yAxis.min, 0);
});

test('donut: the tooltip says no data for a hidden slice and the figure otherwise', () => {
    const {formatter} = buildOption(donut, theme).tooltip;
    assert.match(formatter({name: 'Quizzes', value: 0, marker: ''}), /Quizzes: No data/);
    assert.match(formatter({name: 'Tasks', value: 30, marker: ''}), /Tasks: 30/);
});

const ranking = {
    kind: 'hbar', hiddenlabel: 'No data', unit: '%',
    names: {high: 'Most visited', low: 'Least visited'},
    items: [
        {name: 'Task 1', value: 71, tone: 'high'},
        {name: 'Quiz', value: null, tone: 'low'},
        {name: 'Forum', value: 10, tone: 'low'},
    ],
};

test('hbar: the least visited in red, the rows in course order and the axis up to 100', () => {
    const option = buildOption(ranking, theme);
    assert.equal(option.series[0].name, 'Most visited');
    assert.equal(option.series[1].name, 'Least visited');
    assert.deepEqual(option.yAxis.data, ['Task 1', 'Quiz', 'Forum']);
    assert.equal(option.yAxis.inverse, true);
    assert.equal(option.xAxis.max, 100);
    assert.equal(option.series[0].data[0], 71);
    assert.equal(option.series[0].itemStyle.color, theme.accent);
    assert.equal(option.series[1].data[2], 10);
    assert.equal(option.series[1].itemStyle.color, theme.danger);
});

test('hbar: a hidden row is a hatched placeholder of its own series that never shows a figure', () => {
    const option = buildOption(ranking, theme);
    const hidden = option.series[2];
    assert.equal(hidden.name, 'No data');
    assert.ok(hidden.itemStyle.decal, 'a hatching pattern');
    assert.deepEqual(hidden.data.map(value => (value === null ? null : 'bar')), [null, 'bar', null]);
    assert.equal(option.series[1].data[1], null);
    const text = option.tooltip.formatter([{axisValueLabel: 'Quiz', seriesName: 'No data', value: 10, marker: ''}]);
    assert.match(text, /Quiz: No data/);
    assert.doesNotMatch(text, /10/);
});

const hostile = '<img src=x onerror=alert(1)>';

test('tooltips never print an activity name as HTML', () => {
    const rank = buildOption({...ranking, items: [{name: hostile, value: 50, tone: 'high'}]}, theme);
    const text = rank.tooltip.formatter([{axisValueLabel: hostile, seriesName: 'Most visited', value: 50, marker: ''}]);
    assert.doesNotMatch(text, /<img/);
    assert.match(text, /&lt;img/);
    const ring = buildOption({...donut, items: [{name: hostile, value: 3}]}, theme);
    assert.doesNotMatch(ring.tooltip.formatter({name: hostile, value: 3, marker: ''}), /<img/);
    const hiddenrow = rank.tooltip.formatter([{axisValueLabel: hostile, seriesName: 'No data', value: 10, marker: ''}]);
    assert.doesNotMatch(hiddenrow, /<img/);
});

// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Apache ECharts options of the report's charts. The server renders the figures of each chart (a
 * value that comes from fewer students than the minimum group size is already null) and this
 * module turns them into an option object. It never touches the DOM or ECharts itself, so it can
 * be tested on its own.
 *
 * @module     local_datacurso_heatmap/local/charts/options
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** @type {number} Milliseconds of the entrance animation. */
const ANIMATION_MS = 800;

/**
 * Options every chart shares: animation, an automatic description for screen readers and the
 * colours of the theme in use (light or dark).
 *
 * @param {Object} theme Colours read from the page.
 * @return {Object} Partial option.
 */
const base = theme => ({
    animation: !theme.reducedmotion,
    animationDuration: ANIMATION_MS,
    animationEasing: 'cubicOut',
    aria: {enabled: true},
    color: theme.palette,
    textStyle: {color: theme.text},
    grid: {left: 8, right: 12, top: 8, bottom: 4, containLabel: true},
});

/**
 * Axis line and label colours.
 *
 * @param {Object} theme Colours.
 * @return {Object} Axis style.
 */
const axisStyle = theme => ({
    axisLine: {lineStyle: {color: theme.border}},
    axisTick: {lineStyle: {color: theme.border}},
    axisLabel: {color: theme.muted},
    splitLine: {lineStyle: {color: theme.border, opacity: 0.6}},
});

/**
 * The hatching of a value hidden for privacy: diagonal lines on the surface colour.
 *
 * @param {Object} theme Colours.
 * @return {Object} ECharts decal.
 */
const hatch = theme => ({
    symbol: 'rect', symbolSize: 1, rotation: Math.PI / 4, color: theme.border,
    dashArrayX: [1, 0], dashArrayY: [2, 4],
});

/**
 * Whether a tooltip entry has no value because it was hidden for privacy.
 *
 * @param {Object} entry Tooltip entry.
 * @return {boolean} True when hidden.
 */
const isHidden = entry => entry.value === null || entry.value === undefined || Boolean(entry.data && entry.data.hidden);

/**
 * Tooltip of the charts that read along an axis: the label, then each series with its value or the
 * no-data text.
 *
 * @param {string} hiddenlabel The no-data text.
 * @return {Object} Tooltip option.
 */
const axisTooltip = hiddenlabel => ({
    trigger: 'axis',
    formatter: entries => {
        const list = Array.isArray(entries) ? entries : [entries];
        const lines = list
            .filter(entry => entry.seriesName)
            .map(entry => `${entry.marker || ''} ${entry.seriesName}: ${isHidden(entry) ? hiddenlabel : entry.value}`);
        return [list.length ? list[0].axisValueLabel : '', ...lines].join('<br>');
    },
});

/**
 * Weekday by hour heatmap in a single-hue sequential scale; a cell without a figure is hatched.
 *
 * @param {Object} config Chart figures.
 * @param {Object} theme Colours.
 * @return {Object} Option.
 */
const heatmap = (config, theme) => Object.assign(base(theme), {
    grid: {left: 4, right: 8, top: 4, bottom: 2, containLabel: true},
    tooltip: {
        position: 'top',
        formatter: entry => {
            const [hour, row, value] = entry.value;
            const where = `${config.ylabels[row]} ${config.xlabels[hour]}:00`;
            return isHidden({value, data: entry.data}) || value === '-'
                ? `${where}: ${config.hiddenlabel}`
                : `${where}: ${value} ${config.unit}`;
        },
    },
    xAxis: Object.assign({type: 'category', data: config.xlabels, splitArea: {show: false}}, axisStyle(theme),
        {axisLabel: {color: theme.muted, interval: 1}}),
    yAxis: Object.assign({type: 'category', inverse: true, data: config.ylabels}, axisStyle(theme)),
    visualMap: {
        show: false, type: 'continuous', min: 0, max: Math.max(1, config.max), inRange: {color: theme.seq},
    },
    series: [{
        type: 'heatmap', name: config.name,
        data: config.cells.map(cell => (cell[2] === null
            ? {value: [cell[0], cell[1], '-'], hidden: true, itemStyle: {color: theme.surface, decal: hatch(theme)}}
            : cell)),
        itemStyle: {borderColor: theme.surface, borderWidth: 1},
        emphasis: {itemStyle: {borderColor: theme.text, borderWidth: 1}},
    }],
});

/**
 * Bars of one series, by weekday or by hour. A bar without a figure is a hatched stub.
 *
 * @param {Object} config Chart figures.
 * @param {Object} theme Colours.
 * @return {Object} Option.
 */
const bar = (config, theme) => Object.assign(base(theme), {
    tooltip: axisTooltip(config.hiddenlabel),
    xAxis: Object.assign({type: 'category', data: config.labels}, axisStyle(theme),
        {axisLabel: {color: theme.muted, interval: config.labels.length > 7 ? 2 : 0}}),
    yAxis: Object.assign({type: 'value', minInterval: 1}, axisStyle(theme)),
    series: [{
        name: config.name, type: 'bar', barMaxWidth: 30, itemStyle: {color: theme.accent},
        data: config.values.map(value => (value === null
            ? {value: 0, hidden: true, itemStyle: {color: theme.surface, borderColor: theme.border, decal: hatch(theme)}}
            : value)),
    }],
});

const BUILDERS = {heatmap, bar};

/**
 * The ECharts option of one chart.
 *
 * @param {Object} config Chart figures from the server: kind, names, data and the no-data text.
 * @param {Object} theme Colours: text, muted, border, surface, accent, seq, palette, reducedmotion.
 * @return {Object} ECharts option.
 * @throws {Error} For an unknown kind.
 */
export const buildOption = (config, theme) => {
    if (!Object.prototype.hasOwnProperty.call(BUILDERS, config.kind)) {
        throw new Error(`Unknown chart kind: ${config.kind}`);
    }
    return BUILDERS[config.kind](config, theme);
};

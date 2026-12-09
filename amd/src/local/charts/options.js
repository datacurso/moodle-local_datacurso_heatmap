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
 * Tooltip of a bar chart: the label and the figure of the bar under the pointer, or only the no-data text
 * when its figure is hidden (the hatched placeholder bar never shows its height).
 *
 * @param {Object} config Chart figures.
 * @return {Object} Tooltip option.
 */
const barTooltip = config => ({
    trigger: 'axis',
    formatter: entries => {
        const list = Array.isArray(entries) ? entries : [entries];
        const entry = list[0];
        if (!entry) {
            return '';
        }
        if (config.values[entry.dataIndex] === null) {
            return `${entry.axisValueLabel}: ${config.hiddenlabel}`;
        }
        return `${entry.axisValueLabel}<br>${entry.marker || ''} ${entry.seriesName}: ${entry.value}`;
    },
});

/**
 * Weekday by hour heatmap in a single-hue sequential scale; a cell without a figure is hatched.
 *
 * @param {Object} config Chart figures.
 * @param {Object} theme Colours.
 * @return {Object} Option.
 */
const heatmap = (config, theme) => {
    const shown = config.cells.filter(cell => cell[2] !== null);
    const hidden = config.cells.filter(cell => cell[2] === null).map(cell => [cell[0], cell[1], 0]);
    return Object.assign(base(theme), {
        grid: {left: 4, right: 8, top: 4, bottom: 2, containLabel: true},
        tooltip: {
            position: 'top',
            formatter: entry => {
                const [hour, row, value] = entry.value;
                const where = `${config.ylabels[row]} ${config.xlabels[hour]}:00`;
                return entry.seriesIndex === 1 ? `${where}: ${config.hiddenlabel}` : `${where}: ${value} ${config.unit}`;
            },
        },
        xAxis: Object.assign({type: 'category', data: config.xlabels, splitArea: {show: false}}, axisStyle(theme),
            {axisLabel: {color: theme.muted, interval: 1}}),
        yAxis: Object.assign({type: 'category', inverse: true, data: config.ylabels}, axisStyle(theme)),
        visualMap: {
            show: false, type: 'continuous', min: 0, max: Math.max(1, config.max), seriesIndex: [0],
            inRange: {color: theme.seq},
        },
        series: [
            {
                type: 'heatmap', name: config.name, data: shown,
                itemStyle: {borderColor: theme.surface, borderWidth: 1},
                emphasis: {itemStyle: {borderColor: theme.text, borderWidth: 1}},
            },
            {
                type: 'heatmap', name: config.hiddenlabel, data: hidden,
                itemStyle: {color: theme.surface, borderColor: theme.surface, borderWidth: 1, decal: hatch(theme)},
                emphasis: {itemStyle: {borderColor: theme.text, borderWidth: 1}},
            },
        ],
    });
};

/**
 * Bars of one series, by weekday or by hour. A bar without a figure is a hatched placeholder.
 *
 * @param {Object} config Chart figures.
 * @param {Object} theme Colours.
 * @return {Object} Option.
 */
const bar = (config, theme) => {
    // A hidden bar is a hatched placeholder, a tenth of the tallest bar, behind the same slot.
    const tallest = Math.max(1, ...config.values.filter(value => value !== null));
    return Object.assign(base(theme), {
        tooltip: barTooltip(config),
        xAxis: Object.assign({type: 'category', data: config.labels}, axisStyle(theme),
            {axisLabel: {color: theme.muted, interval: config.labels.length > 7 ? 2 : 0}}),
        yAxis: Object.assign({type: 'value', minInterval: 1}, axisStyle(theme)),
        series: [
            {name: config.name, type: 'bar', barMaxWidth: 30, itemStyle: {color: theme.accent}, data: config.values},
            {
                name: config.hiddenlabel, type: 'bar', barMaxWidth: 30, barGap: '-100%',
                itemStyle: {color: theme.surface, borderColor: theme.border, borderWidth: 1, decal: hatch(theme)},
                data: config.values.map(value => (value === null ? tallest / 10 : null)),
            },
        ],
    });
};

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

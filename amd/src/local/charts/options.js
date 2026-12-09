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
 * Text safe to put in a tooltip, which ECharts prints as HTML: activity names come from teachers.
 *
 * @param {*} value Text.
 * @return {string} The text with its markup characters escaped.
 */
const escapeHtml = value => String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');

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
            return `${escapeHtml(entry.axisValueLabel)}: ${config.hiddenlabel}`;
        }
        return `${escapeHtml(entry.axisValueLabel)}<br>${entry.marker || ''} ${entry.seriesName}: ${entry.value}`;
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
            {axisLabel: {color: theme.muted, interval: config.labelinterval ?? (config.labels.length > 7 ? 2 : 0)}}),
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

/**
 * Active students per day or week, with the previous period dashed and grey. A hidden point is a
 * gap in the line; the tooltip says why.
 *
 * @param {Object} config Chart figures: names, modes (day and week) and the no-data text.
 * @param {Object} theme Colours.
 * @param {string} [mode] 'day' or 'week'; the config's own mode when missing.
 * @return {Object} Option.
 */
const line = (config, theme, mode) => {
    const data = config.modes[mode || config.mode];
    return Object.assign(base(theme), {
        legend: {top: 0, right: 0, itemWidth: 16, itemHeight: 8, textStyle: {color: theme.text}, inactiveColor: theme.muted},
        grid: {left: 4, right: 12, top: 28, bottom: 2, containLabel: true},
        tooltip: {
            trigger: 'axis',
            formatter: entries => {
                const list = (Array.isArray(entries) ? entries : [entries]).filter(entry => entry.seriesName);
                const rows = list.map(entry => {
                    const none = entry.value === null || entry.value === undefined;
                    return `${entry.marker || ''} ${entry.seriesName}: ${none ? config.hiddenlabel : entry.value}`;
                });
                return [list.length ? escapeHtml(list[0].axisValueLabel) : '', ...rows].join('<br>');
            },
        },
        xAxis: Object.assign({type: 'category', boundaryGap: false, data: data.labels}, axisStyle(theme)),
        yAxis: Object.assign({type: 'value', min: 0, minInterval: 1}, axisStyle(theme)),
        series: [
            {
                name: config.names.current, type: 'line', data: data.current, smooth: false, connectNulls: false,
                symbolSize: 5, lineStyle: {color: theme.accent, width: 2}, itemStyle: {color: theme.accent},
            },
            {
                name: config.names.previous, type: 'line', data: data.previous, smooth: false, connectNulls: false,
                symbolSize: 4, lineStyle: {color: theme.muted, width: 2, type: 'dashed'}, itemStyle: {color: theme.muted},
            },
        ],
    });
};

/**
 * Participation by type of activity: a ring with the whole percentage written beside each slice and a
 * legend with the names that switches slices off. A hidden type stays in the legend only: it has no
 * label, so it never reads "0 %".
 *
 * @param {Object} config Chart figures: items {name, value|null} and the no-data text.
 * @param {Object} theme Colours.
 * @return {Object} Option.
 */
const donut = (config, theme) => {
    const hidden = new Set(config.items.filter(item => item.value === null).map(item => item.name));
    const colours = theme.categorical || theme.palette;
    return Object.assign(base(theme), {
        legend: {bottom: 0, itemWidth: 10, itemHeight: 10, textStyle: {color: theme.text}, inactiveColor: theme.muted,
            data: config.items.map(item => item.name)},
        tooltip: {
            trigger: 'item',
            formatter: entry => {
                const figure = hidden.has(entry.name) ? config.hiddenlabel : entry.value;
                return `${entry.marker || ''} ${escapeHtml(entry.name)}: ${figure}`;
            },
        },
        series: [{
            type: 'pie', radius: ['48%', '70%'], center: ['50%', '45%'], avoidLabelOverlap: true,
            label: {
                show: true, formatter: entry => `${Math.round(entry.percent)} %`, color: theme.text, fontSize: 11, overflow: 'none',
            },
            labelLine: {show: true, lineStyle: {color: theme.border}},
            itemStyle: {borderColor: theme.surface, borderWidth: 2},
            data: config.items.map((item, index) => Object.assign({
                name: item.name,
                value: item.value === null ? 0 : item.value,
                itemStyle: {color: colours[index % colours.length]},
            }, item.value === null ? {label: {show: false}, labelLine: {show: false}} : {})),
        }],
    });
};

/**
 * Most and least visited activities as horizontal bars of the share of students that reached them,
 * the least visited in red. A row without a figure is a hatched placeholder of its own series.
 *
 * @param {Object} config Chart figures: names, unit, items {name, value|null, tone} and the no-data text.
 * @param {Object} theme Colours.
 * @return {Object} Option.
 */
const hbar = (config, theme) => {
    const unit = config.unit || '';
    const shown = (tone, color) => ({
        name: config.names[tone], type: 'bar', stack: 'ranking', barMaxWidth: 18, itemStyle: {color},
        label: {show: true, position: 'right', color: theme.text, formatter: entry => `${entry.value}${unit}`},
        data: config.items.map(item => (item.tone === tone && item.value !== null ? item.value : null)),
    });
    const hiddenRows = config.items.map(item => (item.value === null ? 10 : null));
    const names = [config.names.high, config.names.low];
    return Object.assign(base(theme), {
        legend: {top: 0, itemWidth: 12, itemHeight: 8, textStyle: {color: theme.text}, inactiveColor: theme.muted,
            data: hiddenRows.some(value => value !== null) ? [...names, config.hiddenlabel] : names},
        grid: {left: 4, right: 36, top: 24, bottom: 2, containLabel: true},
        tooltip: {
            trigger: 'axis',
            formatter: entries => {
                const list = Array.isArray(entries) ? entries : [entries];
                const entry = list.find(item => item.value !== null && item.value !== undefined);
                if (!entry) {
                    return '';
                }
                if (entry.seriesName === config.hiddenlabel) {
                    return `${escapeHtml(entry.axisValueLabel)}: ${config.hiddenlabel}`;
                }
                const label = escapeHtml(entry.axisValueLabel);
                return `${label}<br>${entry.marker || ''} ${entry.seriesName}: ${entry.value}${unit}`;
            },
        },
        xAxis: Object.assign({type: 'value', min: 0, max: 100}, axisStyle(theme)),
        yAxis: Object.assign({type: 'category', inverse: true, data: config.items.map(item => item.name)}, axisStyle(theme),
            {axisLabel: {color: theme.muted, width: 150, overflow: 'truncate'}}),
        series: [
            shown('high', theme.accent),
            shown('low', theme.danger),
            {
                name: config.hiddenlabel, type: 'bar', stack: 'ranking', barMaxWidth: 18, data: hiddenRows,
                itemStyle: {color: theme.surface, borderColor: theme.border, borderWidth: 1, decal: hatch(theme)},
            },
        ],
    });
};

const BUILDERS = {heatmap, bar, line, donut, hbar};

/**
 * The ECharts option of one chart.
 *
 * @param {Object} config Chart figures from the server: kind, names, data and the no-data text.
 * @param {Object} theme Colours: text, muted, border, surface, accent, danger, seq, categorical, palette, reducedmotion.
 * @param {string} [mode] For a line chart, 'day' or 'week'.
 * @return {Object} ECharts option.
 * @throws {Error} For an unknown kind.
 */
export const buildOption = (config, theme, mode) => {
    if (!Object.prototype.hasOwnProperty.call(BUILDERS, config.kind)) {
        throw new Error(`Unknown chart kind: ${config.kind}`);
    }
    return BUILDERS[config.kind](config, theme, mode);
};

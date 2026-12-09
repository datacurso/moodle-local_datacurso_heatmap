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
 * Draws the report's charts with Apache ECharts. Every chart card is rendered on the server with its
 * figures (as JSON in a data attribute), its accessible data table and its "View as table" button;
 * this module only paints the charts that are showing, the first time they show (a card inside a
 * hidden tab or view is painted when it opens), and wires the "View as table" buttons, which work
 * without the library. The library is loaded on demand, so a report page that shows no chart never
 * downloads it.
 *
 * @module     local_datacurso_heatmap/charts
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {buildOption} from 'local_datacurso_heatmap/local/charts/options';

const ROOT = '[data-region="datacurso-heatmap-report"]';
const CARD = '[data-region="dchm-chart-card"]';
const TARGET = '[data-region="dchm-chart"]';

/**
 * The value of a CSS custom property, in the colours of the theme in use.
 *
 * @param {CSSStyleDeclaration} style Computed style.
 * @param {string} name Property name.
 * @param {string} fallback Value when the property is not set.
 * @return {string} The colour.
 */
const colour = (style, name, fallback) => style.getPropertyValue(name).trim() || fallback;

/**
 * Colours of a chart as the browser resolves them now (light or dark, whatever the theme sets).
 *
 * @param {Element} element Element the chart is drawn in.
 * @return {Object} Theme for {@link buildOption}.
 */
const readTheme = element => {
    const style = window.getComputedStyle(element);
    const accent = colour(style, '--dchm-accent', '#0f6cbf');
    const fallback = ['#e8f1fb', '#c3dbf4', '#8dbbe9', '#4f93d6', '#1f6cb8', '#0b4a8a'];
    return {
        text: colour(style, '--dchm-text', '#333333'),
        muted: colour(style, '--dchm-muted', '#6c757d'),
        border: colour(style, '--dchm-border', '#cccccc'),
        surface: colour(style, '--dchm-surface', '#ffffff'),
        accent,
        danger: colour(style, '--dchm-danger', '#b02a37'),
        categorical: ['#257de0', '#f47230', '#00b894', '#f2a600']
            .map((value, index) => colour(style, `--dchm-cat-${index + 1}`, value)),
        seq: fallback.map((value, index) => colour(style, `--dchm-seq-${index + 1}`, value)),
        palette: [accent],
        reducedmotion: typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches,
    };
};

/**
 * The figures of a chart, from its data attribute.
 *
 * @param {Element} target The chart element.
 * @return {Object|null} The chart config, or null when it cannot be read.
 */
const readConfig = target => {
    try {
        return JSON.parse(target.dataset.config);
    } catch (e) {
        return null;
    }
};

/**
 * Whether an element is showing (not inside a hidden tab panel or view).
 *
 * @param {Element} element Element.
 * @return {boolean} True when it has a box.
 */
const showing = element => element.getClientRects().length > 0;

/**
 * Wire the "View as table" button of a card: it swaps the chart for its data table, which is also the
 * way a screen reader reads the figures.
 *
 * @param {Element} card Chart card.
 * @param {function(): void} redraw Called when the chart shows again.
 */
const wireTable = (card, redraw) => {
    const button = card.querySelector('[data-action="chart-table"]');
    const region = card.querySelector('[data-region="dchm-chart-table"]');
    const target = card.querySelector(TARGET);
    if (!button || !region || !target) {
        return;
    }
    button.addEventListener('click', () => {
        const open = region.hidden;
        region.hidden = !open;
        target.hidden = open;
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
        button.textContent = open ? button.dataset.labelHide : button.dataset.labelShow;
        if (!open) {
            redraw();
        }
    });
};

/**
 * Wire the "Per day / Per week" switch of a card: the chart and its table follow it.
 *
 * @param {Element} card Chart card.
 * @param {function(string): void} setMode Redraws the chart in a mode.
 */
const wireMode = (card, setMode) => {
    const buttons = Array.from(card.querySelectorAll('[data-action="chart-mode"]'));
    buttons.forEach(button => button.addEventListener('click', () => {
        const mode = button.dataset.mode;
        buttons.forEach(other => other.setAttribute('aria-pressed', other === button ? 'true' : 'false'));
        card.querySelectorAll('[data-table-mode]').forEach(table => {
            table.hidden = table.dataset.tableMode !== mode;
        });
        setMode(mode);
    }));
};

/**
 * Initialise the report's charts.
 *
 * @return {Promise<void>} Resolves once the charts that are showing are painted.
 */
export const init = async() => {
    const root = document.querySelector(ROOT);
    if (!root || root.dataset.chartsInitialised) {
        return;
    }
    const cards = Array.from(root.querySelectorAll(CARD));
    if (!cards.length) {
        return;
    }
    root.dataset.chartsInitialised = '1';

    /** @type {Map<Element, Object>} Painted charts by card. */
    const painted = new Map();
    let echarts = null;

    const resizeShowing = () => painted.forEach((chart, card) => {
        if (showing(card)) {
            chart.resize();
        }
    });

    const paint = async() => {
        const pending = cards.filter(card => !painted.has(card) && showing(card));
        if (pending.length) {
            if (!echarts) {
                echarts = await import('local_datacurso_heatmap/echarts');
            }
            pending.forEach(card => {
                const target = card.querySelector(TARGET);
                const config = target ? readConfig(target) : null;
                if (!config || painted.has(card) || !showing(target)) {
                    return;
                }
                const chart = echarts.init(target);
                chart.setOption(buildOption(config, readTheme(target)));
                painted.set(card, chart);
                wireMode(card, mode => chart.setOption(buildOption(config, readTheme(target), mode), true));
            });
        }
        resizeShowing();
    };

    cards.forEach(card => wireTable(card, resizeShowing));
    // The first view is already showing; the others paint when the teacher opens them.
    new MutationObserver(paint).observe(root, {attributes: true, attributeFilter: ['data-active-tab', 'data-calendar-view']});
    window.addEventListener('resize', resizeShowing);
    await paint();
};

// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

/**
 * Course-map cell selection and client-side metric switching. No control here ever navigates to
 * or acts on the course: a cell only ever dispatches a
 * `dchm:select` event with its own cmid.
 *
 * @module     local_datacurso_heatmap/map
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Read and parse the `dchm-data` JSON island, if present and valid.
 *
 * @param {Element} root Report root element.
 * @return {?Object} Parsed data, or null.
 */
const readIsland = root => {
    const island = root.querySelector('[data-region="dchm-data"]');
    if (!island) {
        return null;
    }
    if (island.dchmParsed === undefined) {
        // Parsed once per page: every module reading the island shares this one result.
        try {
            island.dchmParsed = JSON.parse(island.textContent);
        } catch (exception) {
            island.dchmParsed = null;
        }
    }
    return island.dchmParsed;
};

/**
 * Initialise the course map: roving-tabindex keyboard navigation, aria-pressed selection state,
 * and metric recolor on a `dchm:metric` custom event.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.mapInitialised) {
        return;
    }
    const cells = Array.from(root.querySelectorAll('[data-region="map-cm"]'));
    if (!cells.length) {
        return;
    }
    root.dataset.mapInitialised = '1';

    const data = readIsland(root) || {};
    const nodatalabel = (data.labels && data.labels.nodata) || '—';
    const cms = new Map();
    (Array.isArray(data.cms) ? data.cms : []).forEach(cm => cms.set(String(cm.cmid), cm));
    const metricswatchlabels = data.metricswatchlabels || {};
    const metricdirections = data.metricdirections || {};

    let activeindex = cells.findIndex(cell => cell.getAttribute('aria-pressed') === 'true');
    if (activeindex < 0) {
        activeindex = 0;
    }
    cells.forEach((cell, index) => {
        cell.tabIndex = index === activeindex ? 0 : -1;
    });

    const focusIndex = index => {
        cells[activeindex].tabIndex = -1;
        activeindex = index;
        cells[activeindex].tabIndex = 0;
        cells[activeindex].focus();
    };

    const select = index => {
        cells.forEach(cell => cell.setAttribute('aria-pressed', 'false'));
        cells[index].setAttribute('aria-pressed', 'true');
        const cmid = cells[index].dataset.cmid;
        // `type: 'cm'` lets amd/src/detail_panel.js's single
        // `dchm:select` handler branch between an activity and a section, without
        // guessing from whichever fields happen to be present in `detail`.
        root.dispatchEvent(new CustomEvent('dchm:select', {detail: {type: 'cm', cmid, cm: cms.get(cmid) || null}}));
    };

    cells.forEach((cell, index) => {
        cell.addEventListener('click', () => {
            focusIndex(index);
            select(index);
        });
        cell.addEventListener('keydown', event => {
            let next = null;
            switch (event.key) {
                case 'ArrowRight':
                case 'ArrowDown':
                    next = (index + 1) % cells.length;
                    break;
                case 'ArrowLeft':
                case 'ArrowUp':
                    next = (index - 1 + cells.length) % cells.length;
                    break;
                case 'Home':
                    next = 0;
                    break;
                case 'End':
                    next = cells.length - 1;
                    break;
                case 'Enter':
                case ' ':
                    event.preventDefault();
                    select(index);
                    return;
                default:
                    return;
            }
            event.preventDefault();
            focusIndex(next);
        });
    });

    const recolor = metric => {
        cells.forEach(cell => {
            const cm = cms.get(cell.dataset.cmid);
            const metricdata = cm && Array.isArray(cm.metrics) ? cm.metrics.find(entry => entry.name === metric) : null;
            if (!metricdata) {
                return;
            }
            // The discrete YlOrRd bucket is resolved server-side (report_page.php's
            // metric_level_bucket(), one source of truth shared with the initial server-rendered
            // markup and the 7x24 calendar) -- this only ever copies it onto data-bucket, never
            // re-derives the 0-100 -> 1-5 mapping itself.
            cell.classList.toggle('local-datacurso-heatmap-cm-nodata', metricdata.nodata);
            if (metricdata.nodata) {
                cell.removeAttribute('data-bucket');
            } else {
                cell.setAttribute('data-bucket', String(metricdata.levelbucket));
            }
            const valuenode = cell.querySelector('.local-datacurso-heatmap-cm-value');
            const display = metricdata.nodata ? '—' : metricdata.display;
            if (valuenode) {
                valuenode.textContent = display;
            }
            const name = cm.name || '';
            cell.setAttribute('aria-label', `${name}: ${metricdata.nodata ? nodatalabel : metricdata.display}`);
        });
    };

    /**
     * Switching metric changes what a bucket MEANS (a
     * bucket 5 for "tiempo" is "> 60 min", for "alcance" it is "80-100%"), so the sidebar's own
     * course-map legend must update its visible swatch labels on the same client-side switch that
     * already recolors the map -- never just the unit caption, which was the only thing this used
     * to touch. Scoped to `[data-region="sidebar-legend"]` only: the calendar's own legend
     * (`[data-region="sidebar-calendar-legend"]`) reuses the same partial but is population-based,
     * never metric-based, and must stay untouched by a map-only metric switch.
     *
     * @param {string} metric Newly selected metric name.
     */
    const updateLegendLabels = metric => {
        const labels = metricswatchlabels[metric];
        if (!Array.isArray(labels)) {
            return;
        }
        const legendroot = root.querySelector('[data-region="sidebar-legend"]');
        if (!legendroot) {
            return;
        }
        labels.forEach((label, index) => {
            const bucket = index + 1;
            const node = legendroot.querySelector(`[data-region="legend-swatch-label"][data-bucket="${bucket}"]`);
            if (node) {
                node.textContent = label;
            }
        });
    };

    /**
     * Frustration has its own colour scale, where more colour means a worse result: switching to
     * or from it repaints the map and its legend with the scale of the new metric, and shows the
     * legend note only for that scale.
     *
     * @param {string} metric Newly selected metric name.
     */
    const updateDirection = metric => {
        const direction = metricdirections[metric] || 'better';
        const targets = [
            root.querySelector('[data-region="course-map"]'),
            root.querySelector('[data-region="sidebar-legend"]'),
        ];
        targets.forEach(node => {
            if (node) {
                node.setAttribute('data-direction', direction);
            }
        });
        const note = root.querySelector('[data-region="legend-direction"]');
        if (note) {
            note.hidden = direction !== 'worse';
        }
    };

    root.addEventListener('dchm:metric', event => {
        recolor(event.detail.metric);
        updateLegendLabels(event.detail.metric);
        updateDirection(event.detail.metric);
    });
};

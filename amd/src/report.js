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
// along with Moodle. If not, see <http://www.gpl.org/licenses/>.

/**
 * Report bootstrap: wires the "actualizar ahora" refresh control (D7/DD11). The course map itself
 * (selection, keyboard navigation, metric recolor) lives in local_datcursoheatmap/map, filters in
 * local_datcursoheatmap/filters and the detail panel in local_datcursoheatmap/detail_panel — each
 * a small, independent module wired through DOM custom events, not RequireJS dependencies between
 * them (B8: no more course iframe/ResizeObserver/CSP-probe code lives here at all).
 *
 * @module     local_datcursoheatmap/report
 * @copyright  2026 DataCurso
 * @license    http://www.gpl.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Initialise the refresh control.
 *
 * @param {Object} config Localized labels for the refresh control's status text.
 */
export const init = config => {
    const root = document.querySelector('[data-region="datcursoheatmap-report"]');
    if (!root || root.dataset.reportInitialised) {
        return;
    }
    root.dataset.reportInitialised = '1';

    const button = root.querySelector('[data-region="refresh-button"]');
    if (!button) {
        return;
    }
    const status = root.querySelector('[data-region="refresh-status"]');
    const labels = (config && config.labels) || {};
    let busy = false;

    button.addEventListener('click', async() => {
        if (busy) {
            return;
        }
        busy = true;
        button.disabled = true;
        try {
            const body = new URLSearchParams({
                courseid: button.dataset.courseid,
                sesskey: button.dataset.sesskey,
            });
            const response = await fetch(button.dataset.endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                body,
            });
            const payload = await response.json();
            if (response.ok && payload.success && payload.queued) {
                if (status) {
                    status.textContent = labels.refreshqueued || '';
                }
            } else if (response.status === 429 && typeof payload.retryafter === 'number') {
                if (status) {
                    status.textContent = (labels.refreshthrottled || '%d').replace('%d', String(payload.retryafter));
                }
            } else if (status) {
                status.textContent = labels.refresherror || '';
            }
        } catch (exception) {
            if (status) {
                status.textContent = labels.refresherror || '';
            }
        } finally {
            busy = false;
            button.disabled = false;
        }
    });
};

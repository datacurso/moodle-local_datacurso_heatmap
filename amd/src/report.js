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
 * Report bootstrap: wires the "actualizar ahora" refresh control (D7/DD11) and the per-tab
 * snapshot "Calculando…" poll (initPending, report-snapshots change). The course map itself
 * (selection, keyboard navigation, metric recolor) lives in local_datacurso_heatmap/map, filters in
 * local_datacurso_heatmap/filters and the detail panel in local_datacurso_heatmap/detail_panel — each
 * a small, independent module wired through DOM custom events, not RequireJS dependencies between
 * them (B8: no more course iframe/ResizeObserver/CSP-probe code lives here at all).
 *
 * @module     local_datacurso_heatmap/report
 * @copyright  2026 DataCurso
 * @license    http://www.gpl.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Initialise the refresh control.
 *
 * @param {Object} config Localized labels for the refresh control's status text.
 */
export const init = config => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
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

/**
 * Poll every "Calculando…" tab block (report-snapshots change) until its snapshot is ready, then
 * reload the page so the tab renders the freshly built data. Each block
 * (`[data-region="snapshot-pending"]`, templates/snapshot_pending.mustache) carries its own
 * group, the page-render timestamp and the full viewkeys it waits for, since every tab has its own
 * filters. The endpoint (ajax/snapshot_status.php) answers exactly {success, ready, retryafter}.
 *
 * @param {Object} config {endpoint, courseid, sesskey, interval (ms), maxtries, labels: {timeout}}.
 */
export const initPending = config => {
    if (!config || !config.endpoint) {
        return;
    }
    const blocks = Array.from(document.querySelectorAll('[data-region="snapshot-pending"]'));
    const interval = config.interval || 5000;
    const maxtries = config.maxtries || 36;
    const labels = config.labels || {};

    blocks.forEach(block => {
        if (block.dataset.pendingInitialised) {
            return;
        }
        block.dataset.pendingInitialised = '1';
        const keys = (block.dataset.keys || '').split(',').filter(key => key !== '');
        if (!keys.length) {
            return;
        }
        let tries = 0;

        const giveUp = () => {
            block.dataset.pendingState = 'timeout';
            const text = block.querySelector('[data-region="snapshot-pending-text"]');
            if (text) {
                text.textContent = labels.timeout || '';
            }
        };

        const poll = async() => {
            tries++;
            let delay = interval;
            try {
                const body = new URLSearchParams({
                    courseid: String(config.courseid),
                    groupid: block.dataset.groupid || '0',
                    since: block.dataset.since || '0',
                    sesskey: config.sesskey,
                });
                keys.forEach(key => body.append('keys[]', key));
                const response = await fetch(config.endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body,
                });
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    giveUp();
                    return;
                }
                if (payload.ready === true) {
                    window.location.reload();
                    return;
                }
                if (typeof payload.retryafter === 'number' && payload.retryafter > 0) {
                    delay = payload.retryafter * 1000;
                }
            } catch (exception) {
                // Transient network failure: keep polling until maxtries.
            }
            if (tries >= maxtries) {
                giveUp();
                return;
            }
            setTimeout(poll, delay);
        };

        setTimeout(poll, interval);
    });
};

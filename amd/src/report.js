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
 * @var {number} Backoff multiplier cap on a transient failure: interval*1, *2, *4, then held
 * (5→10→20s at the default 5s interval).
 */
const MAX_BACKOFF_MULTIPLIER = 4;

/** @var {number} Default cap on CONSECUTIVE transient failures before giving up, independent of maxtries. */
const DEFAULT_MAX_FAILURES = 6;

/**
 * Whether an HTTP status looks like a transient server-side problem (a php-fpm restart, a gateway
 * hiccup) rather than a permanent client-side rejection (bad request, denied, not found).
 *
 * @param {number|undefined} status HTTP status code, when known.
 * @return {boolean}
 */
const isTransientStatus = status => typeof status === 'number' && status >= 500;

/**
 * Poll every "Calculando…" tab block (report-snapshots change, fix/pending-inline) until its
 * snapshot is ready, then reload the page so the tab renders the freshly built data. Each block
 * (`[data-region="snapshot-pending"]`, templates/snapshot_pending.mustache) carries its own
 * group, the page-render timestamp and the full viewkeys it waits for, since every tab has its own
 * filters. The endpoint (ajax/snapshot_status.php) answers exactly {success, ready, retryafter}.
 *
 * Three distinct outcomes per poll, never conflated:
 * - A well-formed `{success:true}` answer (ready or not) is the server's own word: honoured as-is,
 *   `retryafter` sets the next delay, and a transient-failure streak is reset.
 * - A PERMANENT failure (4xx / a parseable-but-unsuccessful body) stops polling immediately, same as
 *   before this fix -- retrying an access-denied response would never help.
 * - A TRANSIENT failure (network error, a non-JSON body -- e.g. a php-fpm restart returning an HTML
 *   502 page -- or a 5xx status) backs off (5s -> 10s -> 20s, capped) instead of either hammering the
 *   endpoint or silently spinning forever; too many in a row gives up early, same as maxtries.
 * Either giveUp() path shows the timeout text AND a "Reintentar" button (templates/
 * snapshot_pending.mustache) that resets and restarts polling from scratch.
 *
 * @param {Object} config {endpoint, courseid, sesskey, interval (ms), maxtries, maxfailures, labels: {timeout}}.
 */
export const initPending = config => {
    if (!config || !config.endpoint) {
        return;
    }
    const blocks = Array.from(document.querySelectorAll('[data-region="snapshot-pending"]'));
    const interval = config.interval || 5000;
    const maxtries = config.maxtries || 36;
    const maxfailures = config.maxfailures || DEFAULT_MAX_FAILURES;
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
        const text = block.querySelector('[data-region="snapshot-pending-text"]');
        const retry = block.querySelector('[data-region="snapshot-pending-retry"]');
        const originaltext = text ? text.textContent : '';
        let tries = 0;
        let failures = 0;

        const giveUp = () => {
            block.dataset.pendingState = 'timeout';
            if (text) {
                text.textContent = labels.timeout || '';
            }
            if (retry) {
                retry.hidden = false;
            }
        };

        const poll = async() => {
            tries++;
            let delay = interval;
            let outcome = 'wait';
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
                let payload;
                try {
                    payload = await response.json();
                } catch (parseerror) {
                    // A body that is not JSON at all (an HTML error page from a restarting php-fpm,
                    // or a proxy's own error page): never treat this as a permanent denial.
                    outcome = 'transient';
                }
                if (outcome !== 'transient') {
                    if (!response.ok) {
                        outcome = isTransientStatus(response.status) ? 'transient' : 'permanent';
                    } else if (!payload || payload.success !== true) {
                        outcome = 'permanent';
                    } else if (payload.ready === true) {
                        outcome = 'ready';
                    } else {
                        outcome = 'wait';
                        if (typeof payload.retryafter === 'number' && payload.retryafter > 0) {
                            delay = payload.retryafter * 1000;
                        }
                    }
                }
            } catch (exception) {
                // Network-level failure (offline, DNS, connection reset): also transient.
                outcome = 'transient';
            }

            if (outcome === 'ready') {
                window.location.reload();
                return;
            }
            if (outcome === 'permanent') {
                giveUp();
                return;
            }
            if (outcome === 'transient') {
                failures++;
                delay = Math.min(interval * (2 ** (failures - 1)), interval * MAX_BACKOFF_MULTIPLIER);
                if (failures >= maxfailures) {
                    giveUp();
                    return;
                }
            } else {
                // A well-formed "not ready yet" answer: the failure streak, if any, is over.
                failures = 0;
            }
            if (tries >= maxtries) {
                giveUp();
                return;
            }
            setTimeout(poll, delay);
        };

        if (retry) {
            retry.addEventListener('click', () => {
                retry.hidden = true;
                tries = 0;
                failures = 0;
                block.dataset.pendingState = 'pending';
                if (text) {
                    text.textContent = originaltext;
                }
                return poll();
            });
        }

        setTimeout(poll, interval);
    });
};

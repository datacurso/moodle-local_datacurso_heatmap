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
 * Report bootstrap: wires the "actualizar ahora" refresh control and the per-tab
 * snapshot "Calculando…" poll. The course map itself
 * (selection, keyboard navigation, metric recolor) lives in local_datacurso_heatmap/map, filters in
 * local_datacurso_heatmap/filters and the detail panel in local_datacurso_heatmap/detail_panel — each
 * a small, independent module wired through DOM custom events, not RequireJS dependencies between
 * them.
 *
 * @module     local_datacurso_heatmap/report
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Build the "new data" watcher of the refresh control: every `interval` ms it asks
 * ajax/refresh_status.php for the course's data token (the last aggregation run, the course's
 * last prepared view and the last rebuilt view of the groups the page shows) and reloads the
 * page as soon as the token differs from the one the page was rendered with, so the teacher
 * never has to reload by hand. Stops after `maxtries` checks; a
 * failed check just waits for the next one. A no-op without a status endpoint.
 *
 * @param {Object} config Init config: statusendpoint, token, groupids, interval, maxtries.
 * @param {Object} button The refresh button (carries courseid and sesskey).
 * @return {Function} Starts watching; calling it again while watching does nothing.
 */
const watchForNewData = (config, button) => {
    let watching = false;
    return () => {
        if (watching || !config.statusendpoint) {
            return;
        }
        watching = true;
        const interval = config.interval || 15000;
        const maxtries = config.maxtries || 40;
        let tries = 0;
        const body = new URLSearchParams({courseid: button.dataset.courseid, sesskey: button.dataset.sesskey});
        // The groups the page shows: their views are rebuilt on their own, outside the course build.
        (Array.isArray(config.groupids) ? config.groupids : []).forEach(groupid => {
            body.append('groupids[]', String(groupid));
        });
        const check = async() => {
            tries++;
            try {
                const response = await fetch(config.statusendpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body,
                });
                const payload = await response.json();
                if (response.ok && payload.success && payload.token && payload.token !== config.token) {
                    window.location.reload();
                    return;
                }
            } catch (exception) {
                // A failed check waits for the next one.
            }
            if (tries < maxtries) {
                setTimeout(check, interval);
            } else {
                watching = false;
            }
        };
        setTimeout(check, interval);
    };
};

/**
 * Initialise the refresh control.
 *
 * @param {Object} config Localized labels for the refresh control's status text, plus the
 *      status endpoint, data token, interval and maxtries of the "new data" watcher.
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
    const watch = watchForNewData(config || {}, button);
    // A view served while its data is updated in the background refreshes itself when it ends.
    if (root.querySelector('[data-region="freshness-stale"]')) {
        watch();
    }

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
                watch();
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

/** @var {number} Most keys the status endpoint accepts in one poll (snapshot_status_endpoint::MAX_KEYS). */
const MAX_KEYS_PER_POLL = 10;

/**
 * Group the pending blocks that wait on the same group and render time, so each group is polled
 * once with the union of its keys (at most {@link MAX_KEYS_PER_POLL} keys per poll).
 *
 * @param {Array<HTMLElement>} blocks Pending blocks not wired yet.
 * @return {Array<{groupid: string, since: string, keys: Array<string>, blocks: Array<HTMLElement>}>}
 */
const groupPendingBlocks = blocks => {
    const groups = [];
    blocks.forEach(block => {
        const keys = (block.dataset.keys || '').split(',').filter(key => key !== '');
        if (!keys.length) {
            return;
        }
        const groupid = block.dataset.groupid || '0';
        const since = block.dataset.since || '0';
        let group = groups.find(candidate => candidate.groupid === groupid && candidate.since === since
            && new Set([...candidate.keys, ...keys]).size <= MAX_KEYS_PER_POLL);
        if (!group) {
            group = {groupid, since, keys: [], blocks: []};
            groups.push(group);
        }
        keys.forEach(key => {
            if (!group.keys.includes(key)) {
                group.keys.push(key);
            }
        });
        group.blocks.push(block);
    });
    return groups;
};

/**
 * Poll every "Calculando…" tab block until its
 * snapshot is ready, then reload the page so the tab renders the freshly built data. Each block
 * (`[data-region="snapshot-pending"]`, templates/snapshot_pending.mustache) carries its own
 * group, the page-render timestamp and the full viewkeys it waits for, since every tab has its own
 * filters. Blocks that share a group and render time are polled together, once, with the union of
 * their keys, so a page with several pending tabs makes one request per poll instead of one per
 * tab. The endpoint (ajax/snapshot_status.php) answers exactly {success, ready, retryafter}.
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
 * snapshot_pending.mustache) on every block of the group; any of them restarts polling from scratch.
 *
 * @param {Object} config {endpoint, courseid, sesskey, interval (ms), maxtries, maxfailures, labels: {timeout}}.
 */
export const initPending = config => {
    if (!config || !config.endpoint) {
        return;
    }
    const blocks = Array.from(document.querySelectorAll('[data-region="snapshot-pending"]'))
        .filter(block => !block.dataset.pendingInitialised);
    const interval = config.interval || 5000;
    const maxtries = config.maxtries || 36;
    const maxfailures = config.maxfailures || DEFAULT_MAX_FAILURES;
    const labels = config.labels || {};

    blocks.forEach(block => {
        block.dataset.pendingInitialised = '1';
    });

    groupPendingBlocks(blocks).forEach(group => {
        const parts = group.blocks.map(block => {
            const text = block.querySelector('[data-region="snapshot-pending-text"]');
            return {
                block,
                text,
                retry: block.querySelector('[data-region="snapshot-pending-retry"]'),
                originaltext: text ? text.textContent : '',
            };
        });
        let tries = 0;
        let failures = 0;

        const giveUp = () => {
            parts.forEach(({block, text, retry}) => {
                block.dataset.pendingState = 'timeout';
                if (text) {
                    text.textContent = labels.timeout || '';
                }
                if (retry) {
                    retry.hidden = false;
                }
            });
        };

        const poll = async() => {
            tries++;
            let delay = interval;
            let outcome = 'wait';
            try {
                const body = new URLSearchParams({
                    courseid: String(config.courseid),
                    groupid: group.groupid,
                    since: group.since,
                    sesskey: config.sesskey,
                });
                group.keys.forEach(key => body.append('keys[]', key));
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

        parts.forEach(({retry}) => {
            if (!retry) {
                return;
            }
            retry.addEventListener('click', () => {
                parts.forEach(part => {
                    if (part.retry) {
                        part.retry.hidden = true;
                    }
                    part.block.dataset.pendingState = 'pending';
                    if (part.text) {
                        part.text.textContent = part.originaltext;
                    }
                });
                tries = 0;
                failures = 0;
                return poll();
            });
        });

        setTimeout(poll, interval);
    });
};

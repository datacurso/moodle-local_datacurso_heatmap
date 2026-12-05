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

import {getRefreshStatus, getSnapshotStatus, requestRefresh} from './local/report/repository';

/**
 * The groups the page shows, as numbers.
 *
 * @param {Object} config Init config.
 * @return {Array<number>}
 */
const pageGroupIds = config => {
    if (!Array.isArray(config.groupids)) {
        return [];
    }
    return config.groupids.map(groupid => Number(groupid));
};

/**
 * Build the "new data" watcher of the refresh control: every `interval` ms it asks the
 * local_datacurso_heatmap_get_refresh_status web service for the course's data token (the last
 * aggregation run, the course's last prepared view and the last rebuilt view of the groups the
 * page shows) and reloads the page as soon as the token differs from the one the page was
 * rendered with, so the teacher never has to reload by hand. Stops after `maxtries` checks; a
 * failed check just waits for the next one. A no-op without a page token.
 *
 * @param {Object} config Init config: token, groupids, interval, maxtries.
 * @param {number} courseid Course of the report.
 * @return {Function} Starts watching; calling it again while watching does nothing.
 */
const watchForNewData = (config, courseid) => {
    let watching = false;
    return () => {
        if (watching || !config.token) {
            return;
        }
        watching = true;
        const interval = config.interval || 15000;
        const maxtries = config.maxtries || 40;
        // The groups the page shows: their views are rebuilt on their own, outside the course build.
        const groupids = pageGroupIds(config);
        let tries = 0;
        const check = async() => {
            tries++;
            try {
                const result = await getRefreshStatus(courseid, groupids);
                if (result && result.token && result.token !== config.token) {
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
 * The status text of a "Refresh now" answer: queued, wait N seconds, or an error.
 *
 * @param {Object} result Answer of the refresh web service.
 * @param {Object} labels Localized labels.
 * @return {string}
 */
const refreshText = (result, labels) => {
    if (result && result.queued) {
        return labels.refreshqueued || '';
    }
    if (result && typeof result.retryafter === 'number' && result.retryafter > 0) {
        const template = labels.refreshthrottled || '%d';
        return template.replace('%d', String(result.retryafter));
    }
    return labels.refresherror || '';
};

/**
 * Initialise the refresh control.
 *
 * @param {Object} config Localized labels for the refresh control's status text, plus the data
 *      token, groups, interval and maxtries of the "new data" watcher.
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
    const courseid = Number(button.dataset.courseid);
    let busy = false;
    const watch = watchForNewData(config || {}, courseid);
    // A view served while its data is updated in the background refreshes itself when it ends.
    if (root.querySelector('[data-region="freshness-stale"]')) {
        watch();
    }

    const showStatus = text => {
        if (status) {
            status.textContent = text;
        }
    };

    button.addEventListener('click', async() => {
        if (busy) {
            return;
        }
        busy = true;
        button.disabled = true;
        try {
            const result = await requestRefresh(courseid);
            showStatus(refreshText(result, labels));
            if (result && result.queued) {
                watch();
            }
        } catch (exception) {
            showStatus(labels.refresherror || '');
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

/** @var {Array<string>} Error codes of a server-side failure worth retrying (not a refusal). */
const TRANSIENT_ERRORCODES = ['statusfailed'];

/**
 * Whether a failed poll is worth retrying: a network error, a response that is not the web
 * service's own answer (an HTML 502 page from a restarting php-fpm) or an unexpected server error.
 * A refusal with its own error code (denied, invalid request, unavailable) is permanent.
 *
 * @param {Object|undefined} error What core/ajax rejected with.
 * @return {boolean}
 */
const isTransientFailure = error => {
    if (!error || typeof error.errorcode !== 'string') {
        return true;
    }
    return TRANSIENT_ERRORCODES.includes(error.errorcode);
};

/** @var {number} Most keys the status web service accepts in one poll (snapshot_status_endpoint::MAX_KEYS). */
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
 * Ask once whether a group of pending blocks is ready.
 *
 * @param {number} courseid Course of the report.
 * @param {Object} group Pending group from {@link groupPendingBlocks}.
 * @return {Promise<{outcome: string, retryafter: number}>} Outcome: ready, wait, permanent or transient.
 */
const pollOnce = async(courseid, group) => {
    try {
        const result = await getSnapshotStatus(courseid, Number(group.groupid), Number(group.since), group.keys);
        if (result && result.ready === true) {
            return {outcome: 'ready', retryafter: 0};
        }
        let retryafter = 0;
        if (result && typeof result.retryafter === 'number' && result.retryafter > 0) {
            retryafter = result.retryafter;
        }
        return {outcome: 'wait', retryafter};
    } catch (error) {
        if (isTransientFailure(error)) {
            return {outcome: 'transient', retryafter: 0};
        }
        return {outcome: 'permanent', retryafter: 0};
    }
};

/**
 * Poll every "Calculando…" tab block until its
 * snapshot is ready, then reload the page so the tab renders the freshly built data. Each block
 * (`[data-region="snapshot-pending"]`, templates/snapshot_pending.mustache) carries its own
 * group, the page-render timestamp and the full viewkeys it waits for, since every tab has its own
 * filters. Blocks that share a group and render time are polled together, once, with the union of
 * their keys, so a page with several pending tabs makes one request per poll instead of one per
 * tab. The web service (local_datacurso_heatmap_get_snapshot_status) answers {ready, retryafter}.
 *
 * Three distinct outcomes per poll, never conflated:
 * - An answer (ready or not) is the server's own word: honoured as-is, `retryafter` sets the next
 *   delay, and a transient-failure streak is reset.
 * - A PERMANENT failure (a refusal with its own error code: denied, invalid, unavailable) stops
 *   polling immediately -- retrying an access-denied response would never help.
 * - A TRANSIENT failure (network error, a response that is not the web service's answer -- e.g. a
 *   php-fpm restart returning an HTML 502 page -- or an unexpected server error) backs off
 *   (5s -> 10s -> 20s, capped) instead of either hammering the server or silently spinning
 *   forever; too many in a row gives up early, same as maxtries.
 * Either giveUp() path shows the timeout text AND a "Reintentar" button (templates/
 * snapshot_pending.mustache) on every block of the group; any of them restarts polling from scratch.
 *
 * @param {Object} config {courseid, interval (ms), maxtries, maxfailures, labels: {timeout}}.
 */
export const initPending = config => {
    if (!config || !config.courseid) {
        return;
    }
    const courseid = Number(config.courseid);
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
            const {outcome, retryafter} = await pollOnce(courseid, group);
            let delay = interval;
            if (retryafter > 0) {
                delay = retryafter * 1000;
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

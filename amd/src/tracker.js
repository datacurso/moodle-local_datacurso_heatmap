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
 * Best-effort, element-based course telemetry. No page text or coordinates.
 *
 * @module     local_datcursoheatmap/tracker
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

let initialized = false;
const INTERVAL = 20000;
const IDLE = 30000;
const MAX_QUEUE = 300;
const MAX_BATCH = 100;

/**
 * Initialise one tracker in a top-level, authorised course page.
 *
 * @param {Object} config Server-generated course, module and session configuration.
 */
export const init = config => {
    if (initialized || window.self !== window.top || !Number.isInteger(config.courseid) ||
            config.courseid <= 1 || !globalThis.crypto?.getRandomValues) {
        return;
    }
    initialized = true;
    const allowed = new Set(config.cmids.map(Number));
    const currentcm = Number(config.cmid) || null;
    let queue = [];
    let busy = false;
    let stopped = false;
    let lastsample = performance.now();
    let lastactivity = lastsample;
    let visible = document.visibilityState === 'visible' && document.hasFocus();
    let seconds = 0;
    let peakdepth = 0;
    let sentdepth = 0;

    // UUIDs are stable across retries. The server deduplicates (userid, eventid).
    const uuid = () => {
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
    };

    const enqueue = (type, cmid, value) => {
        if (stopped || queue.length >= MAX_QUEUE) {
            return;
        }
        queue.push({
            eventid: uuid(),
            event_type: type,
            cmid,
            element_selector: cmid ? '#module-' + cmid : '#region-main',
            value,
        });
    };

    const accrue = () => {
        const now = performance.now();
        if (visible) {
            // Cap both inactivity and abnormal timer gaps (sleep/suspended browser).
            seconds += Math.max(0, Math.min(now, lastactivity + IDLE) - lastsample) / 1000;
            seconds = Math.min(seconds, 60);
        }
        lastsample = now;
    };

    const interact = () => {
        accrue();
        lastactivity = performance.now();
    };

    const measureScroll = () => {
        if (!visible) {
            return;
        }
        interact();
        const root = document.scrollingElement || document.documentElement;
        const height = root.scrollHeight;
        const viewport = root.clientHeight || window.innerHeight;
        // Percentage of the document reached; short documents are already fully visible.
        const depth = height <= viewport ? 100 : Math.round((root.scrollTop + viewport) / height * 100);
        peakdepth = Math.max(peakdepth, Math.max(0, Math.min(100, depth)));
    };

    const sample = () => {
        accrue();
        const whole = Math.floor(seconds);
        if (whole > 0) {
            enqueue('time', currentcm, whole);
            seconds -= whole;
        }
        if (peakdepth > sentdepth) {
            enqueue('scroll', currentcm, peakdepth);
            sentdepth = peakdepth;
        }
    };

    const discard = batch => {
        const ids = new Set(batch.map(event => event.eventid));
        queue = queue.filter(event => !ids.has(event.eventid));
    };

    const flush = async (leaving = false) => {
        if (stopped || !queue.length || (!leaving && busy)) {
            return;
        }
        const batch = queue.slice(0, MAX_BATCH);
        const body = new URLSearchParams({
            courseid: String(config.courseid),
            sesskey: config.sesskey,
            events: JSON.stringify(batch),
        });

        if (leaving && typeof navigator.sendBeacon === 'function') {
            try {
                if (navigator.sendBeacon(config.endpoint, body)) {
                    // A queued beacon is NOT a server acknowledgement. Delivery is best effort.
                    discard(batch);
                    return;
                }
            } catch {
                // Some browser policies reject beacons. Fall back to a keepalive request.
            }
        }
        if (busy) {
            return;
        }
        busy = true;
        try {
            const response = await fetch(config.endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                body,
                keepalive: leaving,
            });
            if (response.ok && (await response.json()).success === true) {
                discard(batch);
            } else if ([400, 401, 403, 413].includes(response.status)) {
                // Do not loop forever on invalid sessions, changed access or malformed events.
                discard(batch);
                if ([401, 403].includes(response.status)) {
                    stopped = true;
                    queue = [];
                }
            }
        } catch {
            // Keep stable IDs in memory for the next 20-second tick; never block navigation.
        } finally {
            busy = false;
        }
    };

    document.addEventListener('click', event => {
        if (!visible) {
            return;
        }
        interact();
        const element = event.target.closest?.('.activity[id^="module-"], .activity[data-id], [data-cmid]');
        if (!element) {
            return;
        }
        const match = /^module-(\d+)$/.exec(element.id || '');
        const cmid = Number(match ? match[1] : element.dataset.cmid || element.dataset.id);
        if (Number.isSafeInteger(cmid) && allowed.has(cmid)) {
            enqueue('click', cmid, 1);
        }
    }, {capture: true});
    document.addEventListener('scroll', measureScroll, {passive: true});
    document.addEventListener('pointerdown', interact, {passive: true});
    document.addEventListener('keydown', interact);

    document.addEventListener('visibilitychange', () => {
        sample();
        visible = document.visibilityState === 'visible' && document.hasFocus();
        lastsample = performance.now();
        if (visible) {
            lastactivity = lastsample;
        } else {
            void flush(true);
        }
    });
    window.addEventListener('blur', () => {
        sample();
        visible = false;
    });
    window.addEventListener('focus', () => {
        lastsample = performance.now();
        lastactivity = lastsample;
        visible = document.visibilityState === 'visible';
    });
    // pagehide works with the back/forward cache, unlike an unconditional beforeunload listener.
    window.addEventListener('pagehide', () => {
        sample();
        visible = false;
        void flush(true);
    });
    window.addEventListener('pageshow', () => {
        lastsample = performance.now();
        lastactivity = lastsample;
        visible = document.visibilityState === 'visible' && document.hasFocus();
    });
    window.setInterval(() => {
        sample();
        void flush();
    }, INTERVAL);
};

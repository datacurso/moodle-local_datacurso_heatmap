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
 * Best-effort, per-visit activity summary. No page text, coordinates or clicks.
 *
 * One summary per page visit carries the active time and the deepest scroll reached, plus the
 * rage and dead click readings only when an administrator turned frustration capture on. It is
 * sent when the student leaves the page, with a periodic backup send while the page stays open.
 * Both sends go to the save visits web service (local/tracker/repository). A summary leaves the
 * browser only once the server confirmed it stored it.
 *
 * @module     local_datacurso_heatmap/tracker
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import FrustrationDetector from './local/tracker/frustration';
import PendingStore from './local/tracker/pending_store';
import {OUTCOME, saveVisits, sendOnLeave} from './local/tracker/repository';

let initialized = false;
const INTERVAL = 60000; // Fallback when the server does not send config.interval (60s default).
const IDLE = 30000; // Fallback when the server does not send config.idle.
const MAX_PENDING = 20; // Unacknowledged summary segments kept; the server accepts the same number per request.
const MAX_READINGS = 20; // Frustration readings per segment; the server enforces the same bound.
const MAX_SECONDS = 3600; // A segment's active time is capped at one hour.
const MOVE_THROTTLE = 1000; // Mouse movement marks activity at most once per second.

/**
 * A finite number above zero, or the fallback.
 *
 * @param {*} value Value sent by the server.
 * @param {number} fallback Used when the value is not usable.
 * @return {number} The value or the fallback.
 */
const positiveNumber = (value, fallback) => Number.isFinite(value) && value > 0 ? value : fallback;

/**
 * An integer above zero, or the fallback.
 *
 * @param {*} value Value sent by the server.
 * @param {?number} fallback Used when the value is not usable.
 * @return {?number} The value or the fallback.
 */
const positiveInteger = (value, fallback) => Number.isInteger(value) && value > 0 ? value : fallback;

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
    const currentcm = Number(config.cmid) || null;
    // The book chapter on screen, when this page is one; the server checks it belongs to the book.
    const currentchapter = positiveInteger(config.chapterid, null);
    const interval = positiveNumber(config.interval, INTERVAL);
    const idle = positiveNumber(config.idle, IDLE);
    const types = new Set(Array.isArray(config.types) ? config.types : ['scroll', 'time']);
    // Sealed summary segments not yet acknowledged by the server, oldest first. A segment that
    // was ever transmitted is frozen (`sent`): its visit and sequence number fix the server-side
    // row identifiers, so it is only ever resent unchanged.
    let pending = [];
    let busy = false;
    // Segments carried by an exit (keepalive) request still waiting for its answer, so the
    // several lifecycle signals of one exit do not send them again.
    const leavinginflight = new Set();
    let stopped = false;
    let lastsample = performance.now();
    let lastactivity = lastsample;
    let visible = document.visibilityState === 'visible' && document.hasFocus();
    // The open segment: what was measured since the last sealed one.
    let seconds = 0;
    let peakdepth = 0;
    let sentdepth = 0;
    let readings = [];
    let seq = 0;

    // UUIDs are stable across retries. The server deduplicates (userid, eventid).
    const uuid = () => {
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        // Standard RFC 4122 v4 UUID bit-twiddling: set the version (0100) and variant (10) bits.
        /* eslint-disable no-bitwise */
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        /* eslint-enable no-bitwise */
        const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
    };

    // One identifier per page visit; with the segment number it keys every stored row.
    const visitid = uuid();

    const recordFrustration = (type, value, elementkind) => {
        if (stopped || readings.length >= MAX_READINGS || !types.has('frustration')) {
            return;
        }
        readings.push({'event_type': type, value, 'element_kind': elementkind});
    };

    // Frustration capture is gated end-to-end by the server: config::track_types()
    // only ever includes 'frustration' in config.types once the element_kind column actually
    // exists (config::frustration_schema_ready()) AND an admin enabled it. Nothing below runs at
    // all otherwise -- no listeners, no per-click bookkeeping -- so this is a strict no-op on any
    // site that has not yet been upgraded to the frustration schema.
    const frustrationEnabled = types.has('frustration');
    let detector = null;
    if (frustrationEnabled && typeof document.querySelector === 'function') {
        const region = document.querySelector('#region-main');
        detector = new FrustrationDetector(region, recordFrustration);
    }

    const accrue = () => {
        const now = performance.now();
        if (visible) {
            // Cap both inactivity and abnormal timer gaps (sleep/suspended browser, a
            // long-throttled background tab catching up in one jump).
            seconds += Math.max(0, Math.min(now, lastactivity + idle) - lastsample) / 1000;
            seconds = Math.min(seconds, MAX_SECONDS);
        }
        lastsample = now;
    };

    const interact = () => {
        accrue();
        lastactivity = performance.now();
    };

    // Reading while only moving the mouse is still reading: count movement as activity, at most
    // once per MOVE_THROTTLE so a continuous movement costs next to nothing.
    const move = () => {
        if (visible && performance.now() - lastactivity >= MOVE_THROTTLE) {
            interact();
        }
    };

    const measureDepth = () => {
        const root = document.scrollingElement || document.documentElement;
        const height = root.scrollHeight;
        const viewport = root.clientHeight || window.innerHeight;
        // Percentage of the document reached; short documents are already fully visible.
        const depth = height <= viewport ? 100 : Math.round((root.scrollTop + viewport) / height * 100);
        peakdepth = Math.max(peakdepth, Math.max(0, Math.min(100, depth)));
    };

    const measureScroll = () => {
        if (!visible) {
            return;
        }
        interact();
        measureDepth();
    };

    // A page that fits the viewport never fires a scroll event, yet it is entirely on screen:
    // record it as fully read. Not an interaction, so it adds no active time.
    const measureFit = () => {
        const root = document.scrollingElement || document.documentElement;
        if (visible && root && root.scrollHeight <= (root.clientHeight || window.innerHeight)) {
            measureDepth();
        }
    };

    // Close the open segment into the pending list. While the newest pending segment has never
    // been transmitted it absorbs the new readings, so a visit whose sends keep failing still
    // ends up as one summary.
    const seal = (leaving = false) => {
        accrue();
        if (detector) {
            detector.settle(leaving);
        }
        const whole = types.has('time') ? Math.floor(seconds) : 0;
        const scroll = types.has('scroll') && peakdepth > sentdepth ? peakdepth : null;
        if (!whole && scroll === null && !readings.length) {
            return;
        }
        const last = pending[pending.length - 1];
        if (last && !last.sent && last.seconds + whole <= MAX_SECONDS &&
                last.frustration.length + readings.length <= MAX_READINGS) {
            last.seconds += whole;
            last.scroll = scroll === null ? last.scroll : scroll;
            last.frustration.push(...readings);
        } else if (pending.length < MAX_PENDING) {
            seq += 1;
            pending.push({visitid, seq, cmid: currentcm, chapterid: currentchapter, seconds: whole, scroll,
                frustration: readings, sent: false});
        } else {
            // Keep measuring in the open segment until a pending one is acknowledged.
            return;
        }
        seconds -= whole;
        sentdepth = scroll === null ? sentdepth : scroll;
        readings = [];
    };

    // The wire shape of one segment: no internal flags, no empty frustration list, and a chapter
    // only on a book chapter page.
    const summary = segment => {
        const wire = {
            visitid: segment.visitid,
            seq: segment.seq,
            cmid: segment.cmid,
            seconds: segment.seconds,
            scroll: segment.scroll,
        };
        if (segment.chapterid) {
            wire.chapterid = segment.chapterid;
        }
        if (segment.frustration.length) {
            wire.frustration = segment.frustration;
        }
        return wire;
    };

    // Pending segments are mirrored in the browser's storage, so a visit whose tab closed while
    // offline is sent on the next visit to the course.
    const userid = Number.isInteger(config.userid) && config.userid > 0 ? config.userid : null;
    const store = new PendingStore(userid, config.courseid, visitid);

    const persist = () => {
        const segments = pending.map(segment => ({...summary(segment), sent: segment.sent}));
        store.save(segments);
    };

    const discard = batch => {
        pending = pending.filter(segment => !batch.includes(segment));
        persist();
    };

    // A segment only leaves the queue (and the browser storage) once the server confirmed it
    // stored it, or once the server said it is invalid. When the student may not be tracked here
    // the tracker stops for the rest of the page and keeps nothing.
    const settle = (batch, outcome) => {
        if (outcome === OUTCOME.stored || outcome === OUTCOME.discard) {
            discard(batch);
        } else if (outcome === OUTCOME.stop) {
            stopped = true;
            pending = [];
            persist();
        }
    };

    // Send every pending segment in one request: the web service through core/ajax while the page
    // is open, a keepalive request (or beacon) to the same service when the student leaves. On
    // exit a keepalive request still gets its answer while the browser keeps the page alive; when
    // it does not, the segments stay stored for the next visit, where the server stores them once.
    const transmit = async(batch, leaving) => {
        const wire = batch.map(summary);
        if (leaving) {
            batch.forEach(segment => leavinginflight.add(segment));
        } else {
            busy = true;
        }
        let outcome = OUTCOME.retry;
        try {
            if (leaving) {
                outcome = await sendOnLeave(config.courseid, config.sesskey, wire);
            } else {
                outcome = await saveVisits(config.courseid, wire);
            }
        } finally {
            if (leaving) {
                batch.forEach(segment => leavinginflight.delete(segment));
            } else {
                busy = false;
            }
        }
        settle(batch, outcome);
    };

    const flush = async(leaving = false) => {
        if (stopped) {
            return;
        }
        seal(leaving);
        persist();
        if (!pending.length || (!leaving && busy) || pending.every(segment => leavinginflight.has(segment))) {
            return;
        }
        const batch = pending.slice();
        batch.forEach(segment => {
            segment.sent = true;
        });
        persist();
        if (leaving && navigator.onLine === false) {
            // A request queued while offline is lost: keep the segments for the next visit.
            return;
        }
        await transmit(batch, leaving);
    };

    // Clicks themselves are never recorded. With frustration capture on, a click on the
    // activity's own content is checked for rage and dead clicks; otherwise no click listener
    // exists at all (pointerdown already marks the student as active).
    if (detector && currentcm) {
        document.addEventListener('click', event => {
            if (!visible) {
                return;
            }
            interact();
            detector.handleClick(event && event.target);
        }, {capture: true});
    }
    document.addEventListener('scroll', measureScroll, {passive: true});
    window.addEventListener('load', measureFit);
    measureFit();
    document.addEventListener('pointerdown', interact, {passive: true});
    document.addEventListener('mousemove', move, {passive: true});
    document.addEventListener('keydown', interact);

    document.addEventListener('visibilitychange', () => {
        accrue();
        visible = document.visibilityState === 'visible' && document.hasFocus();
        lastsample = performance.now();
        if (visible) {
            lastactivity = lastsample;
            // A page opened in a background tab is only on screen from now on.
            measureFit();
        } else {
            void flush(true);
        }
    });
    window.addEventListener('blur', () => {
        accrue();
        visible = false;
    });
    window.addEventListener('focus', () => {
        lastsample = performance.now();
        lastactivity = lastsample;
        visible = document.visibilityState === 'visible';
        // A page opened in an unfocused window is only being read from now on.
        measureFit();
    });
    // The pagehide event works with the back/forward cache, unlike an unconditional beforeunload listener.
    window.addEventListener('pagehide', () => {
        accrue();
        visible = false;
        void flush(true);
    });
    window.addEventListener('pageshow', () => {
        lastsample = performance.now();
        lastactivity = lastsample;
        visible = document.visibilityState === 'visible' && document.hasFocus();
    });
    // Backup send while the page stays open.
    window.setInterval(() => {
        void flush();
    }, interval);

    pending = store.claim(MAX_PENDING, 2 * interval);
    if (pending.length) {
        void flush();
    }
};

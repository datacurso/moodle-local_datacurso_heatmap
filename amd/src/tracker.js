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
 * A summary leaves the browser only once the server confirmed it stored it.
 * The server stores each summary as the same 'time' and 'scroll' rows it always stored.
 *
 * @module     local_datacurso_heatmap/tracker
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

let initialized = false;
const INTERVAL = 60000; // Fallback when the server does not send config.interval (60s default).
const IDLE = 30000; // Fallback when the server does not send config.idle.
const MAX_PENDING = 20; // Unacknowledged summary segments kept; the server accepts the same number per request.
const MAX_READINGS = 20; // Frustration readings per segment; the server enforces the same bound.
const MAX_SECONDS = 3600; // A segment's active time is capped at one hour.
const STORAGE_PREFIX = 'local_datacurso_heatmap/pending/'; // Then <userid>/<courseid>/<visitid>.
const MAX_STORED_AGE = 7 * 24 * 3600 * 1000; // Unsent summaries older than a week are dropped.
const MOVE_THROTTLE = 1000; // Mouse movement marks activity at most once per second.
const FRUSTRATION_WINDOW = 1000; // Rage-click burst window: "<1 second".
const RAGE_MIN_CLICKS = 3; // Rage-click detection threshold.
const RAGE_MAX_CLICKS = 50; // Sanity ceiling on a reported burst; the server enforces the same bound.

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
    const currentchapter = Number.isInteger(config.chapterid) && config.chapterid > 0 ? config.chapterid : null;
    const interval = Number.isFinite(config.interval) && config.interval > 0 ? config.interval : INTERVAL;
    const idle = Number.isFinite(config.idle) && config.idle > 0 ? config.idle : IDLE;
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

    // Closed, deliberately coarse vocabulary (config::VALID_ELEMENT_KINDS on the server) -- never
    // a CSS selector, DOM path or element text ever leaves the browser. Order matters: the first matching kind wins.
    const KIND_SELECTORS = [
        ['heading', 'h1,h2,h3,h4,h5,h6,[role="heading"]'],
        ['image', 'img,svg,picture,[role="img"]'],
        ['media', 'video,audio,source,track'],
        ['embed', 'iframe,embed,object'],
        ['formfield', 'input,select,textarea,fieldset,legend,output'],
        ['button', 'button,[role="button"]'],
        ['link', 'a,[role="link"]'],
        ['text', 'p,span,li,dt,dd,blockquote,figcaption,strong,em,small,mark,cite,time,code,pre,td,th'],
    ];

    // A tiny, self-contained "closest ancestor matches one of these selectors" walk. Deliberately
    // not Element.prototype.closest()/matches(): it only ever needs to recognise the handful of
    // simple selector shapes above (bare tag name, [attr], [attr="value"]), and staying
    // independent of the DOM API keeps this classification logic testable with the plain object
    // harness this plugin's other Node tests already use (no jsdom dependency).
    const matchesSelector = (el, selector) => {
        const attr = selector.match(/^\[([a-z-]+)(?:="([^"]*)")?\]$/i);
        if (attr) {
            const value = el.getAttribute ? el.getAttribute(attr[1]) : null;
            return value !== null && value !== undefined && (attr[2] === undefined || value === attr[2]);
        }
        return typeof el.tagName === 'string' && el.tagName.toLowerCase() === selector.toLowerCase();
    };

    const closestMatch = (el, selectorlist) => {
        const selectors = selectorlist.split(',');
        for (let node = el; node; node = node.parentElement || null) {
            if (selectors.some(selector => matchesSelector(node, selector))) {
                return true;
            }
        }
        return false;
    };

    /**
     * Spike-derived rule (task 3.1), refined so the closed vocabulary's own 'link'/'button' kinds
     * are reachable rather than dead code: a plain `<a>`/`<button>`/form control only counts as
     * interactive while it is actually operable (an `<a>` needs `href`; a `<button>`/form control
     * must not be `disabled`) -- a link with no destination or a disabled control is exactly the
     * "looks clickable, does nothing" case rage/dead-click detection exists to surface. `label`,
     * `summary`, the listed ARIA widget roles, an explicit `[onclick]` and a non-negative
     * `tabindex` are always interactive, unconditionally, per the spike list. Walks the ancestor
     * chain, since a click on an icon INSIDE a real link/button must still count as hitting that
     * link/button.
     *
     * @param {Object} el Clicked element (or an ancestor during the walk).
     * @return {boolean} True if this element, or an ancestor, is genuinely interactive.
     */
    const isInteractiveElement = el => {
        for (let node = el; node; node = node.parentElement || null) {
            const tag = typeof node.tagName === 'string' ? node.tagName.toLowerCase() : '';
            const attr = name => (node.getAttribute ? node.getAttribute(name) : null);
            if (tag === 'a' && attr('href') !== null) {
                return true;
            }
            if (['button', 'input', 'select', 'textarea'].includes(tag) && attr('disabled') === null) {
                return true;
            }
            if (['label', 'summary'].includes(tag)) {
                return true;
            }
            if (['button', 'link', 'tab', 'menuitem'].includes(attr('role'))) {
                return true;
            }
            if (attr('onclick') !== null) {
                return true;
            }
            const tabindex = Number(attr('tabindex'));
            if (attr('tabindex') !== null && Number.isFinite(tabindex) && tabindex >= 0) {
                return true;
            }
        }
        return false;
    };

    /**
     * Whether a non-interactive element still LOOKS clickable, so a click on it that does nothing
     * is an unanswered click: a link without destination, a disabled button or form control, a
     * widget role, or anything the page styles with the pointer cursor. Plain text and images do
     * not look clickable: clicking them (to select text, for instance) is not frustration.
     *
     * @param {Object} el Clicked element.
     * @return {boolean} True if the element looks clickable.
     */
    const looksClickable = el => {
        for (let node = el; node; node = node.parentElement || null) {
            const tag = typeof node.tagName === 'string' ? node.tagName.toLowerCase() : '';
            const role = node.getAttribute ? node.getAttribute('role') : null;
            if (['a', 'button', 'input', 'select', 'textarea'].includes(tag) ||
                    ['button', 'link', 'tab', 'menuitem'].includes(role)) {
                return true;
            }
        }
        if (typeof window.getComputedStyle === 'function') {
            try {
                return window.getComputedStyle(el).cursor === 'pointer';
            } catch (error) {
                return false;
            }
        }
        return false;
    };

    const classifyElementKind = el => {
        for (const [kind, selector] of KIND_SELECTORS) {
            if (closestMatch(el, selector)) {
                return kind;
            }
        }
        return 'other';
    };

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
        readings.push({event_type: type, value, element_kind: elementkind});
    };

    // Frustration capture is gated end-to-end by the server: config::track_types()
    // only ever includes 'frustration' in config.types once the element_kind column actually
    // exists (config::frustration_schema_ready()) AND an admin enabled it. Nothing below runs at
    // all otherwise -- no listeners, no per-click bookkeeping -- so this is a strict no-op on any
    // site that has not yet been upgraded to the frustration schema.
    const frustrationEnabled = types.has('frustration');
    const region = frustrationEnabled && typeof document.querySelector === 'function' ?
        document.querySelector('#region-main') : null;
    // Keyed by the actual clicked node (not by element kind): repeated clicks on the very same
    // spot are what "rage" means here, not unrelated clicks that merely share a coarse category.
    const clickbursts = frustrationEnabled ? new WeakMap() : null;
    const burstreported = frustrationEnabled ? new WeakSet() : null;
    // Unanswered clicks wait until their burst window closes: a burst that turns into a repeated
    // click is reported once as such, never also as the unanswered clicks that started it.
    let pendingdead = [];

    const handleFrustrationClick = target => {
        if (!target || !region || (region.contains && !region.contains(target)) || isInteractiveElement(target)) {
            return;
        }
        const now = performance.now();
        let stamps = clickbursts.get(target);
        if (!stamps) {
            stamps = [];
            clickbursts.set(target, stamps);
        }
        stamps.push(now);
        while (stamps.length && now - stamps[0] > FRUSTRATION_WINDOW) {
            stamps.shift();
        }
        if (stamps.length === 1) {
            // A new burst on this element can be reported again.
            burstreported.delete(target);
        }
        if (stamps.length >= RAGE_MIN_CLICKS) {
            pendingdead = pendingdead.filter(entry => entry.target !== target);
            if (!burstreported.has(target)) {
                recordFrustration('rageclick', Math.min(stamps.length, RAGE_MAX_CLICKS), classifyElementKind(target));
                burstreported.add(target);
            }
            return;
        }
        if (looksClickable(target)) {
            pendingdead.push({target, kind: classifyElementKind(target), at: now});
        }
    };

    // Record the unanswered clicks whose burst window has closed (all of them when leaving).
    const settleDeadClicks = (all = false) => {
        if (!pendingdead.length) {
            return;
        }
        const now = performance.now();
        pendingdead = pendingdead.filter(entry => {
            if (!all && now - entry.at <= FRUSTRATION_WINDOW) {
                return true;
            }
            recordFrustration('deadclick', 1, entry.kind);
            return false;
        });
    };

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
        settleDeadClicks(leaving);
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

    // Pending segments are mirrored in the browser's storage, keyed by user, course and visit, so
    // a visit whose tab closed while offline is sent on the next visit to the course. Storage is
    // optional: blocked, full or private-mode storage only loses that safety net.
    const userid = Number.isInteger(config.userid) && config.userid > 0 ? config.userid : null;
    const storageprefix = STORAGE_PREFIX + userid + '/' + config.courseid + '/';
    const storagekey = storageprefix + visitid;
    const storage = (() => {
        if (!userid) {
            return null;
        }
        try {
            return window.localStorage || null;
        } catch {
            return null;
        }
    })();

    const persist = () => {
        if (!storage) {
            return;
        }
        try {
            if (pending.length) {
                const segments = pending.map(segment => ({...summary(segment), sent: segment.sent}));
                storage.setItem(storagekey, JSON.stringify({updated: Date.now(), segments}));
            } else {
                storage.removeItem(storagekey);
            }
        } catch {
            // Storage is a best-effort safety net only.
        }
    };

    const validSegment = segment => segment !== null && typeof segment === 'object' &&
        typeof segment.visitid === 'string' && Number.isInteger(segment.seq) && segment.seq > 0 &&
        Number.isFinite(segment.seconds);

    // Adopt the segments other visits of this user and course left behind. A segment that was
    // transmitted (or whose visit stopped updating long ago) is frozen and safe to resend: the
    // server stores it once. Anything still open in a live tab stays with that tab.
    const claimStored = () => {
        if (!storage) {
            return;
        }
        try {
            const keys = [];
            for (let index = 0; index < storage.length; index++) {
                const key = storage.key(index);
                if (typeof key === 'string' && key.startsWith(storageprefix) && key !== storagekey) {
                    keys.push(key);
                }
            }
            keys.forEach(key => {
                let entry = null;
                try {
                    entry = JSON.parse(storage.getItem(key));
                } catch {
                    entry = null;
                }
                const segments = entry && Array.isArray(entry.segments) ? entry.segments.filter(validSegment) : [];
                const age = entry ? Date.now() - entry.updated : NaN;
                if (!segments.length || !Number.isFinite(age) || age > MAX_STORED_AGE) {
                    storage.removeItem(key);
                    return;
                }
                const settled = age > 2 * interval;
                const keep = [];
                segments.forEach(segment => {
                    if ((segment.sent || settled) && pending.length < MAX_PENDING) {
                        pending.push({
                            visitid: segment.visitid,
                            seq: segment.seq,
                            cmid: Number.isInteger(segment.cmid) ? segment.cmid : null,
                            chapterid: Number.isInteger(segment.chapterid) && segment.chapterid > 0 ? segment.chapterid : null,
                            seconds: segment.seconds,
                            scroll: Number.isFinite(segment.scroll) ? segment.scroll : null,
                            frustration: Array.isArray(segment.frustration) ? segment.frustration : [],
                            sent: true,
                        });
                    } else {
                        keep.push(segment);
                    }
                });
                if (keep.length) {
                    storage.setItem(key, JSON.stringify({updated: entry.updated, segments: keep}));
                } else {
                    storage.removeItem(key);
                }
            });
        } catch {
            // Storage is a best-effort safety net only.
        }
    };

    const discard = batch => {
        pending = pending.filter(segment => !batch.includes(segment));
        persist();
    };

    const flush = async (leaving = false) => {
        if (stopped) {
            return;
        }
        seal(leaving);
        persist();
        if (!pending.length || (!leaving && busy) || pending.every(segment => leavinginflight.has(segment))) {
            return;
        }
        // Every pending segment travels in one request: leaving the page sends all of them.
        const batch = pending.slice();
        batch.forEach(segment => {
            segment.sent = true;
        });
        persist();
        if (leaving && navigator.onLine === false) {
            // A request queued while offline is lost: keep the segments for the next visit.
            return;
        }
        const body = new URLSearchParams({
            courseid: String(config.courseid),
            sesskey: config.sesskey,
            visits: JSON.stringify(batch.map(summary)),
        });

        // A segment only leaves the queue (and the browser storage) once the server confirmed it
        // stored it. On exit a keepalive request still gets that answer while the browser keeps
        // the page alive; when it does not, the segments stay stored for the next visit, where the
        // server stores them once.
        if (leaving) {
            batch.forEach(segment => leavinginflight.add(segment));
        } else {
            busy = true;
        }
        try {
            let response;
            try {
                response = await fetch(config.endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body,
                    keepalive: leaving,
                });
            } catch (error) {
                if (leaving && typeof navigator.sendBeacon === 'function') {
                    // A refused keepalive request (size or browser policy) still gets a best-effort
                    // beacon, but a queued beacon is no acknowledgement: the segments stay stored.
                    try {
                        navigator.sendBeacon(config.endpoint, body);
                    } catch {
                        // Never block navigation.
                    }
                }
                return;
            }
            if (response.ok && (await response.json()).success === true) {
                discard(batch);
            } else if ([400, 401, 403, 413].includes(response.status)) {
                // Do not loop forever on invalid sessions, changed access or malformed summaries.
                discard(batch);
                if ([401, 403].includes(response.status)) {
                    stopped = true;
                    pending = [];
                    persist();
                }
            }
        } catch {
            // Keep the frozen segments for the next send; never block navigation.
        } finally {
            if (leaving) {
                batch.forEach(segment => leavinginflight.delete(segment));
            } else {
                busy = false;
            }
        }
    };

    // Clicks themselves are never recorded. With frustration capture on, a click on the
    // activity's own content is checked for rage and dead clicks; otherwise no click listener
    // exists at all (pointerdown already marks the student as active).
    if (frustrationEnabled && currentcm) {
        document.addEventListener('click', event => {
            if (!visible) {
                return;
            }
            interact();
            handleFrustrationClick(event && event.target);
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
    // pagehide works with the back/forward cache, unlike an unconditional beforeunload listener.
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

    claimStored();
    if (pending.length) {
        void flush();
    }
};

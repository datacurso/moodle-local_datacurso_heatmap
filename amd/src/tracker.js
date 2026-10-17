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
 * @module     local_datacurso_heatmap/tracker
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

let initialized = false;
const INTERVAL = 60000; // Fallback when the server does not send config.interval (60s default).
const IDLE = 30000; // Fallback when the server does not send config.idle.
const MAX_QUEUE = 300;
const MAX_BATCH = 100;
const MAX_SECONDS = 3600; // A flush's accumulated 'time' value is capped at one hour.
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
    const interval = Number.isFinite(config.interval) && config.interval > 0 ? config.interval : INTERVAL;
    const idle = Number.isFinite(config.idle) && config.idle > 0 ? config.idle : IDLE;
    const types = new Set(Array.isArray(config.types) ? config.types : ['click', 'scroll', 'time']);
    let queue = [];
    let busy = false;
    let stopped = false;
    let lastsample = performance.now();
    let lastactivity = lastsample;
    let visible = document.visibilityState === 'visible' && document.hasFocus();
    let seconds = 0;
    let peakdepth = 0;
    let sentdepth = 0;

    // event_type -> the config.types category an administrator actually toggles (server mirror:
    // ingestor::EVENT_CATEGORY). 'rageclick' and 'deadclick' both live under one 'frustration' type.
    const CATEGORY = {click: 'click', scroll: 'scroll', time: 'time', rageclick: 'frustration', deadclick: 'frustration'};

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

    const enqueue = (type, cmid, value, elementkind = null) => {
        if (stopped || queue.length >= MAX_QUEUE || !types.has(CATEGORY[type] || type)) {
            return;
        }
        const record = {
            eventid: uuid(),
            event_type: type,
            cmid,
            element_selector: cmid ? '#module-' + cmid : '#region-main',
            value,
        };
        if (elementkind !== null) {
            record.element_kind = elementkind;
        }
        queue.push(record);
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
        if (stamps.length >= RAGE_MIN_CLICKS) {
            if (!burstreported.has(target)) {
                enqueue('rageclick', currentcm, Math.min(stamps.length, RAGE_MAX_CLICKS), classifyElementKind(target));
                burstreported.add(target);
            }
            // A burst in progress is reported as rage; the clicks that make it up are not also
            // separately reported as dead clicks.
            return;
        }
        // Below the rage threshold, a click on a non-interactive element is -- by the very
        // definition of "non-interactive" used here -- one with no visible effect.
        enqueue('deadclick', currentcm, 1, classifyElementKind(target));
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
            // Keep stable IDs in memory for the next flush tick; never block navigation.
        } finally {
            busy = false;
        }
    };

    // The tracker only runs on a single activity's own page now (server-injected cmid), not
    // on a course overview listing several modules, so a click is always attributed to the
    // current activity directly. There is no longer a ".activity[id^=module-]" element lookup to
    // resolve which OTHER module on the page was clicked.
    document.addEventListener('click', event => {
        if (!visible || !currentcm) {
            return;
        }
        interact();
        enqueue('click', currentcm, 1);
        if (frustrationEnabled) {
            handleFrustrationClick(event && event.target);
        }
    }, {capture: true});
    document.addEventListener('scroll', measureScroll, {passive: true});
    window.addEventListener('load', measureFit);
    measureFit();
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
    }, interval);
};

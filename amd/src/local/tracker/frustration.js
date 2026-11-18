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
 * Rage and dead click detection on the activity's own content.
 *
 * Only a coarse element kind from a closed vocabulary (config::VALID_ELEMENT_KINDS on the server)
 * ever leaves the browser: never a CSS selector, DOM path or element text.
 *
 * @module     local_datacurso_heatmap/local/tracker/frustration
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const FRUSTRATION_WINDOW = 1000; // Rage-click burst window: "<1 second".
const RAGE_MIN_CLICKS = 3; // Rage-click detection threshold.
const RAGE_MAX_CLICKS = 50; // Sanity ceiling on a reported burst; the server enforces the same bound.

// Order matters: the first matching kind wins.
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

const WIDGET_ROLES = ['button', 'link', 'tab', 'menuitem'];

/**
 * An attribute of a node, or null when the node has none (or no attributes at all).
 *
 * @param {Object} node Element.
 * @param {string} name Attribute name.
 * @return {string|null}
 */
const attribute = (node, name) => {
    if (!node.getAttribute) {
        return null;
    }
    return node.getAttribute(name);
};

/**
 * The lower-case tag name of a node, or '' when it has none.
 *
 * @param {Object} node Element.
 * @return {string}
 */
const tagOf = node => {
    if (typeof node.tagName !== 'string') {
        return '';
    }
    return node.tagName.toLowerCase();
};

// A tiny "matches one of these simple selectors" check. Deliberately not
// Element.prototype.matches(): it only ever needs the handful of shapes above (bare tag name,
// [attr], [attr="value"]), and staying independent of the DOM API keeps it testable with plain
// objects (no jsdom dependency).
const matchesSelector = (el, selector) => {
    const attr = selector.match(/^\[([a-z-]+)(?:="([^"]*)")?\]$/i);
    if (attr) {
        const value = attribute(el, attr[1]);
        return value !== null && value !== undefined && (attr[2] === undefined || value === attr[2]);
    }
    return tagOf(el) === selector.toLowerCase();
};

const matchesAny = (el, selectors) => selectors.some(selector => matchesSelector(el, selector));

const closestMatch = (el, selectorlist) => {
    const selectors = selectorlist.split(',');
    for (let node = el; node; node = node.parentElement || null) {
        if (matchesAny(node, selectors)) {
            return true;
        }
    }
    return false;
};

/**
 * Whether this one node is operable: a link with a destination, an enabled control, a label or
 * summary, a widget role, an explicit onclick or a non-negative tabindex.
 *
 * @param {Object} node Element.
 * @return {boolean}
 */
const isOperable = node => {
    const tag = tagOf(node);
    if (tag === 'a' && attribute(node, 'href') !== null) {
        return true;
    }
    if (['button', 'input', 'select', 'textarea'].includes(tag) && attribute(node, 'disabled') === null) {
        return true;
    }
    if (['label', 'summary'].includes(tag) || WIDGET_ROLES.includes(attribute(node, 'role'))) {
        return true;
    }
    if (attribute(node, 'onclick') !== null) {
        return true;
    }
    const tabindex = attribute(node, 'tabindex');
    return tabindex !== null && Number.isFinite(Number(tabindex)) && Number(tabindex) >= 0;
};

/**
 * Whether the element, or an ancestor, is genuinely interactive. A link with no destination or a
 * disabled control is exactly the "looks clickable, does nothing" case detection exists to surface.
 * A click on an icon inside a real link or button counts as hitting that link or button.
 *
 * @param {Object} el Clicked element.
 * @return {boolean}
 */
const isInteractiveElement = el => {
    for (let node = el; node; node = node.parentElement || null) {
        if (isOperable(node)) {
            return true;
        }
    }
    return false;
};

/**
 * Whether the page styles the element with the pointer cursor.
 *
 * @param {Object} el Element.
 * @return {boolean}
 */
const hasPointerCursor = el => {
    if (typeof window.getComputedStyle !== 'function') {
        return false;
    }
    try {
        return window.getComputedStyle(el).cursor === 'pointer';
    } catch {
        return false;
    }
};

/**
 * Whether a non-interactive element still LOOKS clickable, so a click on it that does nothing is
 * an unanswered click. Plain text and images do not look clickable: clicking them (to select text,
 * for instance) is not frustration.
 *
 * @param {Object} el Clicked element.
 * @return {boolean}
 */
const looksClickable = el => {
    for (let node = el; node; node = node.parentElement || null) {
        if (['a', 'button', 'input', 'select', 'textarea'].includes(tagOf(node)) ||
                WIDGET_ROLES.includes(attribute(node, 'role'))) {
            return true;
        }
    }
    return hasPointerCursor(el);
};

const classifyElementKind = el => {
    const match = KIND_SELECTORS.find(([, selector]) => closestMatch(el, selector));
    if (match) {
        return match[0];
    }
    return 'other';
};

/**
 * Detects rage clicks (repeated clicks on the very same element) and dead clicks (an unanswered
 * click on something that looks clickable) on the activity content region.
 */
export default class FrustrationDetector {
    /**
     * @param {Object|null} region The activity content region; clicks outside it are ignored.
     * @param {Function} record Receives (type, value, elementkind) for each reading.
     */
    constructor(region, record) {
        this.region = region;
        this.record = record;
        // Keyed by the actual clicked node (not by element kind): repeated clicks on the very same
        // spot are what "rage" means here, not unrelated clicks that merely share a category.
        this.clickbursts = new WeakMap();
        this.burstreported = new WeakSet();
        // Unanswered clicks wait until their burst window closes: a burst that turns into a
        // repeated click is reported once as such, never also as the clicks that started it.
        this.pendingdead = [];
    }

    /**
     * The click timestamps of the element's current burst, including this click.
     *
     * @param {Object} target Clicked element.
     * @param {number} now Click time.
     * @return {number[]}
     */
    burstOf(target, now) {
        let stamps = this.clickbursts.get(target);
        if (!stamps) {
            stamps = [];
            this.clickbursts.set(target, stamps);
        }
        stamps.push(now);
        while (stamps.length && now - stamps[0] > FRUSTRATION_WINDOW) {
            stamps.shift();
        }
        return stamps;
    }

    /**
     * Handle one click on the page.
     *
     * @param {Object|undefined} target Clicked element.
     */
    handleClick(target) {
        if (!target || !this.region || (this.region.contains && !this.region.contains(target)) ||
                isInteractiveElement(target)) {
            return;
        }
        const now = performance.now();
        const stamps = this.burstOf(target, now);
        if (stamps.length === 1) {
            // A new burst on this element can be reported again.
            this.burstreported.delete(target);
        }
        if (stamps.length >= RAGE_MIN_CLICKS) {
            this.pendingdead = this.pendingdead.filter(entry => entry.target !== target);
            if (!this.burstreported.has(target)) {
                const kind = classifyElementKind(target);
                this.record('rageclick', Math.min(stamps.length, RAGE_MAX_CLICKS), kind);
                this.burstreported.add(target);
            }
            return;
        }
        if (looksClickable(target)) {
            const kind = classifyElementKind(target);
            this.pendingdead.push({target, kind, at: now});
        }
    }

    /**
     * Record the unanswered clicks whose burst window has closed (all of them when leaving).
     *
     * @param {boolean} all True to record every waiting click.
     */
    settle(all = false) {
        if (!this.pendingdead.length) {
            return;
        }
        const now = performance.now();
        const waiting = [];
        for (const entry of this.pendingdead) {
            if (!all && now - entry.at <= FRUSTRATION_WINDOW) {
                waiting.push(entry);
            } else {
                this.record('deadclick', 1, entry.kind);
            }
        }
        this.pendingdead = waiting;
    }
}

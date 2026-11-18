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
 * The browser-side copy of the summary segments the site has not acknowledged yet.
 *
 * Kept in the browser's storage, keyed by user, course and visit, so a visit whose tab closed while
 * offline is sent on the next visit to the course. Storage is optional: blocked, full or
 * private-mode storage only loses that safety net.
 *
 * @module     local_datacurso_heatmap/local/tracker/pending_store
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const STORAGE_PREFIX = 'local_datacurso_heatmap/pending/'; // Then <userid>/<courseid>/<visitid>.
const MAX_STORED_AGE = 7 * 24 * 3600 * 1000; // Unsent summaries older than a week are dropped.

/**
 * The browser's local storage, or null when it is not available.
 *
 * @return {Storage|null}
 */
const browserStorage = () => {
    try {
        return window.localStorage || null;
    } catch {
        return null;
    }
};

/**
 * Whether a stored segment has the fields a resend needs.
 *
 * @param {*} segment Stored value.
 * @return {boolean}
 */
const validSegment = segment => segment !== null && typeof segment === 'object' &&
    typeof segment.visitid === 'string' && Number.isInteger(segment.seq) && segment.seq > 0 &&
    Number.isFinite(segment.seconds);

/**
 * A stored segment as a pending, already transmitted segment.
 *
 * @param {Object} segment Valid stored segment.
 * @return {Object}
 */
const adopt = segment => {
    let chapterid = null;
    if (Number.isInteger(segment.chapterid) && segment.chapterid > 0) {
        chapterid = segment.chapterid;
    }
    let frustration = [];
    if (Array.isArray(segment.frustration)) {
        frustration = segment.frustration;
    }
    return {
        visitid: segment.visitid,
        seq: segment.seq,
        cmid: Number.isInteger(segment.cmid) ? segment.cmid : null,
        chapterid,
        seconds: segment.seconds,
        scroll: Number.isFinite(segment.scroll) ? segment.scroll : null,
        frustration,
        sent: true,
    };
};

/**
 * Parse one stored entry, or null when it is not JSON.
 *
 * @param {string|null} text Stored text.
 * @return {Object|null}
 */
const parseEntry = text => {
    try {
        return JSON.parse(text);
    } catch {
        return null;
    }
};

/**
 * Stores and recovers the pending segments of one page visit.
 */
export default class PendingStore {
    /**
     * @param {number|null} userid Current user; without one nothing is stored.
     * @param {number} courseid Course of the page.
     * @param {string} visitid This page visit.
     */
    constructor(userid, courseid, visitid) {
        this.prefix = STORAGE_PREFIX + userid + '/' + courseid + '/';
        this.key = this.prefix + visitid;
        this.storage = null;
        if (userid) {
            this.storage = browserStorage();
        }
    }

    /**
     * Mirror this visit's pending segments, or forget them when there are none.
     *
     * @param {Object[]} segments Segments in their wire shape, each with its `sent` flag.
     */
    save(segments) {
        if (!this.storage) {
            return;
        }
        try {
            if (segments.length) {
                const text = JSON.stringify({updated: Date.now(), segments});
                this.storage.setItem(this.key, text);
            } else {
                this.storage.removeItem(this.key);
            }
        } catch {
            // Storage is a best-effort safety net only.
        }
    }

    /**
     * Adopt the segments other visits of this user and course left behind.
     *
     * A segment that was transmitted (or whose visit stopped updating long ago) is frozen and safe
     * to resend: the server stores it once. Anything still open in a live tab stays with that tab.
     *
     * @param {number} limit Most segments to adopt.
     * @param {number} settledage Age after which a visit's untransmitted segments are frozen too.
     * @return {Object[]} Adopted segments, marked as transmitted.
     */
    claim(limit, settledage) {
        const adopted = [];
        if (!this.storage) {
            return adopted;
        }
        try {
            const keys = this.otherKeys();
            for (const key of keys) {
                this.claimEntry(key, adopted, limit, settledage);
            }
        } catch {
            // Storage is a best-effort safety net only.
        }
        return adopted;
    }

    /**
     * The storage keys of the other visits of this user and course.
     *
     * @return {string[]}
     */
    otherKeys() {
        const keys = [];
        for (let index = 0; index < this.storage.length; index++) {
            const key = this.storage.key(index);
            if (typeof key === 'string' && key.startsWith(this.prefix) && key !== this.key) {
                keys.push(key);
            }
        }
        return keys;
    }

    /**
     * Adopt what can be adopted from one stored visit and store back what stays.
     *
     * @param {string} key Storage key of the visit.
     * @param {Object[]} adopted Adopted segments so far; extended in place.
     * @param {number} limit Most segments to adopt.
     * @param {number} settledage Age after which untransmitted segments are frozen too.
     */
    claimEntry(key, adopted, limit, settledage) {
        const text = this.storage.getItem(key);
        const entry = parseEntry(text);
        let segments = [];
        if (entry && Array.isArray(entry.segments)) {
            segments = entry.segments.filter(validSegment);
        }
        const age = entry ? Date.now() - entry.updated : NaN;
        if (!segments.length || !Number.isFinite(age) || age > MAX_STORED_AGE) {
            this.storage.removeItem(key);
            return;
        }
        const settled = age > settledage;
        const keep = [];
        for (const segment of segments) {
            if ((segment.sent || settled) && adopted.length < limit) {
                adopted.push(adopt(segment));
            } else {
                keep.push(segment);
            }
        }
        if (keep.length) {
            const kept = JSON.stringify({updated: entry.updated, segments: keep});
            this.storage.setItem(key, kept);
        } else {
            this.storage.removeItem(key);
        }
    }
}

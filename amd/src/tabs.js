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
 * The report's side menu of views as an accessible vertical WAI-ARIA tablist (Course map,
 * Activity per hour, Before / after, Findings), plus the "View" select that replaces it on
 * narrow screens (templates/report.mustache). Every panel is already server-rendered
 * (templates/report.mustache): this module only ever toggles which one is shown, moves the roving
 * tabindex, handles arrow-key/Home/End navigation per the WAI-ARIA Authoring Practices tabs
 * pattern, and keeps the select on the same view. The active view is remembered in the URL hash
 * so a reload (including a filter form's plain GET submit) keeps the same view selected. Opening a
 * view adds a history entry, so Back and Forward move between views, and a hash changed by hand
 * switches the view too.
 *
 * @module     local_datacurso_heatmap/tabs
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Selectors from 'local_datacurso_heatmap/local/tabs/selectors';

/** @type {string} URL hash prefix identifying a tab, e.g. "#dchm-tab=calendar". */
const HASH_PREFIX = '#dchm-tab=';

/** @type {string} History mode: add an entry (a view the teacher opened). */
const HISTORY_PUSH = 'push';

/** @type {string} History mode: rewrite the current entry (the view shown on page load). */
const HISTORY_REPLACE = 'replace';

/** @type {string} History mode: leave the URL alone (it already names the view). */
const HISTORY_NONE = 'none';

/**
 * Write a view's hash into the address bar.
 *
 * @param {string} tabname View name.
 * @param {string} mode One of the HISTORY_* modes.
 */
const writeHash = (tabname, mode) => {
    if (mode === HISTORY_NONE || typeof location === 'undefined') {
        return;
    }
    const hash = HASH_PREFIX + tabname;
    if (location.hash === hash && mode === HISTORY_PUSH) {
        return;
    }
    if (typeof history === 'undefined' || !history.replaceState) {
        location.hash = hash.slice(1);
        return;
    }
    if (mode === HISTORY_PUSH && history.pushState) {
        history.pushState(null, '', hash);
    } else {
        history.replaceState(null, '', hash);
    }
};

/** @type {string} Session storage key naming the view whose filters were just applied. */
const REOPEN_KEY = 'local_datacurso_heatmap/filters-reopen';

/**
 * Remember, for the next page load only, the view whose filters form is being submitted. Storage
 * is a convenience: when the browser blocks it the panel simply starts closed.
 *
 * @param {string} tabname View name.
 */
const rememberOpenFilters = tabname => {
    try {
        sessionStorage.setItem(REOPEN_KEY, tabname);
    } catch (e) {
        // Storage blocked or unavailable: nothing to remember.
    }
};

/**
 * Read and forget the view whose filters were applied just before this page load.
 *
 * @return {string|null} View name, or null.
 */
const takeOpenFilters = () => {
    try {
        const tabname = sessionStorage.getItem(REOPEN_KEY);
        sessionStorage.removeItem(REOPEN_KEY);
        return tabname;
    } catch (e) {
        return null;
    }
};

/**
 * Initialise the tablist.
 */
export const init = () => {
    const root = document.querySelector(Selectors.regions.root);
    if (!root || root.dataset.tabsInitialised) {
        return;
    }
    const tablist = root.querySelector(Selectors.regions.tablist);
    if (!tablist) {
        return;
    }
    const tabs = Array.from(root.querySelectorAll(Selectors.tab));
    if (!tabs.length) {
        return;
    }
    root.dataset.tabsInitialised = '1';
    // The narrow-screen "Vista" select: optional, the menu works without it.
    const tabselect = root.querySelector(Selectors.regions.tabselect);

    const panelFor = tab => root.querySelector(Selectors.panel(tab.dataset.tab));

    const select = (tab, focus, mode = HISTORY_PUSH) => {
        tabs.forEach(candidate => {
            const active = candidate === tab;
            candidate.setAttribute('aria-selected', active ? 'true' : 'false');
            candidate.tabIndex = active ? 0 : -1;
            candidate.classList.toggle('active', active);
            const panel = panelFor(candidate);
            if (panel) {
                panel.hidden = !active;
            }
        });
        // Lets CSS show the active view's own header, filters panel and legend only.
        root.dataset.activeTab = tab.dataset.tab;
        if (tabselect) {
            tabselect.value = tab.dataset.tab;
        }
        // The calendar tab's own daily-trend chart is Moodle core's own Chart.js
        // (core/chart_output_chartjs), built server-side while its panel may still be `hidden`
        // (this tab was not the active one on first paint) -- Chart.js sizes its canvas off the
        // container's rendered dimensions at BUILD time, so a chart built while hidden renders at
        // zero/wrong size and never fixes itself on its own. core's own Chart.js integration
        // already listens for the window 'resize' event to recompute canvas size, so dispatching
        // one here (after the panel's own `hidden` attribute just flipped off, on a rAF tick so the
        // browser has actually laid it out) is enough to make it size correctly the first time this
        // tab becomes visible, without any bespoke sizing code of this plugin's own.
        if (tab.dataset.tab === 'calendar' && typeof window !== 'undefined' && typeof window.dispatchEvent === 'function') {
            const fireResize = () => window.dispatchEvent(new Event('resize'));
            if (typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(fireResize);
            } else {
                fireResize();
            }
        }
        if (focus && typeof tab.focus === 'function') {
            tab.focus();
        }
        writeHash(tab.dataset.tab, mode);
    };

    const byName = name => tabs.find(tab => tab.dataset.tab === name);
    const serverDefault = tabs.find(tab => tab.getAttribute('aria-selected') === 'true') || tabs[0];

    /**
     * The view named in the URL hash, or null.
     *
     * @return {HTMLElement|null}
     */
    const fromHash = () => {
        const hash = (typeof location !== 'undefined' && location.hash) || '';
        return hash.startsWith(HASH_PREFIX) ? byName(hash.slice(HASH_PREFIX.length)) || null : null;
    };

    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => select(tab, false));
        tab.addEventListener('keydown', event => {
            let target = null;
            switch (event.key) {
                case 'ArrowRight':
                case 'ArrowDown':
                    target = tabs[(index + 1) % tabs.length];
                    break;
                case 'ArrowLeft':
                case 'ArrowUp':
                    target = tabs[(index - 1 + tabs.length) % tabs.length];
                    break;
                case 'Home':
                    target = tabs[0];
                    break;
                case 'End':
                    target = tabs[tabs.length - 1];
                    break;
                default:
                    return;
            }
            event.preventDefault();
            select(target, true);
        });
    });

    if (tabselect) {
        tabselect.addEventListener('change', () => {
            const tab = byName(tabselect.value);
            if (tab) {
                select(tab, false);
            }
        });
    }

    // Restore the tab named in the URL hash (e.g. after a filter form's plain GET reload), or
    // fall back to whichever tab the server already marked active (spec item 1: "Course map"
    // by default) -- never assume the first tab in the DOM is the one to select.
    select(fromHash() || serverDefault, false, HISTORY_REPLACE);

    // Back/Forward and a hash typed by hand: show the view the URL now names without adding another
    // history entry. Other hashes (Moodle's "skip to main content" link) leave the view alone.
    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
        const followUrl = () => {
            const tab = fromHash();
            if (tab) {
                select(tab, false, HISTORY_NONE);
            }
        };
        window.addEventListener('hashchange', followUrl);
        window.addEventListener('popstate', followUrl);
    }

    // Each tab now owns its own filters form
    // (templates/tabfilters.mustache), and each one carries a
    // `data-tab-target` naming WHICH tab it belongs to (map/calendar/compare/findings) -- appending
    // THAT tab's own hash to its action before the plain GET submit fires (only the
    // metric switch itself avoids a reload) is what makes "returns to its own tab" true: a
    // tab's own filters form always reopens on ITS OWN tab, regardless of whichever tab happened
    // to be open when it was submitted (this deliberately does NOT read
    // the CURRENT location.hash -- a teacher submitting the calendar tab's filters while looking at
    // the findings tab still expects to land back on the calendar).
    /**
     * The view a filters form or reset link returns to. The Summary has no filters of its own: it
     * shows the course map's, so applying them under the Summary returns to the Summary.
     *
     * @param {string|undefined} target The view the control belongs to.
     * @return {string|undefined} The view to reopen.
     */
    const returnTarget = target => (target === 'map' && root.dataset.activeTab === 'summary' ? 'summary' : target);

    root.querySelectorAll(Selectors.regions.filtersform).forEach(form => {
        form.addEventListener('submit', () => {
            const target = returnTarget(form.dataset.tabTarget);
            if (!target) {
                return;
            }
            const base = form.action.split('#')[0];
            form.action = base + HASH_PREFIX + target;
            // The page reloads with the filters applied: keep this view's filters panel open, so a
            // teacher changing several filters in a row does not have to reopen it every time.
            rememberOpenFilters(target);
        });
    });

    const reopen = takeOpenFilters();
    if (reopen && byName(reopen)) {
        const panel = root.querySelector(Selectors.filterspanel(reopen === 'summary' ? 'map' : reopen));
        if (panel) {
            panel.open = true;
        }
    }

    // Same idea for every tab's own "Restablecer" link
    // (templates/tabfilters.mustache): a plain anchor, not a form
    // submit, each carrying its own `data-tab-target` so resetting one tab's filters always
    // reopens that SAME tab.
    root.querySelectorAll(Selectors.regions.resetlink).forEach(resetlink => {
        resetlink.addEventListener('click', () => {
            const target = returnTarget(resetlink.dataset.tabTarget);
            if (!target) {
                return;
            }
            const base = resetlink.href.split('#')[0];
            resetlink.href = base + HASH_PREFIX + target;
        });
    });
};

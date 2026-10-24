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
 * The report's main area as an accessible WAI-ARIA tablist (Mapa del curso, Calendario
 * 7x24, Antes/después, Hallazgos). Every panel is already server-rendered (templates/report.
 * mustache): this module only ever toggles which one is shown, moves the roving tabindex, and
 * handles arrow-key/Home/End navigation, exactly per the WAI-ARIA Authoring Practices tabs
 * pattern. The active tab is remembered in the URL hash so a reload (including a filter form's
 * plain GET submit) keeps the same tab selected.
 *
 * @module     local_datacurso_heatmap/tabs
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** @type {string} URL hash prefix identifying a tab, e.g. "#dchm-tab=calendar". */
const HASH_PREFIX = '#dchm-tab=';

/**
 * Initialise the tablist.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.tabsInitialised) {
        return;
    }
    const tablist = root.querySelector('[data-region="tablist"]');
    if (!tablist) {
        return;
    }
    const tabs = Array.from(root.querySelectorAll('[role="tab"]'));
    if (!tabs.length) {
        return;
    }
    root.dataset.tabsInitialised = '1';

    const panelFor = tab => root.querySelector(`[data-tab-panel="${tab.dataset.tab}"]`);

    const select = (tab, focus) => {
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
        // Lets CSS show tab-specific sidebar content (the map legend) only for the active tab.
        root.dataset.activeTab = tab.dataset.tab;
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
        if (typeof history !== 'undefined' && history.replaceState) {
            history.replaceState(null, '', HASH_PREFIX + tab.dataset.tab);
        } else if (typeof location !== 'undefined') {
            location.hash = HASH_PREFIX.slice(1) + tab.dataset.tab;
        }
    };

    const byName = name => tabs.find(tab => tab.dataset.tab === name);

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

    // Restore the tab named in the URL hash (e.g. after a filter form's plain GET reload), or
    // fall back to whichever tab the server already marked active (spec item 1: "Mapa del curso"
    // by default) -- never assume the first tab in the DOM is the one to select.
    const hash = (typeof location !== 'undefined' && location.hash) || '';
    const requested = hash.startsWith(HASH_PREFIX) ? hash.slice(HASH_PREFIX.length) : null;
    const initial = (requested && byName(requested)) || tabs.find(tab => tab.getAttribute('aria-selected') === 'true') || tabs[0];
    select(initial, false);

    // Each tab now owns its own filters form
    // (`[data-region="tab-filters-form"]`, templates/tabfilters.mustache), and each one carries a
    // `data-tab-target` naming WHICH tab it belongs to (map/calendar/compare/findings) -- appending
    // THAT tab's own hash to its action before the plain GET submit fires (only the
    // metric switch itself avoids a reload) is what makes "vuelve a su propia pestaña" true: a
    // tab's own filters form always reopens on ITS OWN tab, regardless of whichever tab happened
    // to be open when it was submitted (this deliberately does NOT read
    // the CURRENT location.hash -- a teacher submitting the calendar tab's filters while looking at
    // the findings tab still expects to land back on the calendar).
    root.querySelectorAll('form[data-region="tab-filters-form"]').forEach(form => {
        form.addEventListener('submit', () => {
            const target = form.dataset.tabTarget;
            if (!target) {
                return;
            }
            const base = form.action.split('#')[0];
            form.action = base + HASH_PREFIX + target;
        });
    });

    // The AI analysis request reloads the page: it reopens whichever tab is active when it is sent.
    root.querySelectorAll('form[data-region="analysis-form"]').forEach(form => {
        form.addEventListener('submit', () => {
            if (!root.dataset.activeTab) {
                return;
            }
            form.action = form.action.split('#')[0] + HASH_PREFIX + root.dataset.activeTab;
        });
    });

    // Same idea for every tab's own "Restablecer" link
    // (templates/tabfilters.mustache, `[data-region="reset-filters"]`): a plain anchor, not a form
    // submit, each carrying its own `data-tab-target` so resetting one tab's filters always
    // reopens that SAME tab.
    root.querySelectorAll('[data-region="reset-filters"]').forEach(resetlink => {
        resetlink.addEventListener('click', () => {
            const target = resetlink.dataset.tabTarget;
            if (!target) {
                return;
            }
            const base = resetlink.href.split('#')[0];
            resetlink.href = base + HASH_PREFIX + target;
        });
    });
};

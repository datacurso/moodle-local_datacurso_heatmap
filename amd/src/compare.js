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
 * Interactivity of the report's two Report Builder tables (the before/after table and the activities
 * table of the course map). A Report Builder system report replaces its own markup on every page, sort
 * and filter, so nothing is wired to a row: one click listener on the
 * report root finds the row that was clicked, takes the activity button of its first cell and
 * dispatches the same selection findings.js uses for a finding that names an activity: the
 * activity's own map cell is scrolled into view and clicked (reusing map.js's own selection and
 * keyboard wiring), which opens the activity detail panel.
 *
 * Sorting, paging and filters belong to Report Builder, with its own accessible headers. The same
 * listener drives the "View as table" switch of the course map, which shows either the map or its
 * activities table.
 *
 * @module     local_datacurso_heatmap/compare
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Open the detail panel of an activity through its map cell.
 *
 * @param {Element} root Report root element.
 * @param {string|undefined} cmid Course module id.
 */
const openActivity = (root, cmid) => {
    if (cmid === undefined || cmid === '' || cmid === '0') {
        return;
    }
    const cell = root.querySelector(`[data-region="map-cm"][data-cmid="${cmid}"]`);
    if (!cell) {
        return;
    }
    if (typeof cell.scrollIntoView === 'function') {
        cell.scrollIntoView({block: 'center'});
    }
    cell.click();
};

/**
 * Show the map or its activities table.
 *
 * @param {Element} root Report root element.
 * @param {Element} button The switch button that was clicked.
 */
const showView = (root, button) => {
    const table = root.querySelector('[data-region="activities-table-wrap"]');
    const visual = root.querySelector('[data-region="map-visual"]');
    const group = root.querySelector('[data-region="map-view-toggle"]');
    if (!table || !visual || !group) {
        return;
    }
    const showtable = button.dataset.view === 'table';
    visual.hidden = showtable;
    table.hidden = !showtable;
    group.querySelectorAll('[data-view]').forEach(other => {
        const pressed = other === button;
        other.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        other.classList.toggle('active', pressed);
    });
};

/**
 * Wire the click-through of the before/after table, once per page.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.compareInitialised) {
        return;
    }
    root.dataset.compareInitialised = '1';

    // The whole row answers the mouse; the keyboard reaches the activity button in the first cell,
    // whose click (Enter or Space) bubbles up to this listener.
    root.addEventListener('click', event => {
        const target = event.target;
        if (!target || typeof target.closest !== 'function') {
            return;
        }
        const switchbutton = target.closest('[data-region="map-view-toggle"] [data-view]');
        if (switchbutton) {
            showView(root, switchbutton);
            return;
        }
        if (!target.closest('[data-region="compare-table-wrap"], [data-region="activities-table-wrap"]')) {
            return;
        }
        const row = target.closest('tr');
        const button = row ? row.querySelector('[data-action="compare-open-activity"]') : null;
        if (button) {
            openActivity(root, button.dataset.cmid);
        }
    });
};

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
 * Before/after compare table interactivity (round-5 UX rescope, full redesign of this tab):
 * - Clicking the "Cambio de alcance" header sorts the whole table by that column's own numeric
 *   `data-delta` (ascending on first click -- biggest drop first -- then toggling), updating
 *   `aria-sort` on the header.
 *   A plain flat re-sort of `<tr>` elements is all this needs, since
 *   {@see \local_datacurso_heatmap\output\report_page::export_compare()} deliberately exposes the
 *   section as its own column rather than as group-header rows (see that method's own docblock).
 * - Clicking a row (or, below 768px, its stacked-card equivalent -- same `<tr>` element, CSS only
 *   restyles it) dispatches the same `dchm:select` custom event local_datacurso_heatmap/findings
 *   already uses for a finding card naming a real activity: a real cm's own map cell is scrolled
 *   into view and clicked (reusing map.js's own selection/keyboard wiring), and the course page
 *   (cmid 0, which has no map cell of its own) dispatches `dchm:select` directly with
 *   `type: 'coursepage'`.
 *
 * @module     local_datacurso_heatmap/compare
 * @copyright  2026 DataCurso
 * @license    http://www.gpl.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * `element.querySelectorAll()`, tolerating an element that does not implement it at all (this
 * module's own Node tests use minimal fixtures, mirroring amd/src/filters.js's own `queryAll()`).
 *
 * @param {Element} element Element to query within.
 * @param {string} selector CSS selector.
 * @return {Element[]} Matching elements, or an empty array.
 */
const queryAll = (element, selector) => (
    typeof element.querySelectorAll === 'function' ? Array.from(element.querySelectorAll(selector)) : []
);

/**
 * Wire the "Cambio de alcance" header's click-to-sort behaviour. Also keeps the compare tab's own
 * `[data-region="cmpsort-hidden"]` input (report-export change, templates/tabfilters.mustache's
 * "Descargar" card) in sync with the CURRENT client-only sort direction, so exporting the compare
 * tab carries the exact on-screen row order along (view_state's own `cmpsort` whitelist is
 * `''|asc|desc`; this hidden input starts empty -- meaning "as loaded, no explicit sort applied
 * yet" -- and is only ever written here, never read back into this table's own state).
 *
 * @param {Element} table The compare table root (`[data-region="compare-table"]`).
 * @param {Element} root Report root element (the hidden `cmpsort` input is a SIBLING of this
 *                       table, living in the cmp tab's own filters form in the sidebar, not inside
 *                       this table itself).
 */
const initSort = (table, root) => {
    const header = table.querySelector('[data-region="compare-sort-header"]');
    const tbody = table.querySelector('tbody');
    if (!header || !tbody) {
        return;
    }

    const cmpsorthidden = root.querySelector('[data-region="cmpsort-hidden"]');

    // First click sorts ASCENDING by the raw signed pp value -- the most negative (biggest drop)
    // rows first, the signal a teacher is most likely looking for -- then toggles on every
    // subsequent click. `aria-sort` always reflects the numeric direction actually applied
    // (`ascending`/`descending` in the literal, signed-number sense), never a "biggest drop first"
    // label, since that is what the attribute means to assistive tech.
    let ascending = false;

    const activate = () => {
        ascending = !ascending;
        const rows = queryAll(tbody, '[data-region="compare-row"]');
        rows.sort((rowa, rowb) => {
            const deltaa = parseFloat(rowa.dataset.delta) || 0;
            const deltab = parseFloat(rowb.dataset.delta) || 0;
            return ascending ? deltaa - deltab : deltab - deltaa;
        });
        rows.forEach(row => tbody.appendChild(row));
        header.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
        if (cmpsorthidden) {
            cmpsorthidden.value = ascending ? 'asc' : 'desc';
        }
    };

    header.addEventListener('click', activate);
    header.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            activate();
        }
    });
};

/**
 * Wire every row's click-through to the activity detail drawer, consistent with how
 * local_datacurso_heatmap/findings already jumps from a finding card to the same drawer.
 *
 * @param {Element} root Report root element (`dchm:select` is dispatched on this).
 * @param {Element} table The compare table root.
 */
const initRowSelect = (root, table) => {
    queryAll(table, '[data-region="compare-row"]').forEach(row => {
        const activate = () => {
            const cmid = row.dataset.cmid;
            if (cmid === undefined || cmid === '') {
                return;
            }
            if (cmid === '0') {
                root.dispatchEvent(new CustomEvent('dchm:select', {detail: {type: 'coursepage', id: 0}}));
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
        row.addEventListener('click', activate);
        row.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                activate();
            }
        });
    });
};

/**
 * Initialise the compare table's interactivity, if the table is present on the page at all (the
 * "no comparable data"/suppressed states render no table, {@see templates/compare.mustache}).
 */
export const init = () => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.compareInitialised) {
        return;
    }
    const table = root.querySelector('[data-region="compare-table"]');
    if (!table) {
        return;
    }
    root.dataset.compareInitialised = '1';

    initSort(table, root);
    initRowSelect(root, table);
};

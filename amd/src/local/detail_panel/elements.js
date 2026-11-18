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
 * DOM building blocks of the detail panel: the JSON island reader, the focus-trap list, the
 * metric cards, the cohort bars and the hidden-section reset.
 *
 * Every value is set via `textContent`, never `innerHTML`, so an activity name can never inject
 * markup into the page.
 *
 * @module     local_datacurso_heatmap/local/detail_panel/elements
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Read and parse the `dchm-data` JSON island, if present and valid.
 *
 * @param {Element} root Report root element.
 * @return {?Object} Parsed data, or null.
 */
export const readIsland = root => {
    const island = root.querySelector('[data-region="dchm-data"]');
    if (!island) {
        return null;
    }
    if (island.dchmParsed === undefined) {
        // Parsed once per page: every module reading the island shares this one result.
        try {
            island.dchmParsed = JSON.parse(island.textContent);
        } catch (exception) {
            island.dchmParsed = null;
        }
    }
    return island.dchmParsed;
};

/**
 * Elements a focus trap should cycle through, in DOM order. `querySelectorAll` may be absent on a
 * bare test stub, in which case there is nothing to trap focus within and an empty list is
 * returned rather than throwing.
 *
 * @param {Element} panel Detail panel element.
 * @return {Element[]} Focusable descendants, in document order.
 */
export const focusableIn = panel => {
    if (typeof panel.querySelectorAll !== 'function') {
        return [];
    }
    const selector = 'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), ' +
        'textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
    return Array.from(panel.querySelectorAll(selector));
};

/**
 * Build one metric-card element (item 3: "Resumen" grid, 2 columns desktop / 1 mobile via CSS).
 *
 * @param {string} label Card label (already localized).
 * @param {string} value Big headline value (already formatted).
 * @param {?string} sub Secondary, smaller line under the value, or null/undefined to skip.
 * @param {?number} barpct A 0-100 bar percentage, or null/undefined for no bar.
 * @return {Element} The card element.
 */
export const buildCard = (label, value, sub, barpct) => {
    const card = document.createElement('div');
    card.className = 'local-datacurso-heatmap-detail-card';
    const labelEl = document.createElement('span');
    labelEl.className = 'local-datacurso-heatmap-detail-card-label';
    labelEl.textContent = label;
    const valueEl = document.createElement('span');
    valueEl.className = 'local-datacurso-heatmap-detail-card-value';
    valueEl.textContent = value;
    card.appendChild(labelEl);
    card.appendChild(valueEl);
    if (typeof barpct === 'number') {
        const bar = document.createElement('span');
        bar.className = 'local-datacurso-heatmap-detail-bar';
        const fill = document.createElement('span');
        fill.className = 'local-datacurso-heatmap-detail-bar-fill';
        fill.style.width = Math.max(0, Math.min(100, barpct)) + '%';
        bar.appendChild(fill);
        card.appendChild(bar);
    }
    if (sub) {
        const subEl = document.createElement('span');
        subEl.className = 'local-datacurso-heatmap-detail-card-sub';
        subEl.textContent = sub;
        card.appendChild(subEl);
    }
    return card;
};

/**
 * Build one labelled cohort bar row (item 3: "Notas altas vs. En riesgo").
 *
 * @param {string} label Row label (already localized).
 * @param {string} value Displayed value text alongside the bar.
 * @param {number} barpct A 0-100 bar percentage.
 * @return {Element} The row element.
 */
export const buildCohortRow = (label, value, barpct) => {
    const row = document.createElement('div');
    row.className = 'local-datacurso-heatmap-detail-cohort-row';
    const labelEl = document.createElement('span');
    labelEl.className = 'local-datacurso-heatmap-detail-cohort-label';
    labelEl.textContent = label;
    const bar = document.createElement('span');
    bar.className = 'local-datacurso-heatmap-detail-bar';
    const fill = document.createElement('span');
    fill.className = 'local-datacurso-heatmap-detail-bar-fill';
    fill.style.width = Math.max(0, Math.min(100, barpct)) + '%';
    bar.appendChild(fill);
    const valueEl = document.createElement('span');
    valueEl.className = 'local-datacurso-heatmap-detail-cohort-value';
    valueEl.textContent = value;
    row.appendChild(labelEl);
    row.appendChild(bar);
    row.appendChild(valueEl);
    return row;
};

/**
 * Hide a section and clear its body, the shared shape for every optional section of the panel.
 *
 * @param {?Element} section The section element, or null on a bare test stub.
 * @param {?Element} body The body element to clear, or null.
 */
export const hideSection = (section, body) => {
    if (section) {
        section.hidden = true;
    }
    if (body) {
        body.innerHTML = '';
    }
};

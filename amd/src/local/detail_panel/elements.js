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
 * metric cards (templates/detail_card.mustache, through core/templates), the cohort bars and the
 * hidden-section reset.
 *
 * Card texts are escaped by the template; every other value is set via `textContent`, never
 * `innerHTML`, so an activity name can never inject markup into the page.
 *
 * @module     local_datacurso_heatmap/local/detail_panel/elements
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Templates from 'core/templates';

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
 * The context of one metric card (templates/detail_card.mustache).
 *
 * @param {string} label Card label (already localized).
 * @param {string} value Big headline value (already formatted).
 * @param {?string} sub Secondary, smaller line under the value, or null/undefined to skip.
 * @param {?number} barpct A 0-100 bar percentage, or null/undefined for no bar.
 * @return {Object} Template context.
 */
export const cardContext = (label, value, sub, barpct) => ({
    label,
    value,
    sub: sub || '',
    hasbar: typeof barpct === 'number',
    barpct: typeof barpct === 'number' ? Math.max(0, Math.min(100, barpct)) : 0,
});

/**
 * Render the metric cards into the grid, in order. A newer render of the same grid wins: when a
 * teacher opens another activity before the cards arrive, the older cards are dropped.
 *
 * @param {Element} container The card grid.
 * @param {Object[]} contexts Card contexts from {@see cardContext}.
 * @return {Promise<void>}
 */
export const renderCards = async(container, contexts) => {
    const token = (container.dchmRenderToken || 0) + 1;
    container.dchmRenderToken = token;
    container.innerHTML = '';
    const rendered = await Promise.all(
        contexts.map(context => Templates.renderForPromise('local_datacurso_heatmap/detail_card', context))
    );
    if (container.dchmRenderToken !== token) {
        return;
    }
    rendered.forEach(({html, js}) => Templates.appendNodeContents(container, html, js));
};

/**
 * The URL of a page of this site, or null for anything else (another site, a script URL, nothing).
 *
 * @param {?string} url Candidate URL.
 * @return {?string} The URL when it starts with this site's wwwroot, otherwise null.
 */
export const siteUrl = url => {
    const wwwroot = (typeof M !== 'undefined' && M.cfg && M.cfg.wwwroot) ? String(M.cfg.wwwroot) : '';
    if (!wwwroot || typeof url !== 'string' || !url.startsWith(wwwroot + '/')) {
        return null;
    }
    return url;
};

/**
 * Build one labelled cohort bar row (item 3: "Notas altas vs. En riesgo"): the short level name
 * on screen, the full name ("Alcance – Notas altas") on the progress bar for screen readers.
 *
 * @param {string} label Short row label (already localized).
 * @param {string} value Displayed value text alongside the bar.
 * @param {number} barpct A 0-100 bar percentage.
 * @param {string} [fulllabel] Full name of the bar, the short label when omitted.
 * @return {Element} The row element.
 */
export const buildCohortRow = (label, value, barpct, fulllabel = label) => {
    const row = document.createElement('div');
    row.className = 'local-datacurso-heatmap-detail-cohort-row';
    const labelEl = document.createElement('span');
    labelEl.className = 'local-datacurso-heatmap-detail-cohort-label';
    labelEl.textContent = label;
    const pct = Math.max(0, Math.min(100, barpct));
    const bar = document.createElement('span');
    bar.className = 'progress local-datacurso-heatmap-detail-progress';
    const fill = document.createElement('span');
    fill.className = 'progress-bar';
    fill.setAttribute('role', 'progressbar');
    fill.setAttribute('aria-valuenow', String(pct));
    fill.setAttribute('aria-valuemin', '0');
    fill.setAttribute('aria-valuemax', '100');
    fill.setAttribute('aria-label', fulllabel);
    fill.style.width = pct + '%';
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

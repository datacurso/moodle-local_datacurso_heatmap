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
 * Wires the map tab's metric selector to a client-side recolor (spec P1/Metric Selector:
 * switching metric recolors the map "without a page reload"), plus every tab's OWN auto-submitting
 * filter controls (round-4 UX rescope, binding: replaces the round-3 single shared sidebar
 * filters form with one independent filters row per tab, `[data-region="tab-filters-form"]` --
 * templates/tabfilters.mustache): the "Periodo" preset chips, the "Estudiantes" cohort segmented
 * control and the "Grupo" select all submit THEIR OWN form immediately on change (there is no
 * generic "Apply filters" button on a JS-enabled page). Only the metric switch itself is required
 * to avoid a reload (spec P1); every other control here is a plain GET submit, same as before, the
 * only difference is WHO triggers it (JS on change, instead of a manual button click) and which of
 * the (now possibly several, one per tab) forms it submits.
 *
 * @module     local_datcursoheatmap/filters
 * @copyright  2026 DataCurso
 * @license    http://www.gpl.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Read and parse the `dchm-data` JSON island, if present and valid.
 *
 * @param {Element} root Report root element.
 * @return {?Object} Parsed data, or null.
 */
const readIsland = root => {
    const island = root.querySelector('[data-region="dchm-data"]');
    if (!island) {
        return null;
    }
    try {
        return JSON.parse(island.textContent);
    } catch (exception) {
        return null;
    }
};

/**
 * `element.querySelectorAll()`, tolerating an element (in a minimal test double) that does not
 * implement it at all -- every real DOM element does, this only guards against the reduced
 * fixtures this module's own Node tests use for the metric-select-only behaviour.
 *
 * @param {Element} element Element to query within.
 * @param {string} selector CSS selector.
 * @return {Element[]} Matching elements, or an empty array.
 */
const queryAll = (element, selector) => (
    typeof element.querySelectorAll === 'function' ? Array.from(element.querySelectorAll(selector)) : []
);

/**
 * Wire the map tab's metric selector's live recolor (unchanged behaviour, see this module's own
 * docblock) plus keeping its own tab-filters form's hidden `metric` input (`[data-region=
 * "metric-hidden"]`) in sync, so a later auto-submit of any OTHER control in that same form (e.g.
 * a period/cohort/group change) still carries the currently selected metric along.
 *
 * @param {Element} root Report root element.
 */
const initMetricSelect = root => {
    const select = root.querySelector('[data-region="metric-select"]');
    if (!select) {
        return;
    }
    const data = readIsland(root) || {};
    const units = data.metricunits || {};
    const unitnode = root.querySelector('[data-region="legend-unit"]');
    const hiddeninput = root.querySelector('[data-region="metric-hidden"]');

    select.addEventListener('change', () => {
        root.dispatchEvent(new CustomEvent('dchm:metric', {detail: {metric: select.value}}));
        if (unitnode && Object.prototype.hasOwnProperty.call(units, select.value)) {
            unitnode.textContent = units[select.value];
        }
        if (hiddeninput) {
            hiddeninput.value = select.value;
        }
    });
};

/**
 * Wire ONE preset-chip radio group (round-5 UX rescope: the compare tab's own second "Comparar
 * con" chip row -- "Período anterior"/"Personalizado"). Picking the fixed preset fills the (now
 * hidden) from/to inputs from that chip's own `data-from`/`data-to` and submits immediately;
 * picking the group's own "custom" value only reveals the custom date-range fields, never auto-
 * submits -- the teacher still has to type a range and press "Comparar".
 *
 * @param {Element} form One tab's own `[data-region="tab-filters-form"]` element.
 * @param {Object} regions `{radios, from, to, customRange}` `data-region` names for this group's
 *                         own radios/date inputs/custom-range reveal container.
 * @param {Function} submit Submits the form (no-op if none of this group's radios are present).
 */
const wirePresetGroup = (form, regions, submit) => {
    const radios = queryAll(form, `[data-region="${regions.radios}"]`);
    if (!radios.length) {
        return;
    }
    const fromInput = form.querySelector(`[data-region="${regions.from}"]`);
    const toInput = form.querySelector(`[data-region="${regions.to}"]`);
    const customRange = form.querySelector(`[data-region="${regions.customRange}"]`);

    radios.forEach(radio => {
        radio.addEventListener('change', () => {
            if (radio.value === 'custom') {
                if (customRange) {
                    customRange.hidden = false;
                }
                if (fromInput && typeof fromInput.focus === 'function') {
                    fromInput.focus();
                }
                return;
            }
            if (customRange) {
                customRange.hidden = true;
            }
            if (fromInput) {
                fromInput.value = radio.dataset.from || '';
            }
            if (toInput) {
                toInput.value = radio.dataset.to || '';
            }
            submit();
        });
    });
};

/**
 * Wire the "Periodo" card's own preset LINKS (UX round 7 rescope, binding: replaces the old
 * "Periodo" preset radio chips -- the two date inputs are now always visible and ARE the period,
 * so there is no more "custom" option to reveal). Each link already carries a real href (a no-JS
 * click just navigates there, view.php's own local_datcursoheatmap_view_preset_url()); with JS,
 * clicking one instead fills the SAME tab's own date inputs from the link's own `data-from`/
 * `data-to` and submits immediately, never triggering a full navigation.
 *
 * @param {Element} form One tab's own `[data-region="tab-filters-form"]` element.
 * @param {Function} submit Submits the form.
 */
const wirePresetLinks = (form, submit) => {
    const links = queryAll(form, '[data-region="period-preset-link"]');
    if (!links.length) {
        return;
    }
    const fromInput = form.querySelector('[data-region="range-from"]');
    const toInput = form.querySelector('[data-region="range-to"]');

    links.forEach(link => {
        link.addEventListener('click', event => {
            if (typeof event.preventDefault === 'function') {
                event.preventDefault();
            }
            if (fromInput) {
                fromInput.value = link.dataset.from || '';
            }
            if (toInput) {
                toInput.value = link.dataset.to || '';
            }
            submit();
        });
    });
};

/**
 * Wire one tab's own filters form: the "Periodo" preset links ({@see wirePresetLinks}), round-5's
 * own "Comparar con" chips (compare tab only, {@see wirePresetGroup}), plus every other auto-
 * submitting control in the SAME form -- the "Estudiantes" cohort segmented control and the
 * "Grupo" select, both a plain "submit on change". Every control here is scoped to THIS form
 * (never the whole page), since round-4 renders up to four of these forms at once, one per tab.
 *
 * @param {Element} form One tab's own `[data-region="tab-filters-form"]` element.
 */
const initFormFilters = form => {
    const submit = () => {
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        }
    };

    wirePresetLinks(form, submit);
    wirePresetGroup(form, {
        radios: 'compare-preset', from: 'compare-range-from', to: 'compare-range-to', customRange: 'compare-custom-range',
    }, submit);

    queryAll(form, '[data-region="cohort-option"], [data-region="group-select"]').forEach(control => {
        control.addEventListener('change', submit);
    });
};

/**
 * Initialise every tab's filter control wiring.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datcursoheatmap-report"]');
    if (!root || root.dataset.filtersInitialised) {
        return;
    }
    root.dataset.filtersInitialised = '1';

    initMetricSelect(root);

    queryAll(root, '[data-region="tab-filters-form"]').forEach(initFormFilters);
};

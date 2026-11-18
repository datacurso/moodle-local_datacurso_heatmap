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
 * Wires the map tab's metric selector to a client-side recolor (switching metric
 * recolors the map "without a page reload"), plus every tab's OWN auto-submitting
 * filter controls (one independent filters row per tab, `[data-region="tab-filters-form"]` --
 * templates/tabfilters.mustache): the "Periodo" preset chips, the "Estudiantes" cohort segmented
 * control and the "Grupo" select all submit THEIR OWN form immediately on change (there is no
 * generic "Apply filters" button on a JS-enabled page). Only the metric switch itself is required
 * to avoid a reload; every other control here is a plain GET submit, same as before, the
 * only difference is WHO triggers it (JS on change, instead of a manual button click) and which of
 * the (now possibly several, one per tab) forms it submits.
 *
 * @module     local_datacurso_heatmap/filters
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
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
 * Carry a metric chosen without reloading into every other tab's form and link: their hidden
 * `metric` fields and the `metric` parameter of their links (reset links, presets without JS),
 * so applying a filter on another tab comes back with the metric the teacher is looking at.
 *
 * @param {Element} root Report root element.
 * @param {string} metric Newly selected metric name.
 */
const syncMetricElsewhere = (root, metric) => {
    queryAll(root, 'input[type="hidden"][name="metric"]').forEach(input => {
        input.value = metric;
    });
    const encoded = encodeURIComponent(metric);
    queryAll(root, 'a[href*="metric="]').forEach(link => {
        link.href = link.href.replace(/([?&])metric=[^&#]*/, `$1metric=${encoded}`);
    });
};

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
        syncMetricElsewhere(root, select.value);
    });
};

/**
 * Enable or disable a group's own custom date inputs. A disabled input is neither validated nor
 * submitted, so a fixed preset never sends (or is blocked by) dates it does not use.
 *
 * @param {Array} inputs The group's from/to inputs (missing ones are null).
 * @param {boolean} enabled Whether the inputs take part in the form.
 */
const setCustomInputsEnabled = (inputs, enabled) => {
    inputs.forEach(input => {
        if (input) {
            input.disabled = !enabled;
        }
    });
};

/**
 * The value of the checked radio in a group, or '' when none is checked.
 *
 * @param {Array} radios The group's radios.
 * @return {string}
 */
const checkedValue = radios => {
    const checked = radios.find(radio => radio.checked);
    if (!checked) {
        return '';
    }
    return checked.value;
};

/**
 * Wire ONE preset-chip radio group (the compare tab's own second "Comparar
 * con" chip row -- "Período anterior"/"Personalizado"). Picking the fixed preset fills the (now
 * hidden) from/to inputs from that chip's own `data-from`/`data-to`, disables them and submits
 * immediately (the server takes the preset, never those dates); picking the group's own "custom"
 * value only enables and reveals the custom date-range fields, never auto-submits -- the teacher
 * still has to type a range and press "Comparar". On load, the inputs start disabled while a fixed
 * preset is the checked choice.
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
    const inputs = [fromInput, toInput];
    const initial = checkedValue(radios);
    if (initial !== '' && initial !== 'custom') {
        setCustomInputsEnabled(inputs, false);
    }

    radios.forEach(radio => {
        radio.addEventListener('change', () => {
            if (radio.value === 'custom') {
                setCustomInputsEnabled(inputs, true);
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
            setCustomInputsEnabled(inputs, false);
            submit();
        });
    });
};

/**
 * Wire the "Periodo" card's own preset LINKS (replaces the old
 * "Periodo" preset radio chips -- the two date inputs are now always visible and ARE the period,
 * so there is no more "custom" option to reveal). Each link already carries a real href (a no-JS
 * click just navigates there, view.php's own local_datacurso_heatmap_view_preset_url()); with JS,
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
 * Whether a `submit` event was triggered by one of the "Descargar" card's own export buttons
 * (`data-region="export-button"`), read off the standard `SubmitEvent.submitter` (the actual
 * button/input that caused this particular submission, which is what lets ONE form carry several
 * differently-targeted submit buttons in the first place -- see templates/exportcard.mustache's
 * own docblock). This still works unchanged after the moved-to-infobar change: `submitter` is set
 * by the browser to whichever button actually triggered the submission, regardless of whether that
 * button is a DOM descendant of the form it submits (it is now associated only via its own
 * `form="..."` attribute).
 *
 * @param {Event} event The form's `submit` event.
 * @return {boolean} True when an export button caused this submission.
 */
const isExportSubmit = event => Boolean(
    event.submitter && event.submitter.dataset && event.submitter.dataset.region === 'export-button'
);

/**
 * This form's own "Descargar" card export buttons (moved-to-infobar change): they are no longer
 * DOM descendants of this form (templates/exportcard.mustache now renders them in the right-hand
 * infobar column), so `form.querySelectorAll(...)` can no longer find them. Each button still
 * carries a `form="<this form's own id>"` attribute, which per the HTML spec makes it a member of
 * `HTMLFormElement.elements` for that form regardless of its position in the DOM -- so `elements`
 * is tried first. A plain `[form="<id>"]` document query is the fallback for a minimal test double
 * that does not implement `elements` (this module's own Node tests).
 *
 * @param {Element} form One tab's own `[data-region="tab-filters-form"]` element.
 * @return {Element[]} This form's own export buttons, wherever in the DOM they actually live.
 */
const exportButtons = form => {
    if (form.elements && typeof form.elements.length === 'number') {
        return Array.from(form.elements).filter(
            element => element.dataset && element.dataset.region === 'export-button'
        );
    }
    if (form.id && typeof document !== 'undefined') {
        return queryAll(document, `[form="${form.id}"][data-region="export-button"]`);
    }
    return [];
};

/**
 * Wire the "Descargar" card's own submit guard (spec "Dirty-date JS guard, graceful no-JS";
 * design's export.php docblock): every `<input type="date">` in THIS tab's own form. Two cases,
 * checked only when the submission actually came from an export button ({@see isExportSubmit}):
 *
 * (a) The focus is still sitting inside one of this form's own `<input>` fields when the
 *     submission fires -- an *implicit* Enter keypress in a text/date field, which some browsers
 *     route to whichever submit button happens to be first/default in the form, not necessarily
 *     the one the teacher meant to activate. That is never a deliberate "download this" click, so
 *     it is redirected to a normal filter-apply submit instead (this tab's own view.php action),
 *     exactly as if the teacher had clicked "Aplicar rango" themselves.
 * (b) A genuine click on an export button, but with an unapplied edit: if any date input's value
 *     no longer matches its own `defaultValue` (typed, never submitted), the click is blocked and
 *     the card's own warning line (`[data-region="export-unapplied-warning"]`) is revealed instead
 *     -- exporting must never silently ship stale, unapplied filters. Moved-to-infobar change: that
 *     warning line is no longer inside this form either, so it is found the same way as the export
 *     buttons themselves ({@see exportButtons}), then scoped down to its own card via `closest()`.
 *
 * Neither case can happen without JS: a no-JS page has no way to intercept the click at all, so
 * export.php there simply reads the last APPLIED (server-rendered) state, which is exactly what
 * case (a) restores here too.
 *
 * @param {Element} form One tab's own `[data-region="tab-filters-form"]` element.
 */
const wireExportGuard = form => {
    form.addEventListener('submit', event => {
        if (!isExportSubmit(event)) {
            return;
        }

        const active = typeof document !== 'undefined' ? document.activeElement : null;
        const activeIsOwnInput = Boolean(
            active && active.tagName === 'INPUT' && typeof form.contains === 'function' && form.contains(active)
        );
        if (activeIsOwnInput) {
            event.preventDefault();
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else if (typeof form.submit === 'function') {
                form.submit();
            }
            return;
        }

        const dirty = queryAll(form, 'input[type="date"]').some(input => input.value !== input.defaultValue);
        if (dirty) {
            event.preventDefault();
            exportButtons(form).forEach(button => {
                const card = typeof button.closest === 'function' ? button.closest('[data-region="export-card"]') : null;
                const warning = card && typeof card.querySelector === 'function'
                    ? card.querySelector('[data-region="export-unapplied-warning"]') : null;
                if (warning) {
                    warning.hidden = false;
                }
            });
        }
    });
};

/**
 * Wire one tab's own filters form: the "Periodo" preset links ({@see wirePresetLinks}), the
 * "Comparar con" chips (compare tab only, {@see wirePresetGroup}), every other auto-
 * submitting control in the SAME form -- the "Estudiantes" cohort segmented control and the
 * "Grupo" select, both a plain "submit on change" -- plus the "Descargar" card's own submit guard
 * ({@see wireExportGuard}). Every control here is scoped to THIS form (never the whole page),
 * since the report renders up to four of these forms at once, one per tab.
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

    wireExportGuard(form);
};

/**
 * Initialise every tab's filter control wiring.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.filtersInitialised) {
        return;
    }
    root.dataset.filtersInitialised = '1';

    initMetricSelect(root);

    queryAll(root, '[data-region="tab-filters-form"]').forEach(initFormFilters);
};

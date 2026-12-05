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
 * Wires every report tab's filters form (templates/tabfilters.mustache). One rule for all of them:
 * Period, Group, Grade level and Compare with apply with the form's "Apply" button, never on
 * change. Only the map's Metric acts at once, because it only recolours the map (no new data). The
 * period and compare-with selects fill or reveal their own From and To inputs. The download
 * menu's guard warns when any filter was changed and not applied yet.
 *
 * @module     local_datacurso_heatmap/filters
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString} from 'core/str';

/**
 * Show the unit caption of a metric under the legend, in the page language.
 *
 * @param {Element} unitnode The legend unit caption.
 * @param {string} metric Metric name.
 * @return {Promise<void>}
 */
const showUnit = async(unitnode, metric) => {
    unitnode.textContent = await getString(`unitlabel:${metric}`, 'local_datacurso_heatmap');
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
 * `element.querySelector()`, tolerating a reduced test double without it ({@see queryAll}).
 *
 * @param {Element} element Element to query within.
 * @param {string} selector CSS selector.
 * @return {?Element} The first match, or null.
 */
const queryOne = (element, selector) => (
    typeof element.querySelector === 'function' ? element.querySelector(selector) : null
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
 * Wire the map tab's metric selector: it recolours the map at once (no reload) and keeps its own
 * form's hidden `metric` input (`[data-region="metric-hidden"]`) in sync, so "Apply" carries the
 * metric being looked at.
 *
 * @param {Element} root Report root element.
 */
const initMetricSelect = root => {
    const select = root.querySelector('[data-region="metric-select"]');
    if (!select) {
        return;
    }
    const unitnode = root.querySelector('[data-region="legend-unit"]');
    const hiddeninput = root.querySelector('[data-region="metric-hidden"]');

    select.addEventListener('change', () => {
        root.dispatchEvent(new CustomEvent('dchm:metric', {detail: {metric: select.value}}));
        if (unitnode) {
            showUnit(unitnode, select.value);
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
 * The chosen `<option>` of a select, found by its value.
 *
 * @param {Element} select The select.
 * @return {?Object} The option, or null.
 */
const chosenOption = select => Array.from(select.options || []).find(option => option.value === select.value) || null;

/**
 * Fill a From/To pair with the dates an option carries in `data-from`/`data-to`.
 *
 * @param {Object} option The chosen option.
 * @param {?Element} fromInput From input.
 * @param {?Element} toInput To input.
 */
const fillDates = (option, fromInput, toInput) => {
    if (fromInput) {
        fromInput.value = (option && option.dataset.from) || '';
    }
    if (toInput) {
        toInput.value = (option && option.dataset.to) || '';
    }
};

/**
 * Wire the period select. A shortcut fills From and To and hides them; they stay enabled, because
 * they are what the form sends (the select has no name). "Custom" shows them and focuses From.
 * Nothing is submitted: "Apply" does that.
 *
 * The From input's min/max only fit the dates typed by hand: a shortcut can lie outside them, and
 * a hidden input that fails them would block "Apply" without a visible message. They are removed
 * while a shortcut is chosen and put back for "Custom"; the server clamps the range anyway.
 *
 * @param {Element} form One tab's `[data-region="tab-filters-form"]` element.
 */
const wirePeriodSelect = form => {
    const select = queryOne(form, '[data-region="period-select"]');
    if (!select) {
        return;
    }
    const fromInput = queryOne(form, '[data-region="range-from"]');
    const toInput = queryOne(form, '[data-region="range-to"]');
    const range = queryOne(form, '[data-region="custom-range"]');
    const limits = fromInput ? {min: fromInput.min, max: fromInput.max} : null;

    select.addEventListener('change', () => {
        const custom = select.value === 'custom';
        if (range) {
            range.hidden = !custom;
        }
        if (custom) {
            if (fromInput) {
                fromInput.min = limits.min;
                fromInput.max = limits.max;
                if (typeof fromInput.focus === 'function') {
                    fromInput.focus();
                }
            }
            return;
        }
        fillDates(chosenOption(select), fromInput, toInput);
        if (fromInput) {
            fromInput.min = '';
            fromInput.max = '';
        }
    });
};

/**
 * Wire the before / after view's "Compare with" select. "Previous period" fills its From and To,
 * hides and disables them (the server takes the choice, never those dates); "Custom" enables and
 * shows them and focuses From. Nothing is submitted: "Apply" does that.
 *
 * @param {Element} form One tab's `[data-region="tab-filters-form"]` element.
 */
const wireCompareSelect = form => {
    const select = queryOne(form, '[data-region="compare-preset-select"]');
    if (!select) {
        return;
    }
    const fromInput = queryOne(form, '[data-region="compare-range-from"]');
    const toInput = queryOne(form, '[data-region="compare-range-to"]');
    const range = queryOne(form, '[data-region="compare-custom-range"]');
    const inputs = [fromInput, toInput];
    setCustomInputsEnabled(inputs, select.value === 'custom');

    select.addEventListener('change', () => {
        const custom = select.value === 'custom';
        setCustomInputsEnabled(inputs, custom);
        if (range) {
            range.hidden = !custom;
        }
        if (custom) {
            if (fromInput && typeof fromInput.focus === 'function') {
                fromInput.focus();
            }
            return;
        }
        fillDates(chosenOption(select), fromInput, toInput);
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
 * Whether a named select (Group, Grade level, Compare with) is no longer on the option the page
 * was rendered with. A select rendered without a `selected` option starts on its first one.
 *
 * @param {Element} select The select.
 * @return {boolean}
 */
const isSelectChanged = select => {
    const options = Array.from(select.options || []);
    const rendered = Math.max(0, options.findIndex(option => option.defaultSelected));
    return options.length > 0 && select.selectedIndex !== rendered;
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
 *     exactly as if the teacher had clicked "Apply" themselves.
 * (b) A genuine click on an export button, but with an unapplied edit: if any date input's value
 *     no longer matches its own `defaultValue`, or any named select is no longer on the option the
 *     page was rendered with ({@see isSelectChanged}, task 3220), the click is blocked and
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

        const dirty = queryAll(form, 'input[type="date"]').some(input => input.value !== input.defaultValue)
            || queryAll(form, 'select[name]').some(isSelectChanged);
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
 * Wire one tab's filters form: the period select ({@see wirePeriodSelect}), the "Compare with"
 * select ({@see wireCompareSelect}) and the download guard ({@see wireExportGuard}). Group and
 * Grade level need no wiring: they apply with "Apply" like everything else. Every control is
 * scoped to this form, since the report renders four of them, one per tab.
 *
 * @param {Element} form One tab's `[data-region="tab-filters-form"]` element.
 */
const initFormFilters = form => {
    wirePeriodSelect(form);
    wireCompareSelect(form);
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

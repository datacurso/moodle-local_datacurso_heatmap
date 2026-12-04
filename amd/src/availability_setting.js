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
 * Course/category availability admin settings (design: Course/category availability): toggles the
 * picker's `hidden` attribute when the mode select changes (the consent scope setting too), and
 * re-renders the "current effect" summary client-side so it always matches what a fresh page load
 * with the same state would render server-side (design: "Live summary parity").
 *
 * The summary line templates come from core/str in the page language, raw (their `{$a}`
 * placeholder unsubstituted), and {@see describe} fills them. This module does not import
 * core/form-autocomplete: the course/category `<select multiple>` pickers are enhanced straight
 * from PHP via
 * `$PAGE->requires->js_call_amd('core/form-autocomplete', 'enhance', [...])`
 * (classes/admin/setting_availability.php) -- that call fires a native 'change' event on the
 * original `<select>` whenever its selection changes, which this module's own delegated 'change'
 * listener (bound on each setting's wrapper, not on the select directly) already picks up.
 *
 * @module     local_datacurso_heatmap/availability_setting
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getStrings} from 'core/str';
import Selectors from 'local_datacurso_heatmap/local/availability_setting/selectors';

/** @var {string[]} Summary line template keys, in the order describe() may emit them. */
const SUMMARY_KEYS = ['all', 'course_hide', 'course_only', 'course_hide_one', 'course_only_one', 'course_hide_none',
    'course_only_none', 'category_hide', 'category_only', 'category_hide_one', 'category_only_one', 'category_hide_none',
    'category_only_none',
    'override', 'rest_on', 'rest_off', 'andmore'];

/**
 * Load the raw summary line templates (placeholders unsubstituted) from core/str.
 *
 * @return {Promise<Object<string, string>>} The templates keyed by summary key.
 */
const loadSummaryTemplates = async() => {
    const requests = SUMMARY_KEYS.map(key => ({
        key: `setting:availability:summary:${key}`,
        component: 'local_datacurso_heatmap',
    }));
    const values = await getStrings(requests);
    const templates = {};
    SUMMARY_KEYS.forEach((key, index) => {
        templates[key] = values[index];
    });
    return templates;
};

/**
 * Put a value into the one `{$a}` placeholder of a line template.
 *
 * @param {string} template Localized line template.
 * @param {string|number} value Value for the placeholder.
 * @return {string} The line.
 */
const substitute = (template, value) => (template || '').replace('{$a}', String(value));

/**
 * The suffix of the course line for how many courses are chosen: none, one or several.
 *
 * @param {number} count Courses chosen.
 * @return {string} The suffix.
 */
const countSuffix = count => {
    if (count === 0) {
        return '_none';
    }
    return count === 1 ? '_one' : '';
};

/**
 * The summary line of the course card. Nothing chosen yet, one course, or several: each has its
 * own sentence.
 *
 * @param {{mode: string, count: number}} course State of the course card.
 * @param {Object<string, string>} templates Localized line templates.
 * @return {string} The line.
 */
const courseLine = (course, templates) => {
    const count = course.count || 0;
    return substitute(templates[`course_${course.mode}${countSuffix(count)}`], count);
};

/**
 * The summary line of the category card.
 *
 * @param {{mode: string, labels: string[]}} category State of the category card.
 * @param {Object<string, string>} templates Localized line templates.
 * @return {string} The line.
 */
const categoryLine = (category, templates) => {
    const labels = category.labels || [];
    if (labels.length === 0) {
        return templates[`category_${category.mode}_none`] || '';
    }
    // One category reads in the singular ("in the category: X"), like summary_lines().
    const key = (category.mode === 'hide' ? 'category_hide' : 'category_only') + (labels.length === 1 ? '_one' : '');
    const shown = labels.slice(0, 5);
    const more = labels.length - shown.length;
    let list = shown.join(', ');
    if (more > 0) {
        // Matches summary_lines(): `$list .= ' ' . get_string('...andmore', ..., $more)`.
        list += ' ' + substitute(templates.andmore, more);
    }
    return substitute(templates[key], list);
};

/**
 * Build the "current effect" summary lines for a given state, from a set of already-localized
 * line templates. Pure and side-effect free: {@see init} is the only caller that touches the DOM.
 *
 * Mirrors `\local_datacurso_heatmap\local\availability::summary_lines()`/`describe()` EXACTLY (design:
 * "Summary strings" / "Live summary parity") -- the shared tests/fixtures/availability_summary_cases.json
 * fixture is what keeps this in sync with that PHP method as either one changes. Each template uses
 * Moodle's own `{$a}` placeholder (one substitution per template, same as `get_string()`), never a
 * bespoke `{count}`/`{list}`/`{more}` token -- {@see loadSummaryTemplates} gets the RAW templates
 * from core/str, before any `$a` substitution.
 *
 * The final line is `rest_off` whenever EITHER card is in `'only'` mode (courses/categories not
 * explicitly listed become unavailable by default, per {@see evaluate()}'s own truth table:
 * `!(cmode==='only' || kmode==='only')`), and `rest_on` otherwise -- matches `summary_lines()`'s
 * `$anyonly` check exactly.
 *
 * @param {{course: {mode: string, count: number}, category: {mode: string, labels: string[]}}} state
 *        Current mode + selection for each card. A missing card defaults to `{mode: 'all'}`.
 * @param {Object<string, string>} strings Localized line templates keyed by summary key (the
 *        {@see SUMMARY_KEYS}), each using at most one `{$a}` placeholder.
 * @return {string[]} The summary lines, in the same order the PHP side emits them.
 */
export const describe = (state, strings) => {
    const templates = strings || {};
    const course = (state && state.course) || {mode: 'all', count: 0};
    const category = (state && state.category) || {mode: 'all', labels: []};
    const courserestricted = course.mode === 'hide' || course.mode === 'only';
    const categoryrestricted = category.mode === 'hide' || category.mode === 'only';

    if (!courserestricted && !categoryrestricted) {
        return [templates.all || ''];
    }

    const lines = [];
    if (courserestricted) {
        lines.push(courseLine(course, templates));
    }
    if (categoryrestricted) {
        lines.push(categoryLine(category, templates));
    }
    if (courserestricted && categoryrestricted) {
        lines.push(templates.override || '');
    }

    const anyonly = course.mode === 'only' || category.mode === 'only';
    lines.push(anyonly ? (templates.rest_off || '') : (templates.rest_on || ''));

    return lines;
};

/**
 * The mode chosen in a setting's select, or its closed mode when there is no select.
 *
 * @param {Element} card A `[data-region="dchm-availability-card"]` wrapper.
 * @return {string} The selected value.
 */
const selectedMode = card => {
    const select = card.querySelector(Selectors.modeselect);
    if (select && select.value) {
        return select.value;
    }
    return (card.dataset && card.dataset.closedmode) || 'all';
};

/**
 * Read the live DOM state of every `[data-region="dchm-availability-card"]` on the page.
 *
 * @param {Document|Element} root Node to search under (normally `document`).
 * @return {Object<string, {mode: string, count: number, labels: string[]}>} Keyed by each setting's
 *         `data-kind` ('course'/'category'/'consentscope').
 */
export const readState = root => {
    const state = {};
    if (!root || typeof root.querySelectorAll !== 'function') {
        return state;
    }
    Array.from(root.querySelectorAll(Selectors.regions.card)).forEach(card => {
        const kind = card.dataset && card.dataset.kind;
        if (!kind) {
            return;
        }
        const mode = selectedMode(card);
        const select = card.querySelector(Selectors.pickerselect);
        const selected = select ? Array.from(select.selectedOptions || []) : [];
        state[kind] = {
            mode,
            count: selected.length,
            labels: selected.map(option => option.text),
        };
    });
    return state;
};

/**
 * Show or hide a setting's pickers for its selected mode.
 *
 * @param {Element} card A `[data-region="dchm-availability-card"]` wrapper.
 */
const syncPickers = card => {
    // The consent scope setting names the value that hides its pickers; the availability settings
    // hide theirs under "all".
    const closedmode = (card.dataset && card.dataset.closedmode) || 'all';
    const mode = selectedMode(card);
    Array.from(card.querySelectorAll(Selectors.regions.picker)).forEach(picker => {
        picker.hidden = mode === closedmode;
    });
};

/**
 * Initialise the availability settings, the consent scope setting and the current effect. The
 * current effect only describes the 'course' and 'category' settings.
 *
 * @return {Promise<void>} Resolves once the summary texts are loaded and the settings wired.
 */
export const init = async() => {
    if (document.body && document.body.dataset.availabilityInitialised) {
        return;
    }
    const cards = Array.from(document.querySelectorAll(Selectors.regions.card));
    if (!cards.length) {
        return;
    }
    if (document.body) {
        document.body.dataset.availabilityInitialised = '1';
    }

    // The pickers react at once; the summary waits for its texts.
    let strings = null;
    const summary = document.querySelector(Selectors.regions.summary);

    const render = () => {
        if (!summary || !strings) {
            return;
        }
        const lines = describe(readState(document), strings);
        summary.innerHTML = '';
        lines.forEach(line => {
            const li = document.createElement('li');
            li.textContent = line;
            summary.appendChild(li);
        });
    };

    cards.forEach(card => {
        syncPickers(card);
        card.addEventListener('change', () => {
            syncPickers(card);
            render();
        });
    });

    strings = await loadSummaryTemplates();
    render();
};

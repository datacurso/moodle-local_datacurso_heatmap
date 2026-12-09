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
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

/**
 * Real recipient count for the intervene button of an activity with access restrictions.
 *
 * The map only knows how many students have not opened an activity; with restrictions (dates,
 * grades, groups...) some of them cannot see it, so the button would promise more students than
 * the dialog lists. For those activities the panel asks the same function the dialog uses and
 * shows its count, or "No recipients" with the reason.
 *
 * @module     local_datacurso_heatmap/local/detail_panel/intervene_count
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {fetchRecipients} from 'local_datacurso_heatmap/local/intervention_modal/requests';
import {fill} from 'local_datacurso_heatmap/local/detail_panel/strings';

/**
 * Ask the server how many students the dialog would list.
 *
 * @param {Object} reqcontext Report filters.
 * @param {Object} cm The activity, with its detail.
 * @return {Promise<?number>} The count, or null when the call failed.
 */
export const countRecipients = async(reqcontext, cm) => {
    try {
        const result = await fetchRecipients(reqcontext, {cmid: cm.cmid, criterion: cm.detail.intervenecriterion || ''});
        return Array.isArray(result && result.recipients) ? result.recipients.length : null;
    } catch (error) {
        // The dialog explains a failure when it opens; the plain button stays usable.
        return null;
    }
};

/**
 * Put the real count on the button, or say there is nobody to write to.
 *
 * @param {Object} elements Panel elements.
 * @param {Object} elements.button The intervene button.
 * @param {?Object} elements.note The line under it that says why nobody can be written to.
 * @param {Object} detail The activity's detail; updated so a later click knows the state.
 * @param {?number} count Real recipient count, null when unknown.
 * @param {Object<string, string>} strings Panel texts.
 */
export const applyRecipientCount = ({button, note}, detail, count, strings) => {
    if (count === null) {
        return;
    }
    if (count === 0) {
        detail.intervenedisabled = true;
        detail.intervenetext = strings.intervenenone;
        button.textContent = strings.intervenenone;
        button.disabled = true;
        if (note) {
            note.textContent = strings.intervenenonenote;
            note.hidden = false;
        }
        return;
    }
    const one = count === 1;
    detail.intervenetext = one ? strings.intervenesendone : fill(strings.intervenesend, count);
    button.textContent = detail.intervenetext;
    // The short text keeps the full sentence as its accessible name and tooltip.
    const label = one ? strings.intervenelabelone : fill(strings.intervenelabel, count);
    if (typeof button.setAttribute === 'function') {
        button.setAttribute('aria-label', label);
        button.setAttribute('title', label);
    }
};

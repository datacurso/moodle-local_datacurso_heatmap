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
 * Texts and body content of the follow-up message dialog: its language strings, the page data it
 * reads and the template context for the server's recipient answer.
 *
 * @module     local_datacurso_heatmap/local/intervention_modal/content
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString, getStrings} from 'core/str';
import Selectors from './selectors';

const COMPONENT = 'local_datacurso_heatmap';
const TEXTS = ['modaltitle', 'sendaction', 'loaderror', 'norecipients', 'sending', 'sentsuccess', 'senderror'];
const SEND_ERROR = 'intervention:senderror';
const TOO_MANY_RECIPIENTS = 'toomanyinterventionrecipients';

/** String keys of the error codes the send function can answer with. */
const ERRORS = {
    interventioncooldown: 'intervention:errorcooldown',
    toomanyinterventionstoday: 'intervention:errortoomanytoday',
    toomanyinterventionrecipients: 'intervention:errortoomanyrecipients',
    nointerventionrecipients: 'intervention:errornorecipients',
    invalidinterventionmessage: 'invalidinterventionmessage',
    interventionmessagetoolong: 'intervention:errortoolong',
};

/**
 * Read and parse the `dchm-data` JSON island, if present and valid.
 *
 * @param {Element} root Report root element.
 * @return {?Object} Parsed data, or null.
 */
export const readIsland = root => {
    const island = root.querySelector(Selectors.regions.island);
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
 * @param {string} name Text name.
 * @return {Object} core/str request of the text.
 */
const toRequest = name => ({key: `intervention:${name}`, component: COMPONENT});

/**
 * @param {Object} recipient Recipient from the server.
 * @return {Object} {id, fullname} for the template.
 */
const toRecipient = recipient => ({id: recipient.id, fullname: recipient.fullname || ''});

/**
 * Load the fixed texts of the dialog in one core/str call.
 *
 * @return {Promise<Object>} Texts by name.
 */
export const loadTexts = async() => {
    const requests = TEXTS.map(toRequest);
    const values = await getStrings(requests);
    const texts = {};
    for (const [index, name] of TEXTS.entries()) {
        texts[name] = values[index];
    }
    return texts;
};

/**
 * The result of a web service call that answered.
 *
 * @param {Object} data The function's data.
 * @return {Object} {ok, data, errorcode}.
 */
export const answered = data => ({ok: true, data: data || {}, errorcode: ''});

/**
 * The result of a web service call that was refused or could not reach the server.
 *
 * @param {*} exception core/ajax rejection: the function's exception, with its error code, or a
 *     network error without one.
 * @return {Object} {ok, data, errorcode}.
 */
export const refused = exception => {
    let errorcode = '';
    if (exception && typeof exception.errorcode === 'string') {
        errorcode = exception.errorcode;
    }
    return {ok: false, data: {}, errorcode};
};

/**
 * Whether a server answer is a success.
 *
 * @param {Object} result {ok, data, errorcode}.
 * @return {boolean}
 */
export const succeeded = result => Boolean(result && result.ok);

/**
 * Template context of the dialog body for the recipients answer.
 *
 * @param {Object} result {ok, data, errorcode}.
 * @param {Object} texts Dialog texts.
 * @return {Object} Template context.
 */
export const recipientsContext = (result, texts) => {
    if (!succeeded(result)) {
        return {status: texts.loaderror, hasrecipients: false};
    }
    const payload = result.data;
    const recipients = payload.recipients || [];
    if (!recipients.length) {
        return {status: texts.norecipients, hasrecipients: false};
    }
    return {
        status: '',
        hasrecipients: true,
        recipients: recipients.map(toRecipient),
        subject: payload.defaultsubject || '',
        message: payload.defaultbody || '',
    };
};

/**
 * The text for a failed send: the specific one for a known error code, the generic one otherwise.
 *
 * @param {Object} result {ok, data, errorcode}.
 * @param {Object} reqcontext Request context, with the recipient limit of one send.
 * @return {Promise<string>}
 */
export const errorText = (result, reqcontext) => {
    const code = result.errorcode;
    const key = ERRORS[code] || SEND_ERROR;
    if (code === TOO_MANY_RECIPIENTS) {
        return getString(key, COMPONENT, reqcontext.maxrecipients);
    }
    return getString(key, COMPONENT);
};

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
 * Server requests of the follow-up message dialog.
 *
 * The recipient list is resolved on the server only (ajax/get_recipients.php), and
 * ajax/send_intervention.php checks everything again before it sends.
 *
 * @module     local_datacurso_heatmap/local/intervention_modal/requests
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * POST a form body and read the JSON answer.
 *
 * @param {string} url Endpoint.
 * @param {URLSearchParams} body Form body.
 * @return {Promise<{ok: boolean, payload: Object}>} HTTP success flag and decoded answer.
 */
const post = async(url, body) => {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        body,
    });
    const payload = await response.json();
    return {ok: response.ok, payload};
};

/**
 * Ask the server who currently matches the criterion of an activity.
 *
 * @param {Object} reqcontext Report filters, endpoints and session key.
 * @param {Object} current {cmid, criterion} of the activity.
 * @return {Promise<{ok: boolean, payload: Object}>} The answer.
 */
export const fetchRecipients = async(reqcontext, current) => {
    const body = new URLSearchParams({
        courseid: `${reqcontext.courseid || 0}`,
        cmid: `${current.cmid}`,
        criterion: current.criterion,
        groupid: `${reqcontext.groupid || 0}`,
        cohort: reqcontext.cohort || 'all',
        from: reqcontext.from || '',
        to: reqcontext.to || '',
        sesskey: reqcontext.sesskey || '',
    });
    return post(reqcontext.getrecipientsurl, body);
};

/**
 * Send the message to the selected students.
 *
 * @param {Object} reqcontext Report filters, endpoints and session key.
 * @param {Object} current {cmid, criterion} of the activity.
 * @param {Object} message {subject, body, userids}.
 * @return {Promise<{ok: boolean, payload: Object}>} The answer.
 */
export const sendIntervention = async(reqcontext, current, message) => {
    const body = new URLSearchParams({
        courseid: `${reqcontext.courseid || 0}`,
        cmid: `${current.cmid}`,
        criterion: current.criterion,
        groupid: `${reqcontext.groupid || 0}`,
        from: reqcontext.from || '',
        to: reqcontext.to || '',
        subject: message.subject,
        body: message.body,
        sesskey: reqcontext.sesskey || '',
    });
    for (const userid of message.userids) {
        body.append('userids[]', userid);
    }
    return post(reqcontext.sendinterventionurl, body);
};

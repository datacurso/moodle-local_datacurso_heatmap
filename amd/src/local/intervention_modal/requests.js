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
 * Web service calls of the follow-up message dialog (db/services.php), through core/ajax: it sends
 * the session key and answers with the function's data, or rejects with its error code.
 *
 * The recipient list is resolved on the server only, and the send function checks everything
 * again before it sends.
 *
 * @module     local_datacurso_heatmap/local/intervention_modal/requests
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call as fetchMany} from 'core/ajax';

/**
 * The course, activity, criterion and period both functions take.
 *
 * @param {Object} reqcontext Report filters.
 * @param {Object} current {cmid, criterion} of the activity.
 * @return {Object} Arguments shared by both functions.
 */
const criterionArgs = (reqcontext, current) => {
    const courseid = Number(reqcontext.courseid || 0);
    const cmid = Number(current.cmid);
    const groupid = Number(reqcontext.groupid || 0);
    return {
        courseid,
        cmid,
        criterion: current.criterion,
        from: reqcontext.from || '',
        to: reqcontext.to || '',
        groupid,
    };
};

/**
 * Ask the server who currently matches the criterion of an activity.
 *
 * @param {Object} reqcontext Report filters.
 * @param {Object} current {cmid, criterion} of the activity.
 * @return {Promise<{recipients: Array, defaultsubject: string, defaultbody: string}>}
 */
export const fetchRecipients = (reqcontext, current) => {
    const args = criterionArgs(reqcontext, current);
    args.cohort = reqcontext.cohort || 'all';
    const [request] = fetchMany([{
        methodname: 'local_datacurso_heatmap_get_intervention_recipients',
        args,
    }]);
    return request;
};

/**
 * Send the message to the selected students.
 *
 * @param {Object} reqcontext Report filters.
 * @param {Object} current {cmid, criterion} of the activity.
 * @param {Object} message {subject, body, userids}.
 * @return {Promise<{interventionid: number, sent: number, nextallowed: number, nextallowedtext: string}>}
 */
export const sendIntervention = (reqcontext, current, message) => {
    const args = criterionArgs(reqcontext, current);
    args.subject = message.subject;
    args.body = message.body;
    args.userids = message.userids.map(Number);
    const [request] = fetchMany([{
        methodname: 'local_datacurso_heatmap_send_intervention',
        args,
    }]);
    return request;
};

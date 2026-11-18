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
 * Sends the tracker's visit summaries to the save visits web service.
 *
 * While the page is open a send goes through core/ajax. core/ajax cannot outlive the page, so the
 * send made while the student leaves posts the very same call list to lib/ajax/service.php itself,
 * as a keepalive request, with a beacon as the last resort. Every send ends in one outcome that
 * says what the tracker does with the summaries it carried.
 *
 * @module     local_datacurso_heatmap/local/tracker/repository
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call as fetchMany} from 'core/ajax';
import Config from 'core/config';

/** @var {string} The save visits web service. */
export const METHOD = 'local_datacurso_heatmap_save_visits';

/** @var {Object} What a send ended in. */
export const OUTCOME = {
    // The site stored the summaries: they leave the queue.
    stored: 'stored',
    // Not stored this time (network, busy site, rate limit, server error): kept and sent again.
    retry: 'retry',
    // The summaries are invalid: dropped, tracking goes on.
    discard: 'discard',
    // The student may not be tracked here (any more): tracking stops and nothing is kept.
    stop: 'stop',
};

/** @var {string[]} Error codes of an invalid send. */
const DISCARD_CODES = ['invalidparameter'];

/** @var {string[]} Error codes that mean the student is not, or no longer, tracked on this page. */
const STOP_CODES = [
    'servicerequireslogin',
    'requireloginerror',
    'invalidsesskey',
    'nopermissions',
    'errornotavailable',
    'errornoconsent',
    'servicenotavailable',
    'sitepolicynotagreed',
];

/**
 * The outcome of a send the web service answered with an exception.
 *
 * Anything that is not a known invalid or access answer (a network error, a busy site, the rate
 * limit, a database error) keeps the summaries for the next send.
 *
 * @param {Object|undefined} exception The exception of the answer, or the network error.
 * @return {string} One of OUTCOME.
 */
export const outcomeOf = exception => {
    const errorcode = exception && exception.errorcode;
    if (DISCARD_CODES.includes(errorcode)) {
        return OUTCOME.discard;
    }
    if (STOP_CODES.includes(errorcode)) {
        return OUTCOME.stop;
    }
    return OUTCOME.retry;
};

/**
 * The address of the web service, as core/ajax builds it, without extending the session.
 *
 * @param {string} sesskey Session key of the page.
 * @return {string}
 */
const serviceUrl = sesskey => {
    const key = encodeURIComponent(sesskey);
    return Config.wwwroot + '/lib/ajax/service.php?sesskey=' + key + '&info=' + METHOD + '&nosessionupdate=true';
};

/**
 * The arguments of one call.
 *
 * @param {number} courseid Course of the page.
 * @param {Object[]} visits Visit summaries in their wire shape.
 * @return {Object}
 */
const callArguments = (courseid, visits) => {
    const list = JSON.stringify(visits);
    return {courseid, visits: list};
};

/**
 * Send the summaries while the page stays open.
 *
 * nosessionupdate keeps a background send from extending the student's session and from sending
 * the page to the login screen when the session has ended.
 *
 * @param {number} courseid Course of the page.
 * @param {Object[]} visits Visit summaries in their wire shape.
 * @return {Promise<string>} One of OUTCOME.
 */
export const saveVisits = async(courseid, visits) => {
    const args = callArguments(courseid, visits);
    const [request] = fetchMany([{methodname: METHOD, args}], true, true, true);
    try {
        await request;
        return OUTCOME.stored;
    } catch (exception) {
        return outcomeOf(exception);
    }
};

/**
 * Queue a beacon; a queued beacon is no acknowledgement.
 *
 * @param {string} url Web service address.
 * @param {string} body JSON call list.
 */
const sendBeacon = (url, body) => {
    if (typeof navigator.sendBeacon !== 'function') {
        return;
    }
    try {
        // A text body is a CORS-safelisted beacon in every browser; service.php reads the raw body.
        navigator.sendBeacon(url, body);
    } catch {
        // Never block navigation.
    }
};

/**
 * The outcome of the answer lib/ajax/service.php gave to the exit send.
 *
 * @param {Response} response Fetch response.
 * @return {Promise<string>} One of OUTCOME.
 */
const readAnswer = async response => {
    let answers = null;
    try {
        answers = await response.json();
    } catch {
        return OUTCOME.retry;
    }
    if (!Array.isArray(answers) || !answers.length) {
        return OUTCOME.retry;
    }
    const [answer] = answers;
    if (answer.error) {
        return outcomeOf(answer.exception);
    }
    return OUTCOME.stored;
};

/**
 * Send the summaries while the student leaves the page.
 *
 * The browser keeps a keepalive request going after the page is gone; when it refuses one (size
 * or browser policy) a beacon still carries the same call list.
 *
 * @param {number} courseid Course of the page.
 * @param {string} sesskey Session key of the page.
 * @param {Object[]} visits Visit summaries in their wire shape.
 * @return {Promise<string>} One of OUTCOME.
 */
export const sendOnLeave = async(courseid, sesskey, visits) => {
    const url = serviceUrl(sesskey);
    const args = callArguments(courseid, visits);
    const body = JSON.stringify([{index: 0, methodname: METHOD, args}]);
    let response = null;
    try {
        response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json'},
            body,
            keepalive: true,
        });
    } catch {
        sendBeacon(url, body);
        return OUTCOME.retry;
    }
    return readAnswer(response);
};

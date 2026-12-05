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
 * Web service calls of the course report (db/services.php), through core/ajax: it sends the
 * session key and answers with the function's data, or rejects with its error code.
 *
 * @module     local_datacurso_heatmap/local/report/repository
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call as fetchMany} from 'core/ajax';

/**
 * Queue "Refresh now" for a course.
 *
 * @param {number} courseid Course id.
 * @return {Promise<{queued: boolean, retryafter: number}>}
 */
export const requestRefresh = courseid => {
    const [request] = fetchMany([{
        methodname: 'local_datacurso_heatmap_request_refresh',
        args: {courseid},
    }]);
    return request;
};

/**
 * Read the data token of a course report.
 *
 * @param {number} courseid Course id.
 * @param {Array<number>} groupids Groups the page shows.
 * @return {Promise<{token: string}>}
 */
export const getRefreshStatus = (courseid, groupids) => {
    const [request] = fetchMany([{
        methodname: 'local_datacurso_heatmap_get_refresh_status',
        args: {courseid, groupids},
    }]);
    return request;
};

/**
 * Ask whether the views a "Calculating…" tab waits for are ready.
 *
 * @param {number} courseid Course id.
 * @param {number} groupid Group id of the tab.
 * @param {number} since Time the page was rendered.
 * @param {Array<string>} keys View keys.
 * @return {Promise<{ready: boolean, retryafter: number}>}
 */
export const getSnapshotStatus = (courseid, groupid, since, keys) => {
    const [request] = fetchMany([{
        methodname: 'local_datacurso_heatmap_get_snapshot_status',
        args: {courseid, groupid, since, keys},
    }]);
    return request;
};

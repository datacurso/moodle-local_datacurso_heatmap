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
 * "Rows per page" select of each Report Builder table of the institutional view. The choice goes
 * to core's dynamic table (setPageSize), which keeps it in the table and sends it with every later
 * refresh, so paging, sorting and filtering keep the size chosen. After each refresh the select
 * shows the table's real size, and no option when core's "Show all" link was used.
 *
 * @module     local_datacurso_heatmap/institutional_perpage
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getPageSize, setPageSize} from 'core_table/dynamic';
import Events from 'core_table/local/dynamic/events';
import Notification from 'core/notification';

const SELECT = 'select[data-action="local_datacurso_heatmap-perpage"]';
const TABLE = '[data-region="core_table/dynamic"]';

/**
 * The dynamic table of the select's own section. Looked up each time, because every refresh
 * replaces the table node.
 *
 * @param {HTMLSelectElement} select The rows-per-page select.
 * @returns {HTMLElement|null}
 */
const tableOf = select => {
    const section = select.closest('section');
    return section ? section.querySelector(TABLE) : null;
};

/**
 * Show the table's current page size in its select, or no option for a size it does not offer.
 *
 * @param {HTMLSelectElement} select The rows-per-page select.
 */
const sync = select => {
    const table = tableOf(select);
    if (!table) {
        return;
    }
    const size = Number(getPageSize(table));
    select.selectedIndex = Array.from(select.options).findIndex(option => Number(option.value) === size);
};

/**
 * Apply a new choice to the table of the same section.
 *
 * @param {Event} event The change event.
 */
const change = event => {
    const target = event.target;
    const select = target && typeof target.closest === 'function' ? target.closest(SELECT) : null;
    if (!select) {
        return;
    }
    const table = tableOf(select);
    const size = Number(select.value);
    if (!table || !size) {
        return;
    }
    setPageSize(table, size).catch(Notification.exception);
};

/**
 * Listen for choices and keep the selects in step with their tables.
 */
export const init = () => {
    document.addEventListener('change', change);
    document.addEventListener(Events.tableContentRefreshed, () => document.querySelectorAll(SELECT).forEach(sync));
};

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
 * Keeps the sort and page links of the institutional view's Report Builder tables on the view.
 * Core gives every system report table the site root as base URL ("/?tsort=..."): a click works
 * through AJAX, but the same link opened in a new tab left the view. The server rewrites the links
 * of the first render; this module does it again after each table refresh.
 *
 * @module     local_datacurso_heatmap/institutional_links
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Events from 'core_table/local/dynamic/events';

/**
 * Point every root link of the page ("<wwwroot>/?...") to the institutional view.
 *
 * @param {string} base The institutional view URL of the category.
 */
const rebase = base => {
    const prefix = M.cfg.wwwroot + '/?';
    const separator = base.includes('?') ? '&' : '?';
    document.querySelectorAll('a[href^="' + prefix + '"]').forEach(link => {
        const href = link.getAttribute('href');
        if (href && href.startsWith(prefix)) {
            link.setAttribute('href', base + separator + href.slice(prefix.length));
        }
    });
};

/**
 * Rewrite the links now and after every table refresh.
 *
 * @param {string} base The institutional view URL of the category.
 */
export const init = base => {
    rebase(base);
    document.addEventListener(Events.tableContentRefreshed, () => rebase(base));
};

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
 * 7x24 calendar: the table itself is fully accessible without JavaScript (a real
 * <table>, <th scope="row">/<th scope="col"> headers), so a screen reader announces "day, hour,
 * value" for every cell natively while navigating the table -- no per-cell tabindex or aria-label
 * is needed (744 of those on a 31x24 grid made every keyboard user Tab 744
 * times, and doubled the template's markup weight for a label a table already gives for free).
 *
 * This module only mirrors the same "day at hour: value" text into a visible, `aria-live` status
 * line on MOUSE HOVER, for a sighted mouse user who would otherwise only ever see the bare
 * number/colour in a cell. It is a single delegated listener pair on the table itself (`mouseover`/
 * `mouseout`, which bubble -- `mouseenter`/`mouseleave` do not), never one listener per cell.
 * Keyboard users rely entirely on the table's own native row/column header navigation, so there is
 * deliberately no focus/blur wiring here at all.
 *
 * The three status texts come from core/str in the page language, raw: their {day}/{hour}/{value}
 * placeholders are filled here for each hovered cell.
 *
 * @module     local_datacurso_heatmap/calendar
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getStrings} from 'core/str';

const COMPONENT = 'local_datacurso_heatmap';

/**
 * Build the hover status text for one calendar cell from its row/column headers plus its own text.
 *
 * @param {Element} cell The <td> being hovered.
 * @param {Element[]} headercells The <thead> row's own header cells, in column order.
 * @param {string} format Data-bucket cell format, with {day}/{hour}/{value} placeholders.
 * @param {string} nodataformat No-data cell format, with {day}/{hour} placeholders.
 * @param {string} outofperiodformat Out-of-period cell format, with {day}/{hour} placeholders.
 * @returns {string}
 */
const textFor = (cell, headercells, format, nodataformat, outofperiodformat) => {
    const row = cell.parentElement;
    const dayheader = row ? row.querySelector('th[scope="row"]') : null;
    const day = dayheader ? dayheader.textContent.trim() : '';
    const hourheader = headercells[cell.cellIndex];
    const hour = hourheader ? hourheader.textContent.trim() : '';

    if (cell.hasAttribute('data-bucket')) {
        const value = cell.textContent.trim();
        return format.replace('{day}', day).replace('{hour}', hour).replace('{value}', value);
    }
    const empty = cell.hasAttribute('data-outofperiod') && outofperiodformat ? outofperiodformat : nodataformat;
    return empty.replace('{day}', day).replace('{hour}', hour);
};

/**
 * The daily trend is folded under the grid. Chart.js sizes its canvas while it is hidden, so on
 * opening a window resize lets core's chart code measure it again.
 *
 * @param {Element} root Report root.
 */
const watchTrend = root => {
    const trend = root.querySelector('[data-region="calendar-trend"]');
    if (!trend) {
        return;
    }
    trend.addEventListener('toggle', () => {
        if (trend.open) {
            window.dispatchEvent(new Event('resize'));
        }
    });
};

/**
 * Initialise the calendar's hover status line.
 *
 * @return {Promise<void>} Resolves once the status texts are loaded and the listeners wired.
 */
export const init = async() => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.calendarInitialised) {
        return;
    }
    const status = root.querySelector('[data-region="calendar-status"]');
    const table = root.querySelector('[data-region="calendar-table"]');
    if (!status || !table) {
        return;
    }
    root.dataset.calendarInitialised = '1';
    watchTrend(root);

    const [format, nodataformat, outofperiodformat] = await getStrings([
        {key: 'calendar:statusformat', component: COMPONENT},
        {key: 'calendar:statusnodata', component: COMPONENT},
        {key: 'calendar:statusoutofperiod', component: COMPONENT},
    ]);
    const headerrow = table.querySelector('thead tr');
    const headercells = headerrow ? Array.from(headerrow.children) : [];

    const show = cell => {
        status.textContent = textFor(cell, headercells, format, nodataformat, outofperiodformat);
    };
    const hide = () => {
        status.textContent = '';
    };

    // Event delegation (spec: one listener, not one per cell): mouseover/mouseout bubble, unlike
    // mouseenter/mouseleave, so a single pair of listeners on the table itself covers every cell.
    table.addEventListener('mouseover', event => {
        const cell = event.target.closest('td');
        if (cell && table.contains(cell)) {
            show(cell);
        }
    });
    table.addEventListener('mouseout', event => {
        const cell = event.target.closest('td');
        // The relatedTarget is null when the mouse leaves the window/document entirely; contains()
        // guards against clearing the status line when the pointer only moved to a child node
        // still inside the same cell (e.g. the no-data cell's own sr-only <span>).
        if (cell && !cell.contains(event.relatedTarget)) {
            hide();
        }
    });
};

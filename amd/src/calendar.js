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
 * 7x24 calendar (spec P2, D8): the table itself is fully accessible without JavaScript (real
 * <table> markup, <th scope>, and a per-cell aria-label carrying the same "day at hour: value"
 * text a sighted mouse user would get from a tooltip). This module only mirrors that same label
 * into a visible, `aria-live` status line on hover/focus, for a mouse or low-vision user who is
 * not in a screen reader's table-navigation mode and would otherwise only ever see the bare
 * number/colour in a cell.
 *
 * @module     local_datcursoheatmap/calendar
 * @copyright  2026 DataCurso
 * @license    http://www.gpl.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Initialise the calendar's hover/focus status line.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datcursoheatmap-report"]');
    if (!root || root.dataset.calendarInitialised) {
        return;
    }
    const status = root.querySelector('[data-region="calendar-status"]');
    const cells = Array.from(root.querySelectorAll('[data-region="calendar-cell"]'));
    if (!status || !cells.length) {
        return;
    }
    root.dataset.calendarInitialised = '1';

    const show = cell => {
        status.textContent = cell.getAttribute('aria-label') || '';
    };
    const hide = () => {
        status.textContent = '';
    };

    cells.forEach(cell => {
        cell.addEventListener('mouseenter', () => show(cell));
        cell.addEventListener('mouseleave', hide);
        cell.addEventListener('focus', () => show(cell));
        cell.addEventListener('blur', hide);
    });
};

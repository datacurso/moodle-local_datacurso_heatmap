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
 * The view switch of the activity-per-hour tab: "Typical week" (charts) or "By date" (the table by
 * date and hour). Both views are rendered on the server; this only moves the report's
 * `data-calendar-view` attribute, which styles.css and amd/src/charts.js follow, keeps the pressed state
 * of the buttons and remembers the choice for the next visit. Opening "By date" fires a window resize,
 * because the daily trend (a Chart.js chart) was drawn while that view was hidden.
 *
 * @module     local_datacurso_heatmap/calendar_view
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {setUserPreference} from 'core_user/repository';
import Notification from 'core/notification';

/** @type {string} User preference remembering the view: 1 for "By date", 0 for the typical week. */
const VIEW_PREFERENCE = 'local_datacurso_heatmap_calendarview';

/**
 * Initialise the view switch.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.calendarViewInitialised) {
        return;
    }
    const buttons = Array.from(root.querySelectorAll('[data-region="calendar-view-toggle"] [data-view]'));
    if (!buttons.length) {
        return;
    }
    root.dataset.calendarViewInitialised = '1';

    const press = view => buttons.forEach(button => {
        const pressed = button.dataset.view === view;
        button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        button.classList.toggle('active', pressed);
    });
    press(root.dataset.calendarView);

    buttons.forEach(button => button.addEventListener('click', () => {
        const view = button.dataset.view;
        if (view === root.dataset.calendarView) {
            return;
        }
        root.dataset.calendarView = view;
        press(view);
        if (view === 'date') {
            // The daily trend (Chart.js) was drawn inside a hidden view: a resize lets it measure itself.
            window.dispatchEvent(new Event('resize'));
        }
        // Remember the choice for the next visit; a failure only means it is not remembered.
        Promise.resolve(setUserPreference(VIEW_PREFERENCE, view === 'date' ? 1 : 0)).catch(Notification.exception);
    }));
};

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
 * "Ask Jedomi" button of the course report: opens the Jedomi chat with the suggested question of
 * the tab in its message field, through Jedomi's public module local_jedomi/api. The teacher can
 * change the question and sends it; nothing is sent from here.
 *
 * Jedomi is optional, so its module is loaded only when the button is used.
 *
 * @module     local_datacurso_heatmap/ask_jedomi
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import Selectors from './local/ask_jedomi/selectors';
import {getString} from 'core/str';
import Log from 'core/log';

/**
 * Load Jedomi's public module.
 *
 * @returns {Promise<?object>} The module, or null when it cannot be loaded.
 */
const loadJedomi = async() => {
    try {
        return await import('local_jedomi/api');
    } catch (error) {
        Log.debug('Heatmap: local_jedomi/api could not be loaded', error);
        return null;
    }
};

/**
 * Open Jedomi with the suggestion of a button, or say it could not be opened.
 *
 * @param {HTMLElement} button The button.
 */
const ask = async(button) => {
    const status = button.closest(Selectors.regions.card)?.querySelector(Selectors.regions.status);
    if (status) {
        status.textContent = '';
    }
    const api = await loadJedomi();
    const opened = api && api.isAvailable()
        ? await api.openWithSuggestion({prompt: button.dataset.prompt || '', source: 'local_datacurso_heatmap'})
        : false;
    if (!opened && status) {
        status.textContent = await getString('ai:askjedomi:unavailable', 'local_datacurso_heatmap');
    }
};

/**
 * Listen to the "Ask Jedomi" buttons and enable them: they are rendered disabled so that a click made
 * before this module listens is never lost silently.
 */
export const init = () => {
    document.addEventListener('click', (e) => {
        const button = e.target.closest(Selectors.actions.ask);
        if (!button) {
            return;
        }
        e.preventDefault();
        ask(button);
    });
    document.querySelectorAll(Selectors.actions.ask).forEach((button) => {
        button.disabled = false;
    });
};

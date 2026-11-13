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
 * Selectors of the "Ask Jedomi" card.
 *
 * @module     local_datacurso_heatmap/local/ask_jedomi/selectors
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
export default {
    actions: {
        ask: '[data-action="local_datacurso_heatmap/ask-jedomi"]',
    },
    regions: {
        card: '[data-region="ask-jedomi"]',
        status: '[data-region="ask-jedomi-status"]',
    },
};

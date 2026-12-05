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
 * Selectors of the follow-up message dialog.
 *
 * @module     local_datacurso_heatmap/local/intervention_modal/selectors
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
export default {
    regions: {
        report: '[data-region="datacurso-heatmap-report"]',
        island: '[data-region="dchm-data"]',
        status: '[data-region="intervene-status"]',
        form: '[data-region="intervene-form"]',
        selectAll: '[data-region="intervene-selectall"]',
        recipient: '[data-region="intervene-recipient"]',
        subject: '[data-region="intervene-subject"]',
        message: '[data-region="intervene-message"]',
    },
};

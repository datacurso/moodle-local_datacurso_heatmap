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
 * Selectors of the availability and consent scope settings (templates/setting_availability.mustache,
 * setting_consent_scope.mustache and setting_availability_summary.mustache).
 *
 * @module     local_datacurso_heatmap/local/availability_setting/selectors
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
export default {
    regions: {
        card: '[data-region="dchm-availability-card"]',
        picker: '[data-region="dchm-availability-picker"]',
        summary: '[data-region="dchm-availability-summary"]',
    },
    modeselect: '[data-region="dchm-availability-mode"] select',
    pickerselect: '[data-region="dchm-availability-picker"] select',
};

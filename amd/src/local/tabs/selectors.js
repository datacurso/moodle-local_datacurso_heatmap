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
 * Selectors of the report's view menu (templates/report.mustache) and of the parts it switches.
 *
 * @module     local_datacurso_heatmap/local/tabs/selectors
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
export default {
    regions: {
        root: '[data-region="datacurso-heatmap-report"]',
        tablist: '[data-region="tablist"]',
        tabselect: '[data-region="tabselect"]',
        filtersform: 'form[data-region="tab-filters-form"]',
        resetlink: '[data-region="reset-filters"]',
    },
    tab: '[role="tab"]',
    panel: name => `[data-tab-panel="${name}"]`,
    filterspanel: name => `[data-region="filters-panel-${name}"] details`,
};

<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\external;

use core_external\external_value;

/**
 * Parameters shared by the follow-up functions: the activity, the criterion and its period.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class intervention_parameters {
    /**
     * The course, activity, criterion and period of a follow-up.
     *
     * @return external_value[]
     */
    public static function criterion(): array {
        return [
            'courseid' => structures::courseid(),
            'cmid' => new external_value(PARAM_INT, 'Course module id of the activity'),
            'criterion' => new external_value(PARAM_ALPHA, 'Criterion the students match: notviewed'),
            'from' => new external_value(PARAM_ALPHANUMEXT, 'First day of the period, YYYY-MM-DD'),
            'to' => new external_value(PARAM_ALPHANUMEXT, 'Last day of the period, YYYY-MM-DD'),
        ];
    }
}

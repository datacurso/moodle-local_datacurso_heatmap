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

use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Parameter and return structures shared by the read-only report functions.
 *
 * The descriptions are written for an AI assistant that finds and reads these functions by
 * their words: they say what each figure means and its unit.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class structures {
    /**
     * A course id parameter.
     *
     * @return external_value
     */
    public static function courseid(): external_value {
        return new external_value(PARAM_INT, 'Course id (the courseid of the Heatmap report URL)');
    }

    /**
     * An optional date parameter.
     *
     * @param string $what What the date is.
     * @return external_value
     */
    public static function date(string $what): external_value {
        $description = $what . ', YYYY-MM-DD; empty for the report default';
        return new external_value(PARAM_ALPHANUMEXT, $description, VALUE_DEFAULT, '');
    }

    /**
     * An optional group parameter.
     *
     * @return external_value
     */
    public static function groupid(): external_value {
        $description = 'Id of the group the question is about, taken from the group list of the overview; never the id '
            . 'of another group. 0 only for the whole course (the report default, or the teacher\'s own group with '
            . 'separate groups); the answer says in meta.groupname which group its figures are about';
        return new external_value(PARAM_INT, $description, VALUE_DEFAULT, 0);
    }

    /**
     * An optional grade level parameter.
     *
     * @return external_value
     */
    public static function cohort(): external_value {
        $description = 'Grade level: all, high (high grades) or risk (students at risk)';
        return new external_value(PARAM_ALPHA, $description, VALUE_DEFAULT, 'all');
    }

    /**
     * An optional list size parameter.
     *
     * @return external_value
     */
    public static function limit(): external_value {
        return new external_value(PARAM_INT, 'Maximum number of rows, default 50, at most 200', VALUE_DEFAULT, 50);
    }

    /**
     * A nullable integer.
     *
     * @param string $description Description.
     * @return external_value
     */
    public static function nullable_int(string $description): external_value {
        return new external_value(PARAM_INT, $description, VALUE_REQUIRED, null, NULL_ALLOWED);
    }

    /**
     * A nullable float.
     *
     * @param string $description Description.
     * @return external_value
     */
    public static function nullable_float(string $description): external_value {
        return new external_value(PARAM_FLOAT, $description, VALUE_REQUIRED, null, NULL_ALLOWED);
    }

    /**
     * The meta part of every course answer.
     *
     * @return external_single_structure
     */
    public static function meta(): external_single_structure {
        return new external_single_structure([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'coursename' => new external_value(PARAM_TEXT, 'Course name'),
            'from' => new external_value(PARAM_TEXT, 'First day of the period the figures cover, YYYY-MM-DD'),
            'to' => new external_value(PARAM_TEXT, 'Last day of the period, YYYY-MM-DD'),
            'groupid' => new external_value(PARAM_INT, 'Group the figures cover; 0 is the whole course'),
            'groupname' => new external_value(PARAM_TEXT, 'Group name; empty for the whole course'),
            'cohort' => new external_value(PARAM_ALPHA, 'Grade level the figures cover: all, high or risk'),
            'population' => new external_value(PARAM_INT, 'Number of students the report counts (enrolled students that '
                . 'are tracked), NOT the students who took part; 0 when they are fewer than the minimum group size'),
            'activestudents' => self::nullable_int('Students with any activity in the period when the period has no '
                . 'activity at all (then 0: nobody took part); null in every other answer, where the activity is in the '
                . 'activestudents of heatmap_get_report_overview'),
            'suppressed' => new external_value(PARAM_BOOL, 'True when the students are fewer than the minimum group '
                . 'size, so no figure is given'),
            'minsize' => new external_value(PARAM_INT, 'Minimum group size of the site'),
            'pending' => new external_value(PARAM_BOOL, 'True when the data is still being prepared: ask again in a '
                . 'minute'),
            'truncated' => new external_value(PARAM_BOOL, 'True when a list was cut to the limit'),
            'nodata' => new external_value(PARAM_BOOL, 'True when the period has no student activity at all: nobody took '
                . 'part, so say so and never show 0 % or any other figure, and never give meta.population as participants'),
            'freshness' => new external_value(PARAM_TEXT, 'How old the data is'),
            'privacynote' => new external_value(PARAM_TEXT, 'Students left out by their privacy choice, as the '
                . 'teacher sees it; empty when none'),
            'message' => new external_value(PARAM_TEXT, 'Why figures are missing; empty when nothing is missing'),
            'notices' => new external_multiple_structure(new external_value(PARAM_ALPHANUMEXT, 'Notice code: pending, '
                . 'suppressed, nodata (no student activity in the period), noaccess (no group to see), consentexcluded, '
                . 'invaliddates, invalidgroup (the group asked for is not available: the figures are not its figures), '
                . 'rangeclamped (period cut to the longest allowed), logstorepartial, truncated, invalidmetric, '
                . 'invalidcomparerange, '
                . 'previouspending, allstudentsfindings (a grade level was asked for and some findings were computed '
                . 'over every student of the group or course, see each finding scope)')),
        ], 'Which course, period, group and grade level the answer is about, and why figures may be missing');
    }

    /**
     * The fields of one activity of the course map.
     *
     * @return array
     */
    public static function activity_fields(): array {
        return [
            'cmid' => new external_value(PARAM_INT, 'Course module id of the activity'),
            'name' => new external_value(PARAM_TEXT, 'Activity name'),
            'type' => new external_value(PARAM_ALPHANUMEXT, 'Activity type (page, quiz, assign, resource...)'),
            'section' => new external_value(PARAM_TEXT, 'Course section of the activity'),
            'visible' => new external_value(PARAM_BOOL, 'Whether the activity is visible to students'),
            'reachcount' => new external_value(PARAM_INT, 'Students reached: students who opened the activity'),
            'reachpct' => new external_value(PARAM_INT, 'Students reached, percent of the population'),
            'views' => new external_value(PARAM_INT, 'Number of views'),
            'avgtimeseconds' => self::nullable_int('Average active time per measured student, seconds; null when '
                . 'nobody was measured'),
            'scrollpct' => self::nullable_int('Median scroll depth, percent; null without scroll data'),
            'frustration' => self::nullable_float('Frustration events (repeated or dead clicks) per measured student; '
                . 'null when not recorded'),
        ];
    }

    /**
     * One finding.
     *
     * @return external_single_structure
     */
    public static function finding(): external_single_structure {
        return new external_single_structure([
            'type' => new external_value(PARAM_ALPHANUMEXT, 'Finding rule: coldactivity (few students reached it), '
                . 'sectiondrop, cohortgap (grade levels differ), shallowread (low scroll depth), highfrustration, '
                . 'materialskipped (submitted without opening the material before), trend'),
            'label' => new external_value(PARAM_TEXT, 'Short name of the rule'),
            'severity' => new external_value(PARAM_ALPHA, 'high, warn or info'),
            'cmid' => self::nullable_int('Course module id of the activity it is about; null for a section'),
            'activity' => new external_value(PARAM_TEXT, 'Activity name; empty for a section'),
            'sectionid' => self::nullable_int('Section id of a section finding; null otherwise'),
            'section' => new external_value(PARAM_TEXT, 'Section name of a section finding; empty otherwise'),
            'cohort' => new external_value(PARAM_ALPHA, 'Grade level it is about (high or risk); empty for all'),
            'scope' => new external_value(PARAM_ALPHA, 'Whom it was computed over: allstudents (every student of the '
                . 'group or course, even when a grade level was asked for) or gradelevel (only the grade level in cohort)'),
            'metric' => new external_value(PARAM_ALPHA, 'Measured figure: alcance (reach percent), tiempo (seconds), '
                . 'scroll (percent), frustracion (events per student), material (percent)'),
            'value' => new external_value(PARAM_FLOAT, 'Measured value'),
            'baseline' => new external_value(PARAM_FLOAT, 'Reference value it is compared with'),
            'causes' => new external_multiple_structure(new external_value(PARAM_TEXT, 'Possible cause, never a verdict')),
        ]);
    }

    /**
     * A list of findings.
     *
     * @param string $description Description.
     * @return external_multiple_structure
     */
    public static function findings(string $description): external_multiple_structure {
        return new external_multiple_structure(self::finding(), $description);
    }
}

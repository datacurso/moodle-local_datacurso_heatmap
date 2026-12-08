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

namespace local_datacurso_heatmap\local;

/**
 * Shared fixtures for the weekly digest tests.
 *
 * Findings are seeded as a persisted `findings:last7` snapshot row (the exact row
 * {@see snapshot_builder} writes in cron), so the digest reads them without computing anything.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait digest_fixtures {
    /**
     * Reset every per-request static the digest path reads.
     *
     * @return void
     */
    protected function reset_digest_statics(): void {
        snapshot::reset_request_state();
        course_revision::reset_cache();
        availability::reset_cache();
        population::reset_cache();
        report::reset_request_cache();
        digest::reset_cache();
    }

    /**
     * Create a course the teacher "recently viewed" (an active crev row).
     *
     * The course has one enrolled student and a minimum group size of one: a stored snapshot is
     * never served for a course under the minimum group size today.
     *
     * @param array $record Extra course fields.
     * @return \stdClass The course record.
     */
    protected function create_active_course(array $record = []): \stdClass {
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course($record);
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        population::reset_cache();
        course_revision::touch_viewed((int) $course->id);
        course_revision::reset_cache();
        return get_course($course->id);
    }

    /**
     * Create a user and enrol them in each course with a role.
     *
     * @param \stdClass[] $courses Courses.
     * @param string $role Role shortname.
     * @param array $record Extra user fields.
     * @return \stdClass The user record.
     */
    protected function create_enrolled(array $courses, string $role = 'editingteacher', array $record = []): \stdClass {
        $user = $this->getDataGenerator()->create_user($record);
        foreach ($courses as $course) {
            $this->getDataGenerator()->enrol_user($user->id, $course->id, $role);
        }
        return $user;
    }

    /**
     * Build one finding struct, same shape as {@see findings::build()}.
     *
     * @param string $type Rule id.
     * @param string $severity One of 'info', 'warn', 'high'.
     * @param ?int $cmid Course module id.
     * @param float $value Measured value.
     * @param float $baseline Compared value.
     * @param ?int $sectionid Section id for section-level findings.
     * @return array
     */
    protected function finding(
        string $type,
        string $severity,
        ?int $cmid,
        float $value = 40.0,
        float $baseline = 10.0,
        ?int $sectionid = null
    ): array {
        return [
            'type' => $type, 'ruleversion' => findings::RULE_VERSION, 'cmid' => $cmid, 'cohort' => null,
            'metric' => 'alcance', 'value' => $value, 'baseline' => $baseline, 'severity' => $severity,
            'suggestedcauses' => [], 'text' => 'STORED-TEXT-NEVER-REUSED', 'sectionid' => $sectionid,
        ];
    }

    /**
     * Persist a fresh `findings:last7` snapshot row for a course, in the current session's
     * timezone and language (the cron session in production).
     *
     * @param \stdClass $course Course record.
     * @param array $findings Finding structs.
     * @return void
     */
    protected function seed_findings(\stdClass $course, array $findings): void {
        $course = get_course($course->id);
        course_revision::reset_cache();
        $timezone = \core_date::get_user_timezone_object();
        $window = viewkey::window($course, 'last7', $timezone);
        $crev = course_revision::get((int) $course->id);
        snapshot::persist(
            (int) $course->id,
            0,
            'findings:last7',
            snapshot::variant('findings', $timezone),
            $window['start'],
            $window['end'],
            (int) $crev->datarev,
            (int) $course->cacherev,
            snapshot::settings_hash(),
            $findings
        );
    }

    /**
     * Make a minimal `es` language pack visible to the string manager, so that
     * force_current_language('es') is honoured and the plugin's own lang/es strings load.
     *
     * @return void
     */
    protected function install_es_langpack(): void {
        global $CFG;
        $dir = $CFG->langotherroot . '/es';
        make_writable_directory($dir);
        file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Español';\n"
            . "\$string['thislanguageint'] = 'Spanish';\n\$string['parentlanguage'] = '';\n");
        get_string_manager()->reset_caches(true);
    }

    /**
     * Whether the weeklydigest message provider is registered on this site (after the bump).
     *
     * @return bool
     */
    protected function provider_registered(): bool {
        global $DB;
        return $DB->record_exists('message_providers', ['component' => 'local_datacurso_heatmap', 'name' => 'weeklydigest']);
    }

    /**
     * Skip a message-sending test while the provider is not installed yet (pre-bump site).
     *
     * @return void
     */
    protected function require_provider(): void {
        if (!$this->provider_registered()) {
            $this->markTestSkipped('provider pending bump');
        }
    }
}

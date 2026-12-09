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

namespace local_datacurso_heatmap\output;

/**
 * Template context for the data-health panel: raw/daily/hourly counts, aggregation lag,
 * backfill progress, logstore state, last purge and a retention recommendation.
 *
 * Takes an already-built {@see \local_datacurso_heatmap\local\health::summary()} array rather than
 * calling it itself, so nothing in this class ever touches the database -- the caller (either the
 * standalone `health.php` redirect target's admin page or
 * {@see \local_datacurso_heatmap\admin\setting_health}) decides when that happens.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class health_panel implements \renderable, \templatable {
    /** @var array Pre-built summary, see {@see \local_datacurso_heatmap\local\health::summary()}. */
    private array $summary;

    /**
     * Constructor.
     *
     * @param array $summary Return value of {@see \local_datacurso_heatmap\local\health::summary()}.
     */
    public function __construct(array $summary) {
        $this->summary = $summary;
    }

    /**
     * Build the template context for `local_datacurso_heatmap/health_panel`.
     *
     * @param \renderer_base $output Renderer requesting this export (unused, kept for the
     *   {@see \templatable} contract).
     * @return array Template context.
     */
    public function export_for_template(\renderer_base $output): array {
        $summary = $this->summary;

        $warningstrings = [
            'stalelag' => get_string('health:warning:stalelag', 'local_datacurso_heatmap'),
            'nologstore' => get_string('health:warning:nologstore', 'local_datacurso_heatmap'),
        ];
        $warnings = [];
        foreach ($summary['warnings'] as $code) {
            $warnings[] = ['message' => $warningstrings[$code] ?? $code];
        }

        $notices = [];
        if ($summary['backfillinprogress']) {
            $notices[] = ['message' => get_string(
                'health:notice:backfillinprogress',
                'local_datacurso_heatmap',
                $summary['backfillpercent']
            )];
        }
        if ($summary['retentionrecommendation'] !== null) {
            $notices[] = ['message' => get_string(
                'health:notice:lowerretention',
                'local_datacurso_heatmap',
                $summary['retentionrecommendation']
            )];
        }
        // The aggregation task is running fine, there is simply nothing
        // new to merge -- an informational notice, never the severe `stalelag` warning above
        // (which now means the task itself is not executing on schedule).
        if (!empty($summary['rawtsnonewevents'])) {
            $notices[] = ['message' => get_string(
                'health:notice:nonewevents',
                'local_datacurso_heatmap',
                userdate($summary['rawtsnonewevents'])
            )];
        }

        $failures = $this->failures($summary['failedcourses'] ?? []);

        return [
            'available' => true,
            'hasfailures' => $failures !== [],
            'failurealert' => get_string('health:failures:alert', 'local_datacurso_heatmap', count($failures)),
            'failureheading' => get_string('health:failures:heading', 'local_datacurso_heatmap'),
            'failurenote' => get_string('health:failures:note', 'local_datacurso_heatmap'),
            'failurecolcourse' => get_string('health:failures:column:course', 'local_datacurso_heatmap'),
            'failurecolcalc' => get_string('health:failures:column:calc', 'local_datacurso_heatmap'),
            'failurecolcount' => get_string('health:failures:column:count', 'local_datacurso_heatmap'),
            'failurecollast' => get_string('health:failures:column:last', 'local_datacurso_heatmap'),
            'failures' => $failures,
            'warnings' => $warnings,
            'notices' => $notices,
            'metriclabel' => get_string('health:column:metric', 'local_datacurso_heatmap'),
            'valuelabel' => get_string('health:column:value', 'local_datacurso_heatmap'),
            'rows' => $this->rows($summary),
        ];
    }

    /**
     * Rows of the failed-courses table: name, report link, calculation, consecutive failures, last failure.
     *
     * A course deleted since the failure is shown by its id and without a link. The exception
     * message is never part of the data.
     *
     * @param array $failed Entries of {@see \local_datacurso_heatmap\local\course_failures::list()}.
     * @return array List of rows for the template.
     */
    private function failures(array $failed): array {
        global $DB;
        $names = [];
        if ($failed) {
            $names = $DB->get_records_list('course', 'id', array_column($failed, 'courseid'), '', 'id, fullname');
        }
        $rows = [];
        foreach ($failed as $entry) {
            $courseid = (int) $entry['courseid'];
            $exists = isset($names[$courseid]);
            $rows[] = [
                'coursename' => $exists ? format_string(
                    $names[$courseid]->fullname,
                    true,
                    ['context' => \context_course::instance($courseid), 'escape' => false]
                ) : (string) $courseid,
                'url' => $exists
                    ? (new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $courseid]))->out(false)
                    : '',
                'calc' => get_string('health:failures:calc:' . $entry['calc'], 'local_datacurso_heatmap'),
                'count' => (int) $entry['count'],
                'lastfailed' => userdate((int) $entry['lastfailed']),
            ];
        }
        return $rows;
    }

    /**
     * Build the metric/value row list, in the same order the previous `health.php` table used.
     *
     * @param array $summary Summary array (guaranteed 'available' by the caller).
     * @return array List of ['label' => string, 'value' => string] rows.
     */
    private function rows(array $summary): array {
        $never = get_string('health:value:never', 'local_datacurso_heatmap');

        return [
            ['label' => get_string('health:label:rawrows', 'local_datacurso_heatmap'), 'value' => $summary['rawrows']],
            ['label' => get_string('health:label:dailyrows', 'local_datacurso_heatmap'), 'value' => $summary['dailyrows']],
            ['label' => get_string('health:label:hourlyrows', 'local_datacurso_heatmap'), 'value' => $summary['hourlyrows']],
            ['label' => get_string('health:label:lastrun', 'local_datacurso_heatmap'),
                'value' => $summary['lastrun'] ? userdate($summary['lastrun']) : $never],
            ['label' => get_string('health:label:lastrunduration', 'local_datacurso_heatmap'),
                'value' => $summary['lastrunduration'] . 's'],
            ['label' => get_string('health:label:rawlag', 'local_datacurso_heatmap'),
                'value' => $this->format_lag($summary['rawlag'])],
            ['label' => get_string('health:label:loglag', 'local_datacurso_heatmap'),
                'value' => $this->format_lag($summary['loglag'])],
            ['label' => get_string('health:label:backfillpercent', 'local_datacurso_heatmap'),
                'value' => $summary['backfillpercent'] . '%'],
            ['label' => get_string('health:label:logstoreenabled', 'local_datacurso_heatmap'),
                'value' => $summary['logstoreenabled'] ? get_string('yes') : get_string('no')],
            ['label' => get_string('health:label:loglifetimedays', 'local_datacurso_heatmap'),
                'value' => $summary['loglifetimedays']],
            ['label' => get_string('health:label:lastpurge', 'local_datacurso_heatmap'),
                'value' => $summary['lastpurge'] ? userdate($summary['lastpurge']) : $never],
            ['label' => get_string('health:label:lastpurgerows', 'local_datacurso_heatmap'),
                'value' => $summary['lastpurgerows']],
            ['label' => get_string('health:label:retentiondays', 'local_datacurso_heatmap'),
                'value' => $summary['retentiondays']],
            ['label' => get_string('health:label:aggretentiondays', 'local_datacurso_heatmap'),
                'value' => $summary['aggretentiondays']],
        ];
    }

    /**
     * Render a lag value in seconds as a short human string, or a placeholder if unknown.
     *
     * @param int|null $seconds Lag in seconds, or null if never recorded.
     * @return string Localized duration, or an em-dash-equivalent placeholder.
     */
    private function format_lag(?int $seconds): string {
        if ($seconds === null) {
            return get_string('health:value:never', 'local_datacurso_heatmap');
        }
        return format_time($seconds);
    }
}

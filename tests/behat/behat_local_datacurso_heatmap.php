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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

use Behat\Gherkin\Node\TableNode;
use Behat\Mink\Exception\ExpectationException;
use Moodle\BehatExtension\Exception\SkippedException;

/**
 * Behat steps and page resolvers for local_datacurso_heatmap.
 *
 * @package local_datacurso_heatmap
 * @category test
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_datacurso_heatmap extends behat_base {
    /**
     * Pages without an instance, for "I am on the "local_datacurso_heatmap > X" page".
     *
     * Recognised page names: "Institutional view", "Settings".
     *
     * @param string $page Page name.
     * @return moodle_url
     * @throws Exception For an unknown page name.
     */
    protected function resolve_page_url(string $page): moodle_url {
        switch (strtolower($page)) {
            case 'institutional view':
                return new moodle_url('/local/datacurso_heatmap/institutional.php');
            case 'settings':
                return new moodle_url('/admin/settings.php', ['section' => 'local_datacurso_heatmap']);
            default:
                throw new Exception('Unrecognised local_datacurso_heatmap page "' . $page . '."');
        }
    }

    /**
     * Pages of one instance, for "I am on the "C1" "local_datacurso_heatmap > X" page".
     *
     * Recognised page names: "Report", "Report with a 60-day hourly range" and "Forged download"
     * (identifier: course shortname or full name; the second opens the report from a link asking the
     * hourly activity for the last 60 days, the third is a map download link carrying a session key
     * that is not the user's, as a link from another site would) and "Institutional view"
     * (identifier: category idnumber).
     *
     * @param string $type Page type.
     * @param string $identifier Instance identifier.
     * @return moodle_url
     * @throws Exception For an unknown page type.
     */
    protected function resolve_page_instance_url(string $type, string $identifier): moodle_url {
        switch (strtolower($type)) {
            case 'report':
                return new moodle_url('/local/datacurso_heatmap/view.php', [
                    'courseid' => $this->get_course_id($identifier),
                ]);
            case 'report with a 60-day hourly range':
                // The date pickers stop at each tab's maximum span; a longer range only comes from a
                // link, such as an old bookmark.
                $today = new DateTimeImmutable('today', core_date::get_server_timezone_object());
                return new moodle_url('/local/datacurso_heatmap/view.php', [
                    'courseid' => $this->get_course_id($identifier),
                    'calfrom' => $today->modify('-59 days')->format('Y-m-d'),
                    'calto' => $today->format('Y-m-d'),
                ]);
            case 'forged download':
                return new moodle_url('/local/datacurso_heatmap/export.php', [
                    'courseid' => $this->get_course_id($identifier),
                    'tab' => 'map',
                    'format' => 'xlsx',
                    'sesskey' => 'forged',
                ]);
            case 'institutional view':
                global $DB;
                return new moodle_url('/local/datacurso_heatmap/institutional.php', [
                    'categoryid' => $DB->get_field('course_categories', 'id', ['idnumber' => $identifier], MUST_EXIST),
                ]);
            default:
                throw new Exception('Unrecognised local_datacurso_heatmap page type "' . $type . '."');
        }
    }

    /**
     * Open a page of this plugin and check that Moodle refuses it with its error page.
     *
     * The error page is left right after the check: Behat fails every step that ends on a Moodle
     * error page, and here that page is the expected result.
     *
     * @Then /^opening the "([^"]+)" "local_datacurso_heatmap > ([^"]+)" page should be refused with "([^"]+)"$/
     * @param string $identifier Instance identifier, as for "I am on the ... page".
     * @param string $type Page type, as for "I am on the ... page".
     * @param string $message Text the error page must show.
     * @throws ExpectationException When the page is not refused with that message.
     */
    public function opening_the_page_should_be_refused_with(string $identifier, string $type, string $message): void {
        $url = $this->resolve_page_instance_url($type, $identifier);
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $error = $this->getSession()->getPage()->find('xpath', "//div[@data-rel='fatalerror']");
        $text = $error ? $error->getText() : '';
        $this->getSession()->visit($this->locate_path('/'));
        if (!$error) {
            throw new ExpectationException('The page was not refused with a Moodle error page.', $this->getSession());
        }
        if (strpos($text, $message) === false) {
            throw new ExpectationException("The error page does not say \"$message\": $text", $this->getSession());
        }
    }

    /**
     * Clear the plugin's per-process memos before each scenario.
     *
     * Scheduled and adhoc tasks run inside the Behat process, which keeps static memos (whether
     * snapshots are enabled, course populations and revisions keyed by course id) from one scenario
     * to the next, while each scenario resets the site and reuses the same ids.
     *
     * @BeforeScenario @local_datacurso_heatmap
     */
    public function reset_heatmap_memos(): void {
        \local_datacurso_heatmap\local\snapshot::reset_request_state();
        \local_datacurso_heatmap\local\availability::reset_cache();
        \local_datacurso_heatmap\local\consent::reset_cache();
        \local_datacurso_heatmap\local\population::reset_cache();
        \local_datacurso_heatmap\local\digest::reset_cache();
        \local_datacurso_heatmap\local\course_revision::reset_cache();
        \local_datacurso_heatmap\local\report::reset_request_cache();
    }

    /**
     * Check that the activity tracker module was started on the current page.
     *
     * @Then /^the heatmap tracker should be active$/
     * @throws ExpectationException
     */
    public function the_heatmap_tracker_should_be_active(): void {
        if (!$this->tracker_loaded()) {
            throw new ExpectationException('The heatmap tracker was not loaded on this page.', $this->getSession());
        }
    }

    /**
     * Check that the activity tracker module was not started on the current page.
     *
     * @Then /^the heatmap tracker should not be active$/
     * @throws ExpectationException
     */
    public function the_heatmap_tracker_should_not_be_active(): void {
        if ($this->tracker_loaded()) {
            throw new ExpectationException('The heatmap tracker was loaded on this page.', $this->getSession());
        }
    }

    /**
     * Whether RequireJS has loaded the tracker module once the page's JavaScript settled.
     *
     * @return bool
     */
    protected function tracker_loaded(): bool {
        $this->require_javascript();
        $this->wait_for_pending_js();
        return (bool) $this->evaluate_script(
            "return typeof require === 'function' && require.defined('local_datacurso_heatmap/tracker');"
        );
    }

    /**
     * Record daily heatmap activity directly, as the aggregation would have merged it.
     *
     * Columns: user (username), course (shortname), activity (idnumber, empty for the course page),
     * and optionally daysago, views, seconds, maxscroll, rageclicks and deadclicks.
     *
     * @Given /^the following heatmap daily activity exists:$/
     * @param TableNode $table Rows to record.
     */
    public function the_following_heatmap_daily_activity_exists(TableNode $table): void {
        global $DB;
        $today = intdiv(time(), DAYSECS) * DAYSECS;
        $courseids = [];
        foreach ($table->getHash() as $row) {
            $courseid = $this->get_course_id($row['course']);
            $courseids[$courseid] = $courseid;
            $cmid = empty($row['activity']) ? 0
                : (int) $DB->get_field(
                    'course_modules',
                    'id',
                    ['idnumber' => $row['activity'], 'course' => $courseid],
                    MUST_EXIST
                );
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $courseid,
                'cmid' => $cmid,
                'userid' => (int) $DB->get_field('user', 'id', ['username' => $row['user']], MUST_EXIST),
                'day' => $today - ((int) ($row['daysago'] ?? 0)) * DAYSECS,
                'clicks' => 0,
                'seconds' => (float) ($row['seconds'] ?? 0),
                'maxscroll' => (int) ($row['maxscroll'] ?? 0),
                'views' => (int) ($row['views'] ?? 1),
                'rageclicks' => (int) ($row['rageclicks'] ?? 0),
                'deadclicks' => (int) ($row['deadclicks'] ?? 0),
                'timemodified' => time(),
            ]);
        }
        // Prepared views of these courses are out of date now.
        \local_datacurso_heatmap\local\course_revision::bump(array_values($courseids));
    }

    /**
     * Move every activity already recorded in a course, by the tracker or the standard log, five
     * minutes and a little into the past, so the next aggregation run takes it. The follow-up
     * messages of the course move with it.
     *
     * @Given /^the recorded heatmap activity in "(?P<course_string>[^"]+)" is older than five minutes$/
     * @param string $course Course shortname.
     */
    public function the_recorded_heatmap_activity_is_older_than_five_minutes(string $course): void {
        global $DB;
        $courseid = $this->get_course_id($course);
        $shift = 6 * MINSECS;
        $DB->execute(
            'UPDATE {logstore_standard_log} SET timecreated = timecreated - :shift WHERE courseid = :courseid',
            ['shift' => $shift, 'courseid' => $courseid]
        );
        $DB->execute(
            'UPDATE {local_datacurso_heatmap_logs}
                SET timecreated = timecreated - :shift1, timemodified = timemodified - :shift2
              WHERE courseid = :courseid',
            ['shift1' => $shift, 'shift2' => $shift, 'courseid' => $courseid]
        );
        // Follow-up messages move with it, so a return stays after the message it answers.
        $DB->execute(
            'UPDATE {local_datacurso_heatmap_interventions} SET timecreated = timecreated - :shift WHERE courseid = :courseid',
            ['shift' => $shift, 'courseid' => $courseid]
        );
    }

    /**
     * Record that the aggregation task last ran some minutes ago.
     *
     * @Given /^the heatmap aggregation task last ran "(?P<minutes_number>\d+)" minutes ago$/
     * @param int $minutes Minutes since the last run.
     */
    public function the_heatmap_aggregation_task_last_ran_minutes_ago(int $minutes): void {
        global $DB;
        $when = time() - $minutes * MINSECS;
        \local_datacurso_heatmap\local\state::set('lastrun', $when);
        $DB->set_field(
            'task_scheduled',
            'lastruntime',
            $when,
            ['classname' => '\\local_datacurso_heatmap\\task\\aggregate_task']
        );
    }

    /**
     * Run one aggregation cycle now, as the cron run queued by "Refresh now" would.
     *
     * @Given /^the heatmap aggregation runs$/
     */
    public function the_heatmap_aggregation_runs(): void {
        // A run in the same second as the page would keep the same data token.
        \local_datacurso_heatmap\local\state::set('lastrun', time() - MINSECS);
        \local_datacurso_heatmap\local\aggregator::run(time() + 30);
    }

    /**
     * Skip a scenario whose expected behaviour is a documented gap of the current release.
     *
     * @Given /^the heatmap case "(?P<case_string>[^"]+)" is still pending: (?P<reason_string>.+)$/
     * @param string $case Case id.
     * @param string $reason What is still missing.
     * @throws SkippedException Always.
     */
    public function the_heatmap_case_is_still_pending(string $case, string $reason): void {
        throw new SkippedException("Pending in 1.0.2 ($case): $reason");
    }

    /**
     * Turn the consent gate on with one tool_policy policy, as an administrator would on the
     * Privacy tab, deleting data on withdrawal.
     *
     * @Given /^heatmap consent "(?P<mode_string>required|objection)" is enabled with the policy "(?P<policy_string>[^"]+)"$/
     * @param string $mode Consent mode.
     * @param string $policy Policy name.
     */
    public function heatmap_consent_is_enabled_with_the_policy(string $mode, string $policy): void {
        set_config('sitepolicyhandler', 'tool_policy');
        set_config('consentenabled', 1, 'local_datacurso_heatmap');
        set_config('consentmode', $mode, 'local_datacurso_heatmap');
        set_config('consentpolicyid', $this->policy_id($policy), 'local_datacurso_heatmap');
        set_config('consentdeleteonwithdrawal', 1, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\consent::reset_cache();
    }

    /**
     * Limit the consent gate to one course, as the Privacy tab's scope card would.
     *
     * @Given /^heatmap consent is required only in the course "(?P<course_string>[^"]+)"$/
     * @param string $course Course shortname.
     */
    public function heatmap_consent_is_required_only_in_the_course(string $course): void {
        set_config('consentscope', 'selected', 'local_datacurso_heatmap');
        set_config('consentcourseids', (string) $this->get_course_id($course), 'local_datacurso_heatmap');
        set_config('consentcategoryids', '', 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\consent::reset_cache();
    }

    /**
     * Record a student's answer to the current version of a policy, through tool_policy.
     *
     * @Given /^the user "(?P<user>[^"]+)" has (?P<answer>accepted|declined) the policy "(?P<policy>[^"]+)"$/
     * @param string $username Username.
     * @param string $answer "accepted" or "declined".
     * @param string $policy Policy name.
     */
    public function the_user_has_answered_the_policy(string $username, string $answer, string $policy): void {
        $this->answer_policy($username, $answer === 'accepted', $policy);
    }

    /**
     * A student withdraws the acceptance of a policy, as from "Policies and agreements".
     *
     * @Given /^the user "(?P<username_string>[^"]+)" withdraws the acceptance of the policy "(?P<policy_string>[^"]+)"$/
     * @param string $username Username.
     * @param string $policy Policy name.
     */
    public function the_user_withdraws_the_acceptance_of_the_policy(string $username, string $policy): void {
        $this->answer_policy($username, false, $policy);
    }

    /**
     * Accept or decline the current version of a policy for a user, acting as the administrator.
     *
     * @param string $username Username.
     * @param bool $accept True to accept, false to decline.
     * @param string $policy Policy name.
     */
    protected function answer_policy(string $username, bool $accept, string $policy): void {
        global $DB, $USER;
        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $versionid = (int) $DB->get_field('tool_policy', 'currentversionid', ['id' => $this->policy_id($policy)], MUST_EXIST);
        $previous = $USER;
        \core\session\manager::set_user(get_admin());
        if ($accept) {
            \tool_policy\api::accept_policies($versionid, $userid);
        } else {
            \tool_policy\api::decline_policies($versionid, $userid);
        }
        \core\session\manager::set_user($previous);
        \local_datacurso_heatmap\local\consent::reset_cache();
    }

    /**
     * Id of a tool_policy policy by the name of its current version.
     *
     * @param string $name Policy name.
     * @return int Policy id.
     */
    protected function policy_id(string $name): int {
        global $DB;
        $sql = 'SELECT p.id
                  FROM {tool_policy} p
                  JOIN {tool_policy_versions} v ON v.id = p.currentversionid
                 WHERE v.name = :name';
        return (int) $DB->get_field_sql($sql, ['name' => $name], MUST_EXIST);
    }

    /**
     * Save the availability rule "show only in this course" with its category hidden, as the
     * Availability tab would.
     *
     * @Given /^the heatmap is only available in the course "(?P<course>[^"]+)" while the category "(?P<category>[^"]+)" is hidden$/
     * @param string $course Course shortname.
     * @param string $category Category idnumber.
     */
    public function the_heatmap_is_only_available_in_the_course_while_the_category_is_hidden(
        string $course,
        string $category
    ): void {
        global $DB;
        set_config('coursemode', 'only', 'local_datacurso_heatmap');
        set_config('courseids', (string) $this->get_course_id($course), 'local_datacurso_heatmap');
        set_config('categorymode', 'hide', 'local_datacurso_heatmap');
        $categoryid = (int) $DB->get_field('course_categories', 'id', ['idnumber' => $category], MUST_EXIST);
        set_config('categoryids', (string) $categoryid, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();
    }

    /**
     * Offer the Jedomi chat on the site: Jedomi enabled in the Datacurso AI provider. The scenario is
     * skipped when Jedomi with its public API (or the provider) is not installed.
     *
     * @Given /^the Jedomi chat is available$/
     * @throws SkippedException Without Jedomi's public API.
     */
    public function the_jedomi_chat_is_available(): void {
        if (!$this->jedomi_installed()) {
            throw new SkippedException('local_jedomi with its public API and aiprovider_datacurso are needed.');
        }
        \aiprovider_datacurso\local\plugin_settings::set_enabled('local_jedomi', true);
    }

    /**
     * Make sure the Jedomi chat is not offered: Jedomi disabled in the Datacurso AI provider, when it
     * is installed at all.
     *
     * @Given /^the Jedomi chat is not available$/
     */
    public function the_jedomi_chat_is_not_available(): void {
        if ($this->jedomi_installed()) {
            \aiprovider_datacurso\local\plugin_settings::set_enabled('local_jedomi', false);
        }
    }

    /**
     * Check that the message field of the Jedomi panel includes a text, waiting for the panel.
     *
     * @Then /^the Jedomi message field should include "(?P<text_string>(?:[^"]|\\")*)"$/
     * @param string $text Text expected inside the field.
     * @throws ExpectationException When the field does not get the text.
     */
    public function the_jedomi_message_field_should_include(string $text): void {
        $exception = new ExpectationException("The Jedomi message field does not include \"$text\"", $this->getSession());
        $this->spin(
            function () use ($text): bool {
                $field = $this->getSession()->getPage()->find('css', '#jedomi-input');
                return $field !== null && str_contains((string) $field->getValue(), $text);
            },
            [],
            behat_base::get_extended_timeout(),
            $exception
        );
    }

    /**
     * Whether Jedomi with its public API and the Datacurso AI provider are installed.
     *
     * @return bool
     */
    protected function jedomi_installed(): bool {
        return class_exists(\local_jedomi\public_api::class)
            && class_exists(\aiprovider_datacurso\local\plugin_settings::class);
    }
}

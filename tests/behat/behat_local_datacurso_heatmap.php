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

use Behat\Mink\Exception\ExpectationException;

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
     * Recognised page names: "Institutional view".
     *
     * @param string $page Page name.
     * @return moodle_url
     * @throws Exception For an unknown page name.
     */
    protected function resolve_page_url(string $page): moodle_url {
        switch (strtolower($page)) {
            case 'institutional view':
                return new moodle_url('/local/datacurso_heatmap/institutional.php');
            default:
                throw new Exception('Unrecognised local_datacurso_heatmap page "' . $page . '."');
        }
    }

    /**
     * Pages of one instance, for "I am on the "C1" "local_datacurso_heatmap > X" page".
     *
     * Recognised page names: "Report" (identifier: course shortname or full name).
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
            default:
                throw new Exception('Unrecognised local_datacurso_heatmap page type "' . $type . '."');
        }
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
}

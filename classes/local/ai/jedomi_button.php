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

namespace local_datacurso_heatmap\local\ai;

/**
 * The "Ask Jedomi" button of the course report: it opens the Jedomi chat with a suggested question
 * the teacher can change before sending it.
 *
 * Jedomi is optional and the plugin does not depend on it. The button is offered only when the user
 * can see the report and Jedomi's public API exists and says the chat is available to the user on
 * the page.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class jedomi_button {
    /** @var string Capability to see the course report. */
    private const CAPABILITY = 'local/datacurso_heatmap:viewreport';

    /**
     * Whether a user gets the button in a course report.
     *
     * @param int $userid User.
     * @param \context $context Context of the course report.
     * @return bool
     */
    public static function is_offered(int $userid, \context $context): bool {
        if (!has_capability(self::CAPABILITY, $context, $userid)) {
            return false;
        }
        return self::jedomi_available($userid, $context);
    }

    /**
     * The context templates/askjedomi.mustache reads for a tab: its name (so no element id repeats) and
     * its suggestion.
     *
     * @param string $tabname Tab of the report: summary, map, calendar, compare or findings.
     * @param string $filters Filters of the tab as shown under them (period, level, group).
     * @return array{tabname: string, askjedomi: array{prompt: string}}
     */
    public static function for_tab(string $tabname, string $filters): array {
        return ['tabname' => $tabname, 'askjedomi' => ['prompt' => self::prompt($tabname, $filters)]];
    }

    /**
     * The suggestion of one tab: the administrator's prompt (or the default one), then the tab and
     * the filters the teacher has on screen.
     *
     * @param string $tabname Tab of the report: summary, map, calendar, compare or findings.
     * @param string $filters Filters of the tab as shown under them (period, level, group).
     * @return string
     */
    public static function prompt(string $tabname, string $filters): string {
        $context = get_string('ai:promptcontext', 'local_datacurso_heatmap', (object) [
            'tab' => get_string('tab:' . $tabname, 'local_datacurso_heatmap'),
            'filters' => $filters,
        ]);
        return self::suggested_prompt() . "\n\n" . trim($context);
    }

    /**
     * The prompt the report suggests in the AI assistant: the administrator's text, or the default
     * text in the user's language when the setting is empty.
     *
     * @return string
     */
    public static function suggested_prompt(): string {
        $stored = trim((string) get_config('local_datacurso_heatmap', 'aiprompt'));
        if ($stored !== '') {
            return $stored;
        }
        return get_string('setting:aiprompt_default', 'local_datacurso_heatmap');
    }

    /**
     * Whether Jedomi is installed with its public API and offers its chat to the user in the context.
     *
     * @param int $userid User.
     * @param \context $context Context of the page.
     * @return bool
     */
    private static function jedomi_available(int $userid, \context $context): bool {
        if (!class_exists(\local_jedomi\public_api::class) || !method_exists(\local_jedomi\public_api::class, 'chat_available')) {
            return false;
        }
        return \local_jedomi\public_api::chat_available($userid, $context);
    }
}

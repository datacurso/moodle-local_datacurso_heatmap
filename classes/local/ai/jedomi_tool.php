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
 * One Heatmap tool in Jedomi's tool contract (`\local_jedomi\agent\tool\agent_tool`).
 *
 * A thin adapter over {@see tool_catalog}: the definition, the availability and the run all come
 * from there. Only {@see jedomi_hook} creates it, and only when Jedomi's contract exists, so this
 * class is never loaded on a site without Jedomi.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class jedomi_tool implements \local_jedomi\agent\tool\agent_tool {
    /** @var string Tool name. */
    private string $name;

    /**
     * Create the tool.
     *
     * @param string $name Tool name from {@see tool_catalog::tools()}.
     */
    public function __construct(string $name) {
        $this->name = $name;
    }

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return $this->name;
    }

    /**
     * OpenAI function-calling definition.
     *
     * @return array
     */
    public function get_definition(): array {
        return tool_catalog::definition($this->name);
    }

    /**
     * Whether Jedomi should offer the tool to a user on a page.
     *
     * @param int $userid User id.
     * @param \context $context Context the assistant is used in.
     * @return bool
     */
    public function is_available(int $userid, \context $context): bool {
        return tool_catalog::is_available($this->name, $userid, $context);
    }

    /**
     * Whether the tool only reads, so Jedomi runs it without asking the user for confirmation.
     *
     * @return bool
     */
    public function is_read_only(): bool {
        return tool_catalog::is_read_only($this->name);
    }

    /**
     * Run the tool as the current user.
     *
     * @param \stdClass $params Arguments decoded from the assistant's tool call.
     * @return string The answer as JSON, or {"error": message} when it was refused or failed.
     */
    public function execute(\stdClass $params): string {
        try {
            $answer = tool_catalog::run($this->name, (array) $params);
        } catch (\moodle_exception $exception) {
            return json_encode(['error' => $exception->getMessage()]);
        } catch (\Throwable $exception) {
            // An unexpected failure must not abort the assistant's run, and its details stay in the
            // developer debugging output: the assistant only learns that the tool failed.
            debugging(
                'Heatmap tool ' . $this->name . ' failed: ' . $exception->getMessage(),
                DEBUG_DEVELOPER,
                $exception->getTrace()
            );
            return json_encode(['error' => get_string('ai:toolfailed', 'local_datacurso_heatmap')]);
        }
        return json_encode($answer);
    }
}

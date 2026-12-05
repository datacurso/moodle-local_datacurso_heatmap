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

namespace local_datacurso_heatmap\admin;

/**
 * The "Option: what it does" list appended to a setting's description, so a plain select keeps
 * the explanation each option used to carry.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class option_help {
    /**
     * The description followed by one line per option that has help.
     *
     * @param string $description The setting's own description (markdown, as core expects).
     * @param array $choices Value => label. Shape: array<string, string>.
     * @param array $help Value => one-line help. Shape: array<string, string>.
     * @return string Description for format_admin_setting().
     */
    public static function description(string $description, array $choices, array $help): string {
        global $OUTPUT;

        $options = self::options($choices, $help);
        if (!$options) {
            return $description;
        }
        $list = $OUTPUT->render_from_template('local_datacurso_heatmap/setting_choice_help', ['options' => $options]);
        // A blank line keeps the list a block of its own when core runs the description through markdown.
        return $description . "\n\n" . trim($list);
    }

    /**
     * The template rows: label and help of each option that has help, in choice order.
     *
     * @param array $choices Value => label. Shape: array<string, string>.
     * @param array $help Value => one-line help. Shape: array<string, string>.
     * @return array<int, array{label: string, help: string}>
     */
    private static function options(array $choices, array $help): array {
        $options = [];
        foreach ($choices as $value => $label) {
            $text = $help[(string) $value] ?? '';
            if ($text === '') {
                continue;
            }
            $options[] = ['label' => (string) $label, 'help' => $text];
        }
        return $options;
    }

    /**
     * Options of a core select, the given value selected.
     *
     * @param array $choices Value => label. Shape: array<string, string>.
     * @param string $selected Selected value.
     * @return array<int, array{value: string, name: string, selected: bool}>
     */
    public static function select_options(array $choices, string $selected): array {
        $options = [];
        foreach ($choices as $value => $label) {
            $options[] = ['value' => (string) $value, 'name' => $label, 'selected' => (string) $value === $selected];
        }
        return $options;
    }
}

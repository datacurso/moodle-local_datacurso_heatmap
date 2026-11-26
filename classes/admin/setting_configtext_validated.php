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
 * A plain {@see \admin_setting_configtext} that additionally rejects a save with a caller-supplied
 * validator, matching the `empty string = valid` contract already documented on
 * {@see \local_datacurso_heatmap\local\config::validate_aggretentiondays()}.
 *
 * Core's own {@see \admin_setting_configtext} has no `set_validate_function()` (unlike
 * {@see \admin_setting_configselect} or {@see \admin_setting_configduration}), so
 * `config::validate_aggretentiondays()` had no admin_setting to actually call it until this class
 * wired it into the "Retención y rendimiento" tab.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_configtext_validated extends \admin_setting_configtext {
    /** @var callable */
    private $validator;

    /**
     * Constructor.
     *
     * @param string $name Setting name (e.g. 'local_datacurso_heatmap/aggretentiondays').
     * @param string $visiblename Localized label.
     * @param string $description Localized help text.
     * @param mixed $defaultsetting Default value.
     * @param mixed $paramtype PARAM_* type or regex, as for the parent class.
     * @param callable $validator Callable(string $data): string, empty string means valid.
     */
    public function __construct($name, $visiblename, $description, $defaultsetting, $paramtype, callable $validator) {
        parent::__construct($name, $visiblename, $description, $defaultsetting, $paramtype);
        $this->validator = $validator;
    }

    /**
     * A whole-number text setting limited to the bounds in
     * {@see \local_datacurso_heatmap\local\config::int_setting_bounds()}.
     *
     * @param string $name Setting name, 'local_datacurso_heatmap/<key of int_setting_bounds()>'.
     * @param string $visiblename Localized label.
     * @param string $description Localized help text.
     * @param int $defaultsetting Default value.
     * @return self The setting.
     */
    public static function bounded_int(string $name, string $visiblename, string $description, int $defaultsetting): self {
        $key = substr($name, strpos($name, '/') + 1);
        $validator = static fn(string $data): string =>
            \local_datacurso_heatmap\local\config::validate_int_setting($key, $data);
        return new self($name, $visiblename, $description, $defaultsetting, PARAM_INT, $validator);
    }

    /**
     * Reject the save with the validator's message before delegating to the normal save path.
     *
     * @param mixed $data Submitted value.
     * @return string Empty string if saved, otherwise the validator's rejection message.
     */
    public function write_setting($data) {
        $error = call_user_func($this->validator, (string) $data);
        if ($error !== '') {
            return $error;
        }
        return parent::write_setting($data);
    }
}

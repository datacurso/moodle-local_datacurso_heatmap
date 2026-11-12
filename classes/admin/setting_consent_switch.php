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

use local_datacurso_heatmap\local\consent;

/**
 * The consent master switch: a two-card {@see setting_cards} (off/on) whose
 * write_setting() refuses to turn the switch ON while the running plugin version predates
 * {@see consent::REQUIRED_VERSION} -- the version at which the withdrawal observer and both adhoc
 * task classes are guaranteed registered. Without this guard, an admin could enable consent
 * tracking on a not-yet-upgraded site and have withdrawals silently go undeleted, since
 * db/events.php only ships the new observers as of that version.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_consent_switch extends setting_cards {
    /**
     * Build the two-card (off/on) setting, defaulting to off.
     *
     * @param string $name Full setting name (expects 'local_datacurso_heatmap/consentenabled').
     * @param string $visiblename Localized card title.
     * @param string $description Localized card subtitle.
     */
    public function __construct(string $name, string $visiblename, string $description) {
        parent::__construct(
            $name,
            $visiblename,
            $description,
            '0',
            [
                '0' => get_string('setting:consent:off', 'local_datacurso_heatmap'),
                '1' => get_string('setting:consent:on', 'local_datacurso_heatmap'),
            ],
            [
                '0' => [
                    'tone' => 'hide',
                    'icon' => 'fa-toggle-off',
                    'desc' => get_string('setting:consent:off_desc', 'local_datacurso_heatmap'),
                ],
                '1' => [
                    'tone' => 'ok',
                    'icon' => 'fa-toggle-on',
                    'desc' => get_string('setting:consent:on_desc', 'local_datacurso_heatmap'),
                ],
            ],
            'fa-user-shield'
        );
    }

    /**
     * Validate then persist, refusing to enable below {@see consent::REQUIRED_VERSION}. Turning the
     * gate on brings every in-scope course under it, so the existing-data decision is asked again.
     *
     * @param mixed $data Posted value ('0' or '1').
     * @return string '' on success, otherwise a localized error message.
     */
    public function write_setting($data) {
        if ((string) $data === '1' && (int) get_config('local_datacurso_heatmap', 'version') < consent::REQUIRED_VERSION) {
            return get_string('setting:consent:error:needsupgrade', 'local_datacurso_heatmap');
        }
        $wason = consent::is_active();
        $result = parent::write_setting($data);
        if ($result === '' && (string) $data === '1' && !$wason) {
            consent::reopen_legacy_decision();
        }
        return $result;
    }
}

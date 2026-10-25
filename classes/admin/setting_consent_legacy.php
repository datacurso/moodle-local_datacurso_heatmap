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

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\userdata;
use local_datacurso_heatmap\task\consent_legacy_purge_adhoc;

/**
 * The one-time legacy-data disposition choice (spec: "Legacy data requires explicit admin choice"):
 * a {@see setting_cards} pair (keep/delete) whose stored default, 'pending', is deliberately NOT
 * one of the two choices -- so nothing is ever deleted, and no card shows as selected, until the
 * admin makes an explicit pick.
 *
 * "delete" is guarded twice:
 *  - {@see consent::is_active()} and {@see consent::policy_state()} === 'ok' must both hold
 *    (setting:consent:legacy:error:notready otherwise), matching the switch's own guard in
 *    spirit: never queue a mass delete against a half-configured policy.
 *  - the admin must tick a companion confirmation checkbox naming the CURRENT affected-user count
 *    ("Entiendo que se borrarán los datos de N estudiantes"). That checkbox is not itself a
 *    registered admin_setting (it shares this card's own `<form>` under `{fullname}_confirm`), so
 *    it is read directly off the raw submitted form data in {@see self::write_setting()}.
 *
 * Saving 'keep' makes the decision final at once and records its date in `consentlegacydone`.
 * The purge is queued when 'delete' is saved; saving 'delete' again while it has not finished
 * brings a deferred run forward instead of queueing a duplicate. While it is pending the card says
 * so. Once `consentlegacydone` is set (by Keep, or by the task on completion), the cards render
 * disabled with a "done on X" notice instead of the confirmation checkbox.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_consent_legacy extends setting_cards {
    /**
     * Build the two-card (keep/delete) setting, defaulting to the not-a-choice 'pending' value.
     *
     * @param string $name Full setting name (expects 'local_datacurso_heatmap/consentlegacy').
     * @param string $visiblename Localized card title.
     * @param string $description Localized card subtitle.
     */
    public function __construct(string $name, string $visiblename, string $description) {
        parent::__construct(
            $name,
            $visiblename,
            $description,
            'pending',
            [
                'keep' => get_string('setting:consent:legacy:keep', 'local_datacurso_heatmap'),
                'delete' => get_string('setting:consent:legacy:delete', 'local_datacurso_heatmap'),
            ],
            [
                'keep' => [
                    'tone' => 'ok',
                    'icon' => 'fa-box-archive',
                    'desc' => get_string('setting:consent:legacy:keep_desc', 'local_datacurso_heatmap'),
                ],
                'delete' => [
                    'tone' => 'hide',
                    'icon' => 'fa-trash-can',
                    'desc' => get_string('setting:consent:legacy:delete_desc', 'local_datacurso_heatmap'),
                ],
            ],
            'fa-database'
        );
    }

    /**
     * Validate the delete confirmation (readiness + checkbox), then persist and queue the purge.
     *
     * @param mixed $data Posted value ('keep' or 'delete').
     * @return string '' on success, otherwise a localized error message.
     */
    public function write_setting($data) {
        $data = (string) $data;

        if (config::consent_legacy_done()) {
            // The purge already finished: the card renders disabled, so no further write should
            // ever reach here in normal use, but fail closed if it somehow does.
            return '';
        }

        if ($data === 'delete') {
            if (!consent::is_active() || consent::policy_state() !== 'ok') {
                return get_string('setting:consent:legacy:error:notready', 'local_datacurso_heatmap');
            }
            $submitted = data_submitted();
            $confirmed = !empty($submitted->{$this->get_full_name() . '_confirm'});
            if (!$confirmed) {
                return get_string('setting:consent:legacy:error:confirm', 'local_datacurso_heatmap');
            }
        }

        $result = parent::write_setting($data);
        if ($result === '' && $data === 'keep') {
            // Keeping needs no background work: the decision is final and dated as soon as it is saved.
            set_config('consentlegacydone', time(), 'local_datacurso_heatmap');
        }
        if ($result === '' && $data === 'delete') {
            // Queued on the transition into "delete"; saving "delete" again while the purge has not
            // finished brings a deferred run forward (or queues it again) without duplicating it.
            $task = new consent_legacy_purge_adhoc();
            $task->set_next_run_time(time());
            \core\task\manager::reschedule_or_queue_adhoc_task($task);
        }
        return $result;
    }

    /**
     * Render the cards, disabled once the decision is final (Keep saved, or the purge finished).
     *
     * @param mixed $data The currently stored value.
     * @param string $query Admin search query.
     * @return string HTML.
     */
    public function output_html($data, $query = '') {
        if (config::consent_legacy_done()) {
            foreach (array_keys($this->meta) as $value) {
                $this->meta[$value]['disabled'] = true;
            }
        }
        return parent::output_html($data, $query);
    }

    /**
     * Extra markup after the two cards: the affected-user count, the confirmation checkbox (unless
     * already done), or a "done on X" notice.
     *
     * @param string $current The currently stored value ('pending'|'keep'|'delete').
     * @return string Raw HTML.
     */
    protected function extra_html(string $current): string {
        $done = config::consent_legacy_done();
        $affected = 0;
        try {
            $affected = userdata::count_not_consented_users();
        } catch (\Throwable $e) {
            $affected = 0;
        }

        if ($done) {
            return \html_writer::tag(
                'p',
                get_string('setting:consent:legacy:done', 'local_datacurso_heatmap', userdate($done)),
                ['class' => 'alert alert-info local-datacurso-heatmap-cards-donenotice']
            );
        }

        $html = '';
        if ($current === 'delete') {
            $html .= \html_writer::tag(
                'p',
                get_string('setting:consent:legacy:deletepending', 'local_datacurso_heatmap'),
                ['class' => 'alert alert-warning local-datacurso-heatmap-cards-pendingnotice']
            );
        }
        $html .= \html_writer::tag(
            'p',
            get_string('setting:consent:legacy:affected', 'local_datacurso_heatmap', $affected),
            ['class' => 'small text-muted local-datacurso-heatmap-cards-affected']
        );
        $rate = $this->acceptance_rate();
        if ($rate !== null) {
            $html .= \html_writer::tag(
                'p',
                get_string('setting:consent:legacy:acceptancerate', 'local_datacurso_heatmap', $rate),
                ['class' => 'small text-muted local-datacurso-heatmap-cards-rate']
            );
        }
        $checkboxid = $this->get_id() . '_confirm';
        $html .= \html_writer::start_tag('div', ['class' => 'form-check local-datacurso-heatmap-cards-confirm']);
        $html .= \html_writer::empty_tag('input', [
            'type' => 'checkbox',
            'class' => 'form-check-input',
            'id' => $checkboxid,
            'name' => $this->get_full_name() . '_confirm',
            'value' => '1',
        ]);
        $html .= \html_writer::tag(
            'label',
            get_string('setting:consent:legacy:confirm', 'local_datacurso_heatmap', $affected),
            ['class' => 'form-check-label', 'for' => $checkboxid]
        );
        $html .= \html_writer::end_tag('div');

        return $html;
    }

    /**
     * The current policy's own acceptance rate among students who have actually answered
     * (accepted or declined the CURRENT version) -- read-only, direct SQL over
     * {tool_policy_acceptances}, matching the same table {@see consent::status()} already reads
     * (never routes through tool_policy\api for this).
     *
     * @return ?int Percentage 0-100, or null when consent is not configured, or nobody has
     *         answered the current version yet.
     */
    private function acceptance_rate(): ?int {
        global $DB;

        if (!consent::is_active() || consent::policy_state() !== 'ok') {
            return null;
        }
        $versionid = consent::current_versionid();
        if (!$versionid) {
            return null;
        }
        $total = (int) $DB->count_records_select(
            'tool_policy_acceptances',
            'policyversionid = :vid AND status IN (0, 1)',
            ['vid' => $versionid]
        );
        if ($total === 0) {
            return null;
        }
        $accepted = (int) $DB->count_records(
            'tool_policy_acceptances',
            ['policyversionid' => $versionid, 'status' => 1]
        );
        return (int) round(($accepted / $total) * 100);
    }
}

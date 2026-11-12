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

namespace local_datacurso_heatmap;

use local_datacurso_heatmap\local\consent;

/**
 * Shared tool_policy fixtures for the consent tests.
 *
 * Policies and acceptances are created through tool_policy's own API (it ships no data
 * generator), exactly like core's tool_policy tests do, so the rows match what the real accept
 * and decline flows write.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait consent_fixtures {
    /**
     * Create a policy document with one version and make that version current.
     *
     * @param bool $optional Whether accepting it is optional (the only kind the picker offers).
     * @param int $audience One of the policy_version::AUDIENCE_* constants.
     * @return \tool_policy\policy_version The current version.
     */
    protected function create_consent_policy(bool $optional = true, int $audience = 0): \tool_policy\policy_version {
        global $USER;
        $previous = $USER;
        $this->setAdminUser();
        $formdata = \tool_policy\api::form_policydoc_data(new \tool_policy\policy_version(0));
        $formdata->name = 'Heatmap tracking notice';
        $formdata->revision = 'v1';
        $formdata->type = \tool_policy\policy_version::TYPE_OTHER;
        $formdata->audience = $audience;
        $formdata->optional = $optional ? \tool_policy\policy_version::AGREEMENT_OPTIONAL
            : \tool_policy\policy_version::AGREEMENT_COMPULSORY;
        $formdata->summary_editor = ['text' => 'Summary', 'format' => FORMAT_HTML, 'itemid' => 0];
        $formdata->content_editor = ['text' => 'Content', 'format' => FORMAT_HTML, 'itemid' => 0];
        $version = \tool_policy\api::form_policydoc_add($formdata);
        \tool_policy\api::make_current($version->get('id'));
        $this->restore_user($previous);
        return new \tool_policy\policy_version($version->get('id'));
    }

    /**
     * Publish a new current version of an existing policy (acceptances of the old one stop counting).
     *
     * @param int $policyid Policy id.
     * @return int The new current version id.
     */
    protected function publish_new_version(int $policyid): int {
        global $USER;
        $previous = $USER;
        $this->setAdminUser();
        $formdata = \tool_policy\api::form_policydoc_data(new \tool_policy\policy_version(0));
        $formdata->policyid = $policyid;
        $formdata->name = 'Heatmap tracking notice';
        $formdata->revision = 'v2';
        $formdata->type = \tool_policy\policy_version::TYPE_OTHER;
        $formdata->audience = 0;
        $formdata->optional = \tool_policy\policy_version::AGREEMENT_OPTIONAL;
        $formdata->summary_editor = ['text' => 'Summary 2', 'format' => FORMAT_HTML, 'itemid' => 0];
        $formdata->content_editor = ['text' => 'Content 2', 'format' => FORMAT_HTML, 'itemid' => 0];
        $version = \tool_policy\api::form_policydoc_update_new($formdata);
        \tool_policy\api::make_current($version->get('id'));
        $this->restore_user($previous);
        return (int) $version->get('id');
    }

    /**
     * Turn the consent gate on for one policy.
     *
     * @param string $mode 'required' or 'objection'.
     * @param int $policyid Policy id (not version id).
     * @param int $deleteonwithdrawal 1 to delete data on withdrawal, 0 to keep it.
     * @return void
     */
    protected function enable_consent(string $mode, int $policyid, int $deleteonwithdrawal = 1): void {
        // The standard setup this feature targets: tool_policy is the site policy handler.
        set_config('sitepolicyhandler', 'tool_policy');
        set_config('consentenabled', 1, 'local_datacurso_heatmap');
        set_config('consentmode', $mode, 'local_datacurso_heatmap');
        set_config('consentpolicyid', $policyid, 'local_datacurso_heatmap');
        set_config('consentdeleteonwithdrawal', $deleteonwithdrawal, 'local_datacurso_heatmap');
        consent::reset_cache();
    }

    /**
     * Limit the consent gate to some courses and categories, or apply it to the whole site.
     *
     * @param string $scope 'site' or 'selected'.
     * @param int[] $courseids Selected course ids.
     * @param int[] $categoryids Selected category ids.
     * @return void
     */
    protected function set_consent_scope(string $scope, array $courseids = [], array $categoryids = []): void {
        set_config('consentscope', $scope, 'local_datacurso_heatmap');
        set_config('consentcourseids', implode(',', $courseids), 'local_datacurso_heatmap');
        set_config('consentcategoryids', implode(',', $categoryids), 'local_datacurso_heatmap');
        consent::reset_cache();
    }

    /**
     * Record an acceptance (status 1) for a user, as an admin acting on their behalf.
     *
     * @param int $versionid Policy version id.
     * @param int $userid User id.
     * @return void
     */
    protected function accept_policy(int $versionid, int $userid): void {
        $this->respond($versionid, $userid, true);
    }

    /**
     * Record a decline (status 0) for a user, as an admin acting on their behalf.
     *
     * @param int $versionid Policy version id.
     * @param int $userid User id.
     * @return void
     */
    protected function decline_policy(int $versionid, int $userid): void {
        $this->respond($versionid, $userid, false);
    }

    /**
     * Accept or decline through tool_policy's API, keeping the current user unchanged.
     *
     * @param int $versionid Policy version id.
     * @param int $userid User id.
     * @param bool $accept True to accept, false to decline.
     * @return void
     */
    private function respond(int $versionid, int $userid, bool $accept): void {
        global $USER;
        $previous = $USER;
        $this->setAdminUser();
        if ($accept) {
            \tool_policy\api::accept_policies($versionid, $userid);
        } else {
            \tool_policy\api::decline_policies($versionid, $userid);
        }
        $this->restore_user($previous);
        consent::reset_cache();
    }

    /**
     * Switch back to the user that was current before a fixture needed the admin.
     *
     * @param \stdClass $previous The previous $USER.
     * @return void
     */
    private function restore_user(\stdClass $previous): void {
        if (!empty($previous->id)) {
            $this->setUser($previous);
        } else {
            $this->setUser(null);
        }
    }
}

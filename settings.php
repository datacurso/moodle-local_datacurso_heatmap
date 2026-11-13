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

/**
 * Admin settings for DataCurso Heatmap: one tabbed settings page centralizing configuration and
 * the data-health panel under /admin/settings.php?section=local_datacurso_heatmap.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    // Boost's tabbed settings page groups several admin_settingpage tabs under one $ADMIN entry
    // (one URL, one search-tree node). Guard with class_exists(): this exact class lives in
    // theme_boost's classes/ in both Moodle 4.5 and this 5.1.3 checkout, but a future core/theme
    // change could remove or rename it, and a missing dependency here must never break the whole
    // admin tree -- it just falls back to one flat page with headings between groups instead.
    $hastabs = class_exists('theme_boost_admin_settingspage_tabs');

    if ($hastabs) {
        $settings = new theme_boost_admin_settingspage_tabs(
            'local_datacurso_heatmap',
            get_string('pluginname', 'local_datacurso_heatmap')
        );
    } else {
        $settings = new admin_settingpage('local_datacurso_heatmap', get_string('pluginname', 'local_datacurso_heatmap'));
    }

    // Every settings.php in this codebase (all Moodle plugins, not just this one) is parsed on
    // almost every admin page to build the admin tree and to answer admin search. Nothing below
    // this point may query the database at parse time: every value passed as a "default" is a
    // plain PHP constant (\local_datacurso_heatmap\local\config::DEFAULT_*), never a get_config()
    // read, and the data-health tab's own DB work is deferred entirely into
    // \local_datacurso_heatmap\admin\setting_health::output_html() (see that class).

    // Tab 1: General.
    $general = $hastabs
        ? new admin_settingpage('local_datacurso_heatmap_general', get_string('setting:tab:general', 'local_datacurso_heatmap'))
        : $settings;

    $general->add(new admin_setting_configcheckbox(
        'local_datacurso_heatmap/enabled',
        get_string('setting:enabled', 'local_datacurso_heatmap'),
        get_string('setting:enabled_desc', 'local_datacurso_heatmap'),
        1
    ));

    $general->add(new admin_setting_configmulticheckbox(
        'local_datacurso_heatmap/tracktypes',
        get_string('setting:tracktypes', 'local_datacurso_heatmap'),
        get_string('setting:tracktypes_desc', 'local_datacurso_heatmap'),
        // Frustration defaults OFF, unlike the others: an administrator opts in deliberately.
        ['scroll' => 1, 'time' => 1, 'frustration' => 0],
        [
            'scroll' => get_string('setting:tracktypes_scroll', 'local_datacurso_heatmap'),
            'time' => get_string('setting:tracktypes_time', 'local_datacurso_heatmap'),
            'frustration' => get_string('setting:tracktypes_frustration', 'local_datacurso_heatmap'),
        ]
    ));

    $general->add(new admin_setting_configtext(
        'local_datacurso_heatmap/flushinterval',
        get_string('setting:flushinterval', 'local_datacurso_heatmap'),
        get_string('setting:flushinterval_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_FLUSH_INTERVAL,
        PARAM_INT
    ));

    $general->add(new admin_setting_configtext(
        'local_datacurso_heatmap/idletimeout',
        get_string('setting:idletimeout', 'local_datacurso_heatmap'),
        get_string('setting:idletimeout_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_IDLE_TIMEOUT,
        PARAM_INT
    ));

    $general->add(new admin_setting_configtext(
        'local_datacurso_heatmap/ratelimit',
        get_string('setting:ratelimit', 'local_datacurso_heatmap'),
        get_string('setting:ratelimit_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_RATE_LIMIT,
        PARAM_INT
    ));

    // Weekly teacher digest. On by default: see config::digest_enabled().
    $general->add(new admin_setting_configcheckbox(
        'local_datacurso_heatmap/digestenabled',
        get_string('setting:digestenabled', 'local_datacurso_heatmap'),
        get_string('setting:digestenabled_desc', 'local_datacurso_heatmap'),
        1
    ));

    $general->add(new admin_setting_configtext(
        'local_datacurso_heatmap/digesttimelimit',
        get_string('setting:digesttimelimit', 'local_datacurso_heatmap'),
        get_string('setting:digesttimelimit_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_DIGEST_TIMELIMIT,
        PARAM_INT
    ));

    // Follow-up message limits: plain settings, clamped by config::intervention_max_recipients(),
    // intervention_cooldown_seconds() and intervention_max_per_day().
    $general->add(new admin_setting_configtext(
        'local_datacurso_heatmap/interventionmaxrecipients',
        get_string('setting:interventionmaxrecipients', 'local_datacurso_heatmap'),
        get_string('setting:interventionmaxrecipients_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_INTERVENTION_MAX_RECIPIENTS,
        PARAM_INT
    ));

    $general->add(new admin_setting_configduration(
        'local_datacurso_heatmap/interventioncooldown',
        get_string('setting:interventioncooldown', 'local_datacurso_heatmap'),
        get_string('setting:interventioncooldown_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_INTERVENTION_COOLDOWN_SECONDS,
        HOURSECS
    ));

    $general->add(new admin_setting_configtext(
        'local_datacurso_heatmap/interventionmaxperday',
        get_string('setting:interventionmaxperday', 'local_datacurso_heatmap'),
        get_string('setting:interventionmaxperday_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_INTERVENTION_MAX_PER_DAY,
        PARAM_INT
    ));

    // Institutional view: the kill switch plus its build budget. On by default; see
    // config::institutional_enabled()/institutional_batch()/institutional_timelimit() for the
    // clamps. The page and category nav node itself are gated on this setting at request time
    // (never here: no DB read may happen at settings.php parse time), so the admin externalpage
    // registered near the bottom of this file always exists and simply shows the disabled notice.
    $general->add(new admin_setting_configcheckbox(
        'local_datacurso_heatmap/institutionalenabled',
        get_string('setting:institutionalenabled', 'local_datacurso_heatmap'),
        get_string('setting:institutionalenabled_desc', 'local_datacurso_heatmap'),
        1
    ));

    $general->add(new admin_setting_configtext(
        'local_datacurso_heatmap/institutionalbatch',
        get_string('setting:institutionalbatch', 'local_datacurso_heatmap'),
        get_string('setting:institutionalbatch_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_INSTITUTIONAL_BATCH,
        PARAM_INT
    ));

    $general->add(new admin_setting_configtext(
        'local_datacurso_heatmap/institutionaltimelimit',
        get_string('setting:institutionaltimelimit', 'local_datacurso_heatmap'),
        get_string('setting:institutionaltimelimit_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_INSTITUTIONAL_TIMELIMIT,
        PARAM_INT
    ));

    if ($hastabs) {
        $settings->add_tab($general);
    }

    // Tab 2: Disponibilidad.
    // Course/category availability (course-availability change): two multi-key admin_setting
    // cards plus a nosave "current effect" summary. No DB read at parse time -- setting_availability
    // and setting_availability_summary both defer all storage/DB work into their own
    // get_setting()/output_html() (design: "settings.php ... There is no DB at parse time").
    $availability = $hastabs
        ? new admin_settingpage(
            'local_datacurso_heatmap_availability',
            get_string('setting:tab:availability', 'local_datacurso_heatmap'),
        )
        : $settings;

    if (!$hastabs) {
        $availability->add(new admin_setting_heading(
            'local_datacurso_heatmap/availabilityheading',
            get_string('setting:tab:availability', 'local_datacurso_heatmap'),
            ''
        ));
    }

    $availability->add(new \local_datacurso_heatmap\admin\setting_availability(
        'local_datacurso_heatmap/courseavailability',
        get_string('setting:courseavailability', 'local_datacurso_heatmap'),
        get_string('setting:courseavailability_desc', 'local_datacurso_heatmap'),
        'course'
    ));

    $availability->add(new \local_datacurso_heatmap\admin\setting_availability(
        'local_datacurso_heatmap/categoryavailability',
        get_string('setting:categoryavailability', 'local_datacurso_heatmap'),
        get_string('setting:categoryavailability_desc', 'local_datacurso_heatmap'),
        'category'
    ));

    $availability->add(new \local_datacurso_heatmap\admin\setting_availability_summary(
        'local_datacurso_heatmap/availabilitysummary',
        get_string('setting:availabilitysummary', 'local_datacurso_heatmap')
    ));

    if ($hastabs) {
        $settings->add_tab($availability);
    }

    // Tab: Privacidad (student-consent change).
    // Master switch OFF by default, then the legal-basis mode, the optional policy picker, the
    // withdrawal-deletion default, and the one-time legacy-data disposition, in that order (design:
    // "Settings (tab 'Privacidad' ... In order")). Every card here defers ALL storage/DB work into
    // its own get_setting()/write_setting()/output_html() (classes/admin/setting_cards.php family
    // and setting_consent_status.php) -- there is no DB read at parse time, same guarantee as
    // every other tab on this page.
    $privacy = $hastabs
        ? new admin_settingpage('local_datacurso_heatmap_privacy', get_string('setting:tab:privacy', 'local_datacurso_heatmap'))
        : $settings;

    if (!$hastabs) {
        $privacy->add(new admin_setting_heading(
            'local_datacurso_heatmap/privacyheading',
            get_string('setting:tab:privacy', 'local_datacurso_heatmap'),
            ''
        ));
    }

    $privacy->add(new \local_datacurso_heatmap\admin\setting_consent_status(
        'local_datacurso_heatmap/consentstatus',
        get_string('setting:consent:status', 'local_datacurso_heatmap')
    ));

    $privacy->add(new \local_datacurso_heatmap\admin\setting_consent_switch(
        'local_datacurso_heatmap/consentenabled',
        get_string('setting:consent:enabled', 'local_datacurso_heatmap'),
        get_string('setting:consent:enabled_desc', 'local_datacurso_heatmap')
    ));

    $privacy->add(new \local_datacurso_heatmap\admin\setting_cards(
        'local_datacurso_heatmap/consentmode',
        get_string('setting:consent:mode', 'local_datacurso_heatmap'),
        get_string('setting:consent:mode_desc', 'local_datacurso_heatmap'),
        'required',
        [
            'required' => get_string('setting:consent:required', 'local_datacurso_heatmap'),
            'objection' => get_string('setting:consent:objection', 'local_datacurso_heatmap'),
        ],
        [
            'required' => ['tone' => 'ok', 'icon' => 'fa-circle-check',
                'desc' => get_string('setting:consent:required_desc', 'local_datacurso_heatmap')],
            'objection' => ['tone' => 'only', 'icon' => 'fa-eye',
                'desc' => get_string('setting:consent:objection_desc', 'local_datacurso_heatmap')],
        ],
        'fa-scale-balanced'
    ));

    $privacy->add(new \local_datacurso_heatmap\admin\setting_consent_policy(
        'local_datacurso_heatmap/consentpolicyid',
        get_string('setting:consent:policy', 'local_datacurso_heatmap'),
        get_string('setting:consent:policy_desc', 'local_datacurso_heatmap')
    ));

    $privacy->add(new \local_datacurso_heatmap\admin\setting_consent_scope(
        'local_datacurso_heatmap/consentscope',
        get_string('setting:consent:scope', 'local_datacurso_heatmap'),
        get_string('setting:consent:scope_desc', 'local_datacurso_heatmap')
    ));

    $privacy->add(new \local_datacurso_heatmap\admin\setting_cards(
        'local_datacurso_heatmap/consentdeleteonwithdrawal',
        get_string('setting:consent:deleteonwithdrawal', 'local_datacurso_heatmap'),
        get_string('setting:consent:deleteonwithdrawal_desc', 'local_datacurso_heatmap'),
        '1',
        [
            '1' => get_string('setting:consent:dow:delete', 'local_datacurso_heatmap'),
            '0' => get_string('setting:consent:dow:keep', 'local_datacurso_heatmap'),
        ],
        [
            '1' => ['tone' => 'ok', 'icon' => 'fa-trash-can',
                'desc' => get_string('setting:consent:dow:delete_desc', 'local_datacurso_heatmap')],
            '0' => ['tone' => 'hide', 'icon' => 'fa-box-archive',
                'desc' => get_string('setting:consent:dow:keep_desc', 'local_datacurso_heatmap')],
        ],
        'fa-user-shield'
    ));

    $privacy->add(new \local_datacurso_heatmap\admin\setting_consent_legacy(
        'local_datacurso_heatmap/consentlegacy',
        get_string('setting:consent:legacy', 'local_datacurso_heatmap'),
        get_string('setting:consent:legacy_desc', 'local_datacurso_heatmap')
    ));

    if ($hastabs) {
        $settings->add_tab($privacy);
    }

    // Tab 3: Retención y rendimiento.
    $retention = $hastabs
        ? new admin_settingpage('local_datacurso_heatmap_retention', get_string('setting:tab:retention', 'local_datacurso_heatmap'))
        : $settings;

    $retentiondays = new admin_setting_configtext(
        'local_datacurso_heatmap/retentiondays',
        get_string('setting:retentiondays', 'local_datacurso_heatmap'),
        get_string('setting:retentiondays_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_RETENTION_DAYS,
        PARAM_INT
    );
    // Raising the retention period above the aggregate retention raises that one too, so the
    // stored pair is never one the plugin would not apply.
    $retentiondays->set_updatedcallback('\local_datacurso_heatmap\local\config::align_aggregate_retention');
    $retention->add($retentiondays);

    // Aggregate retention has a save-time floor (must be >= retentiondays, DD-level validator
    // already documented on config::validate_aggretentiondays()): wired here via
    // setting_configtext_validated since core's admin_setting_configtext has no
    // set_validate_function() of its own.
    $retention->add(new \local_datacurso_heatmap\admin\setting_configtext_validated(
        'local_datacurso_heatmap/aggretentiondays',
        get_string('setting:aggretentiondays', 'local_datacurso_heatmap'),
        get_string('setting:aggretentiondays_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_AGGREGATE_RETENTION_DAYS,
        PARAM_INT,
        [\local_datacurso_heatmap\local\config::class, 'validate_aggretentiondays']
    ));

    $retention->add(new admin_setting_configduration(
        'local_datacurso_heatmap/purgetimelimit',
        get_string('setting:purgetimelimit', 'local_datacurso_heatmap'),
        get_string('setting:purgetimelimit_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_PURGE_TIMELIMIT,
        MINSECS
    ));

    $retention->add(new admin_setting_configtext(
        'local_datacurso_heatmap/aggregatebatch',
        get_string('setting:aggregatebatch', 'local_datacurso_heatmap'),
        get_string('setting:aggregatebatch_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_AGGREGATE_BATCH,
        PARAM_INT
    ));

    $retention->add(new admin_setting_configtext(
        'local_datacurso_heatmap/aggregatetimelimit',
        get_string('setting:aggregatetimelimit', 'local_datacurso_heatmap'),
        get_string('setting:aggregatetimelimit_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_AGGREGATE_TIMELIMIT,
        PARAM_INT
    ));

    // Report snapshots: plain settings, no upgrade step. The kill switch
    // defaults ON; config::snapshots_enabled() also treats "never saved" as on, and the whole layer
    // stays inert until its own tables exist (snapshot::available()).
    $retention->add(new admin_setting_configcheckbox(
        'local_datacurso_heatmap/snapshotsenabled',
        get_string('setting:snapshotsenabled', 'local_datacurso_heatmap'),
        get_string('setting:snapshotsenabled_desc', 'local_datacurso_heatmap'),
        1
    ));

    $retention->add(new admin_setting_configtext(
        'local_datacurso_heatmap/computeslots',
        get_string('setting:computeslots', 'local_datacurso_heatmap'),
        get_string('setting:computeslots_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_COMPUTE_SLOTS,
        PARAM_INT
    ));

    $retention->add(new admin_setting_configtext(
        'local_datacurso_heatmap/snapshotkeepdays',
        get_string('setting:snapshotkeepdays', 'local_datacurso_heatmap'),
        get_string('setting:snapshotkeepdays_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_SNAPSHOT_KEEPDAYS,
        PARAM_INT
    ));

    if ($hastabs) {
        $settings->add_tab($retention);
    }

    // Tab 4: Cohortes.
    // Cohort thresholds: plain settings, no upgrade step required.
    $cohorts = $hastabs
        ? new admin_settingpage('local_datacurso_heatmap_cohorts', get_string('setting:tab:cohorts', 'local_datacurso_heatmap'))
        : $settings;

    $cohorts->add(new admin_setting_configtext(
        'local_datacurso_heatmap/cohorthighpct',
        get_string('setting:cohorthighpct', 'local_datacurso_heatmap'),
        get_string('setting:cohorthighpct_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_COHORT_HIGH_PCT,
        PARAM_INT
    ));

    $cohorts->add(new admin_setting_configtext(
        'local_datacurso_heatmap/cohortriskpct',
        get_string('setting:cohortriskpct', 'local_datacurso_heatmap'),
        get_string('setting:cohortriskpct_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_COHORT_RISK_PCT,
        PARAM_INT
    ));

    $cohorts->add(new admin_setting_configtext(
        'local_datacurso_heatmap/mincohortsize',
        get_string('setting:mincohortsize', 'local_datacurso_heatmap'),
        get_string('setting:mincohortsize_desc', 'local_datacurso_heatmap'),
        \local_datacurso_heatmap\local\config::DEFAULT_MIN_COHORT_SIZE,
        PARAM_INT
    ));

    if ($hastabs) {
        $settings->add_tab($cohorts);
    }

    // Tab: AI analysis. Who may use it (both switches off by default, the site administrator
    // always) and the prompt the report suggests in the AI assistant.
    $ai = $hastabs
        ? new admin_settingpage('local_datacurso_heatmap_ai', get_string('setting:tab:ai', 'local_datacurso_heatmap'))
        : $settings;
    \local_datacurso_heatmap\admin\ai_settings::add_to($ai, !$hastabs);
    if ($hastabs) {
        $settings->add_tab($ai);
    }

    // Tab 5: Salud de datos.
    // Site-admin only, deliberately not gated by 'local/datacurso_heatmap:viewreport' since it
    // reports plugin-wide operational state, not any one course's data -- consistent with the
    // capability this tab's settings page (and the whole $hassiteconfig block) is already under.
    $health = $hastabs
        ? new admin_settingpage('local_datacurso_heatmap_health', get_string('setting:tab:health', 'local_datacurso_heatmap'))
        : $settings;

    if (!$hastabs) {
        $health->add(new admin_setting_heading(
            'local_datacurso_heatmap/healthheading',
            get_string('setting:tab:health', 'local_datacurso_heatmap'),
            ''
        ));
    }

    $health->add(new \local_datacurso_heatmap\admin\setting_health(
        'local_datacurso_heatmap/healthpanel',
        get_string('setting:tab:health', 'local_datacurso_heatmap')
    ));

    if ($hastabs) {
        $settings->add_tab($health);
    }

    $ADMIN->add('localplugins', $settings);

    // Institutional view: a Reports-tree entry point for the site-wide page
    // (categoryid=0). Category-scoped access instead goes through the category's own settings
    // navigation (lib.php's extend_navigation_category_settings). Always registered -- the kill
    // switch is checked by institutional.php itself at request time, never here.
    $ADMIN->add('reports', new admin_externalpage(
        'local_datacurso_heatmap_institutional',
        get_string('inst:title', 'local_datacurso_heatmap'),
        new moodle_url('/local/datacurso_heatmap/institutional.php'),
        \local_datacurso_heatmap\local\institutional\rollup::CAPABILITY
    ));
}

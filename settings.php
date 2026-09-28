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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

/**
 * Admin settings for DataCurso Heatmap: one tabbed settings page centralizing configuration and
 * the data-health panel under /admin/settings.php?section=local_datcursoheatmap.
 *
 * @package    local_datcursoheatmap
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
        $settings = new theme_boost_admin_settingspage_tabs('local_datcursoheatmap',
            get_string('pluginname', 'local_datcursoheatmap'));
    } else {
        $settings = new admin_settingpage('local_datcursoheatmap', get_string('pluginname', 'local_datcursoheatmap'));
    }

    // Every settings.php in this codebase (all Moodle plugins, not just this one) is parsed on
    // almost every admin page to build the admin tree and to answer admin search. Nothing below
    // this point may query the database at parse time: every value passed as a "default" is a
    // plain PHP constant (\local_datcursoheatmap\local\config::DEFAULT_*), never a get_config()
    // read, and the data-health tab's own DB work is deferred entirely into
    // \local_datcursoheatmap\admin\setting_health::output_html() (see that class).

    // ---- Tab 1: General ----
    $general = $hastabs
        ? new admin_settingpage('local_datcursoheatmap_general', get_string('setting:tab:general', 'local_datcursoheatmap'))
        : $settings;

    $general->add(new admin_setting_configcheckbox(
        'local_datcursoheatmap/enabled',
        get_string('setting:enabled', 'local_datcursoheatmap'),
        get_string('setting:enabled_desc', 'local_datcursoheatmap'),
        1
    ));

    $general->add(new admin_setting_configmulticheckbox(
        'local_datcursoheatmap/tracktypes',
        get_string('setting:tracktypes', 'local_datcursoheatmap'),
        get_string('setting:tracktypes_desc', 'local_datcursoheatmap'),
        // Frustration (spec P3) defaults OFF, unlike the others: it is new, and stays inert until
        // the element_kind schema exists regardless (config::frustration_schema_ready()) -- an
        // admin should still opt in deliberately once it becomes available.
        ['click' => 1, 'scroll' => 1, 'time' => 1, 'frustration' => 0],
        [
            'click' => get_string('setting:tracktypes_click', 'local_datcursoheatmap'),
            'scroll' => get_string('setting:tracktypes_scroll', 'local_datcursoheatmap'),
            'time' => get_string('setting:tracktypes_time', 'local_datcursoheatmap'),
            'frustration' => get_string('setting:tracktypes_frustration', 'local_datcursoheatmap'),
        ]
    ));

    $general->add(new admin_setting_configtext(
        'local_datcursoheatmap/flushinterval',
        get_string('setting:flushinterval', 'local_datcursoheatmap'),
        get_string('setting:flushinterval_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_FLUSH_INTERVAL,
        PARAM_INT
    ));

    $general->add(new admin_setting_configtext(
        'local_datcursoheatmap/idletimeout',
        get_string('setting:idletimeout', 'local_datcursoheatmap'),
        get_string('setting:idletimeout_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_IDLE_TIMEOUT,
        PARAM_INT
    ));

    $general->add(new admin_setting_configtext(
        'local_datcursoheatmap/ratelimit',
        get_string('setting:ratelimit', 'local_datcursoheatmap'),
        get_string('setting:ratelimit_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_RATE_LIMIT,
        PARAM_INT
    ));

    if ($hastabs) {
        $settings->add_tab($general);
    }

    // ---- Tab 2: Disponibilidad ----
    // Course/category availability (course-availability change): two multi-key admin_setting
    // cards plus a nosave "current effect" summary. No DB read at parse time -- setting_availability
    // and setting_availability_summary both defer all storage/DB work into their own
    // get_setting()/output_html() (design: "settings.php ... There is no DB at parse time").
    $availability = $hastabs
        ? new admin_settingpage('local_datcursoheatmap_availability', get_string('setting:tab:availability', 'local_datcursoheatmap'))
        : $settings;

    if (!$hastabs) {
        $availability->add(new admin_setting_heading(
            'local_datcursoheatmap/availabilityheading',
            get_string('setting:tab:availability', 'local_datcursoheatmap'),
            ''
        ));
    }

    $availability->add(new \local_datcursoheatmap\admin\setting_availability(
        'local_datcursoheatmap/courseavailability',
        get_string('setting:courseavailability', 'local_datcursoheatmap'),
        get_string('setting:courseavailability_desc', 'local_datcursoheatmap'),
        'course'
    ));

    $availability->add(new \local_datcursoheatmap\admin\setting_availability(
        'local_datcursoheatmap/categoryavailability',
        get_string('setting:categoryavailability', 'local_datcursoheatmap'),
        get_string('setting:categoryavailability_desc', 'local_datcursoheatmap'),
        'category'
    ));

    $availability->add(new \local_datcursoheatmap\admin\setting_availability_summary(
        'local_datcursoheatmap/availabilitysummary',
        get_string('setting:availabilitysummary', 'local_datcursoheatmap')
    ));

    if ($hastabs) {
        $settings->add_tab($availability);
    }

    // ---- Tab 3: Retención y rendimiento ----
    $retention = $hastabs
        ? new admin_settingpage('local_datcursoheatmap_retention', get_string('setting:tab:retention', 'local_datcursoheatmap'))
        : $settings;

    $retention->add(new admin_setting_configtext(
        'local_datcursoheatmap/retentiondays',
        get_string('setting:retentiondays', 'local_datcursoheatmap'),
        get_string('setting:retentiondays_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_RETENTION_DAYS,
        PARAM_INT
    ));

    // Aggregate retention has a save-time floor (must be >= retentiondays, DD-level validator
    // already documented on config::validate_aggretentiondays()): wired here via
    // setting_configtext_validated since core's admin_setting_configtext has no
    // set_validate_function() of its own.
    $retention->add(new \local_datcursoheatmap\admin\setting_configtext_validated(
        'local_datcursoheatmap/aggretentiondays',
        get_string('setting:aggretentiondays', 'local_datcursoheatmap'),
        get_string('setting:aggretentiondays_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_AGGREGATE_RETENTION_DAYS,
        PARAM_INT,
        [\local_datcursoheatmap\local\config::class, 'validate_aggretentiondays']
    ));

    $retention->add(new admin_setting_configtext(
        'local_datcursoheatmap/aggregatebatch',
        get_string('setting:aggregatebatch', 'local_datcursoheatmap'),
        get_string('setting:aggregatebatch_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_AGGREGATE_BATCH,
        PARAM_INT
    ));

    $retention->add(new admin_setting_configtext(
        'local_datcursoheatmap/aggregatetimelimit',
        get_string('setting:aggregatetimelimit', 'local_datcursoheatmap'),
        get_string('setting:aggregatetimelimit_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_AGGREGATE_TIMELIMIT,
        PARAM_INT
    ));

    // Report snapshots (report-snapshots change): plain settings, no upgrade step. The kill switch
    // defaults ON; config::snapshots_enabled() also treats "never saved" as on, and the whole layer
    // stays inert until its own tables exist (snapshot::available()).
    $retention->add(new admin_setting_configcheckbox(
        'local_datcursoheatmap/snapshotsenabled',
        get_string('setting:snapshotsenabled', 'local_datcursoheatmap'),
        get_string('setting:snapshotsenabled_desc', 'local_datcursoheatmap'),
        1
    ));

    $retention->add(new admin_setting_configtext(
        'local_datcursoheatmap/computeslots',
        get_string('setting:computeslots', 'local_datcursoheatmap'),
        get_string('setting:computeslots_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_COMPUTE_SLOTS,
        PARAM_INT
    ));

    $retention->add(new admin_setting_configtext(
        'local_datcursoheatmap/snapshotkeepdays',
        get_string('setting:snapshotkeepdays', 'local_datcursoheatmap'),
        get_string('setting:snapshotkeepdays_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_SNAPSHOT_KEEPDAYS,
        PARAM_INT
    ));

    if ($hastabs) {
        $settings->add_tab($retention);
    }

    // ---- Tab 4: Cohortes ----
    // Cohort thresholds (P1, spec/Cohorts): plain settings per DD15, no upgrade step required.
    $cohorts = $hastabs
        ? new admin_settingpage('local_datcursoheatmap_cohorts', get_string('setting:tab:cohorts', 'local_datcursoheatmap'))
        : $settings;

    $cohorts->add(new admin_setting_configtext(
        'local_datcursoheatmap/cohorthighpct',
        get_string('setting:cohorthighpct', 'local_datcursoheatmap'),
        get_string('setting:cohorthighpct_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_COHORT_HIGH_PCT,
        PARAM_INT
    ));

    $cohorts->add(new admin_setting_configtext(
        'local_datcursoheatmap/cohortriskpct',
        get_string('setting:cohortriskpct', 'local_datcursoheatmap'),
        get_string('setting:cohortriskpct_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_COHORT_RISK_PCT,
        PARAM_INT
    ));

    $cohorts->add(new admin_setting_configtext(
        'local_datcursoheatmap/mincohortsize',
        get_string('setting:mincohortsize', 'local_datcursoheatmap'),
        get_string('setting:mincohortsize_desc', 'local_datcursoheatmap'),
        \local_datcursoheatmap\local\config::DEFAULT_MIN_COHORT_SIZE,
        PARAM_INT
    ));

    if ($hastabs) {
        $settings->add_tab($cohorts);
    }

    // ---- Tab 5: Salud de datos (D15) ----
    // Site-admin only, deliberately not gated by 'local/datcursoheatmap:viewreport' since it
    // reports plugin-wide operational state, not any one course's data -- consistent with the
    // capability this tab's settings page (and the whole $hassiteconfig block) is already under.
    $health = $hastabs
        ? new admin_settingpage('local_datcursoheatmap_health', get_string('setting:tab:health', 'local_datcursoheatmap'))
        : $settings;

    if (!$hastabs) {
        $health->add(new admin_setting_heading(
            'local_datcursoheatmap/healthheading',
            get_string('setting:tab:health', 'local_datcursoheatmap'),
            ''
        ));
    }

    $health->add(new \local_datcursoheatmap\admin\setting_health(
        'local_datcursoheatmap/healthpanel',
        get_string('setting:tab:health', 'local_datcursoheatmap')
    ));

    if ($hastabs) {
        $settings->add_tab($health);
    }

    $ADMIN->add('localplugins', $settings);
}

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
 * Upgrade steps for DataCurso Heatmap.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Run every pending upgrade step for this plugin.
 *
 * Steps below 2026100400 need no action (no schema change). 2026100400 (institutional view) adds
 * the `local_datacurso_heatmap_catsnap` table, guarded by `table_exists()` so a fresh install
 * (which already has it from install.xml) and a retried upgrade both stay idempotent.
 *
 * @param int $oldversion The version the site is upgrading from.
 * @return bool Always true.
 */
function xmldb_local_datacurso_heatmap_upgrade(int $oldversion): bool {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026100400) {
        $table = new xmldb_table('local_datacurso_heatmap_catsnap');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('categoryid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null, 'id');
        $table->add_field('viewkey', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, null, 'categoryid');
        $table->add_field('variant', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null, 'viewkey');
        $table->add_field('windowstart', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null, 'variant');
        $table->add_field('windowend', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null, 'windowstart');
        $table->add_field('settingshash', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null, 'windowend');
        $table->add_field('payload', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null, 'settingshash');
        $table->add_field('builtat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null, 'payload');
        $table->add_field('buildms', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'builtat');
        $table->add_field('lastviewed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'buildms');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('categoryid', XMLDB_KEY_FOREIGN, ['categoryid'], 'course_categories', ['id']);

        $table->add_index('categoryid-viewkey-variant', XMLDB_INDEX_UNIQUE, ['categoryid', 'viewkey', 'variant']);
        $table->add_index('lastviewed', XMLDB_INDEX_NOTUNIQUE, ['lastviewed']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026100400, 'local', 'datacurso_heatmap');
    }

    return true;
}

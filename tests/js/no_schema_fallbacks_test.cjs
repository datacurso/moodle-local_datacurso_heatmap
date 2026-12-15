/* H16/R12: every table and column of this plugin ships in db/install.xml, so runtime checks for
   their existence (and the pre-upgrade fallbacks behind them) are unreachable code. Only the
   adoption of the former component, which works on another plugin's tables, may still check. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
// rows_table.php checks a TEMPORARY table it created itself before dropping it (PostgreSQL loses
// temporary tables on rollback while Moodle still lists them), not the plugin's schema.
const allowed = new Set(['classes/local/legacy_adoption.php', 'classes/local/rows_table.php']);

/**
 * Every PHP file under a directory, relative to the plugin root.
 *
 * @param {string} dir Directory relative to the plugin root.
 * @returns {string[]}
 */
const phpfiles = (dir) => fs.readdirSync(path.join(plugin, dir), {withFileTypes: true}).flatMap((entry) => {
    const relative = path.posix.join(dir, entry.name);
    if (entry.isDirectory()) {
        return phpfiles(relative);
    }
    return entry.name.endsWith('.php') ? [relative] : [];
});

test('no runtime schema-existence checks outside the legacy adoption', () => {
    const files = [...phpfiles('classes'), 'view.php', 'lib.php', 'health.php'];
    const offenders = files.filter((file) => !allowed.has(file))
        .filter((file) => /->(table_exists|field_exists|index_exists)\(/.test(fs.readFileSync(path.join(plugin, file), 'utf8')));
    assert.deepEqual(offenders, []);
});

test('no aggregation from raw logs as a pre-upgrade fallback', () => {
    const report = fs.readFileSync(path.join(plugin, 'classes/local/report.php'), 'utf8');
    assert.doesNotMatch(report, /_from_raw_logs\(/);
});

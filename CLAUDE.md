# DataCurso Heatmap (`local_datacurso_heatmap`)

Moodle local plugin. A tracker on activity pages records per-activity visit summaries (active
time and scroll depth, plus optional frustration signals) with canonical activity identifiers,
never screen coordinates. A cron aggregator merges them, together with the standard log's
course module views, into daily and hourly aggregates. Teachers read a course report with tabs
(course map, calendar, findings, comparison), downloads (Excel/PDF) and follow-up messages to
students; administrators get an institutional view by category.

## Scope

- This repository is only this plugin; its root is the plugin root.
- The component was renamed from `local_datcursoheatmap`. `classes/local/legacy_adoption.php`
  moves the old installation's tables, settings, capabilities and tasks during the upgrade.
  Never uninstall the old plugin from Moodle: that drops its tables before they can be adopted.

## Rules

- Moodle coding style, Moodle APIs, `$DB` with `{table}` names. Minimum Moodle 4.5
  (`2024100700`), supported up to 5.1. No APIs deprecated in 4.x (use the hooks API).
- Strict TDD: a failing test first.
- The schema lives only in `db/install.xml`; there is no `db/upgrade.php` and no upgrade steps.
  A schema change needs a `version.php` bump and a reinstall of the plugin (existing sites do
  not get schema changes on upgrade). Changes to capabilities, tasks, caches, messages, events
  or services need a `version.php` bump. Settings and language strings do not.
- Language strings go to both `lang/en` and `lang/es` (neutral Spanish); a test checks parity.
- AMD modules: edit `amd/src/*.js` and rebuild from the Moodle root with
  `npx grunt amd --root=local/datacurso_heatmap` (Node 22). Commit the `.min.js` together with
  its `.min.js.map`.
- Conventional commits, no AI attribution.

## Tests

- PHPUnit, one file at a time from the Moodle root:
  `vendor/bin/phpunit local/datacurso_heatmap/tests/<file>_test.php`
  (passing the directory prints "No tests executed").
- Node, from the plugin root: `node --test tests/js/*.cjs`.
- Entry points (`view.php`, `export.php`, `institutional*.php`) are executed in process by
  `tests/fixtures/endpoint_runner.php`. The browser reaches the server only through the web
  service functions in `classes/external/`.
- Behat features live in `tests/behat/` and need a Behat-enabled site with a browser.
- Code checks: moodle-plugin-ci `phpcs`, `phpdoc`, `phplint`, `validate`, `savepoints`,
  `mustache`.

## Development data

- `cli/seed_demo.php` (development sites only: requires developer debugging) creates demo
  students and realistic telemetry in one course; `--purge` removes everything it generated.
- `cli/` and `tools/` are left out of release archives (`.gitattributes`).

## Known gotchas

- Exclude `is_role_switched($courseid)` both when injecting the tracker and in the ingestor.
- `delete_course()` deletes the context before `course_deleted`: the observer uses `objectid`.
- Privacy `export_data()` overwrites: each page needs its own subpath.
- `groups_add_member()` returns `false` when the user is not enrolled (fixtures).

# DataCurso Heatmap

`local_datacurso_heatmap` shows teachers how students use the activities of a course. It records one summary per visit to an activity page (scroll depth, active time and, if you enable it, frustration clicks), combines them with the views Moodle already logs, and turns them into a course map, an hour-by-date calendar, a before/after comparison and a list of findings. Teachers see aggregates, and small groups are hidden. The one exception is the list of students who have not opened an activity yet, which editing teachers see when they send those students a follow-up message.

[Leer en español](README.es.md)

## Requirements

- Moodle 4.5 to 5.1.
- PHP: whatever your Moodle version supports, that is 8.1 to 8.3 on Moodle 4.5 and 8.2 to 8.4 on Moodle 5.0 and 5.1.
- MySQL, MariaDB or PostgreSQL, in the versions required by your Moodle release.
- Cron must run. Aggregation, retention, snapshots, the weekly summary and the institutional view all depend on scheduled tasks.
- The standard log store (`logstore_standard`) should be enabled. Reach and views come from it.

No other plugins are required.

Tested on Moodle 4.5 with PostgreSQL 14 and PHP 8.1, Moodle 5.0 with MySQL 8.4 and PHP 8.2, and Moodle 5.1 with PostgreSQL 16 and PHP 8.3 and with MariaDB 10.11 and PHP 8.4.

## Installation

Install from the ZIP in *Site administration > Plugins > Install plugins*. You can also unzip it by hand into `local/datacurso_heatmap` (on Moodle 5.1 that is `public/local/datacurso_heatmap`) and then run the upgrade from *Site administration > Notifications* or with `php admin/cli/upgrade.php`.

The plugin needs no API keys or external services.

## What gets collected

Tracking is on as soon as the plugin is installed. From that moment, every student enrolled in a course starts being tracked on activity pages. If you want to review the settings, set up consent or limit the plugin to some courses first, turn it off right after installing: *Site administration > Plugins > Local plugins > DataCurso Heatmap > General*, uncheck **Enable tracking**. While it is off, the tracker is not loaded and the server discards anything it receives.

The tracker runs only on an activity's own page (a page, quiz, forum and so on), not on the course page. It records:

- Scroll depth: the maximum percentage of the page the student scrolled to.
- Active time: seconds with the page visible and focused. Time stops counting after 30 seconds without interaction. Quizzes, lessons and H5P activities take their active time from Moodle's own durations instead: a finished quiz attempt, a completed lesson and an H5P attempt.
- Frustration clicks: a dead click is a click on something that looks clickable but does nothing, such as a link without a destination, a disabled button or an element shown with the pointer cursor; clicking plain text or an image without a link does not count. Three or more clicks on the same non-interactive element within one second count as one rage click, and the clicks of that burst do not also count as dead clicks. These are off by default. Enable them under **Tracked event types**. For each one the plugin stores only a coarse element category such as text, image, link or button.

Ordinary clicks are not recorded. It never records coordinates, keystrokes, typed text, page content or CSS selectors. It uses no cookies. A visit summary the site has not confirmed yet is kept in the browser's local storage for up to 7 days and sent on the next visit.

Views are not collected by the tracker. They are read from Moodle's standard log, so they also cover views logged before the plugin was installed, as far back as the log goes.

Only users who meet all of these are tracked: logged in and not a guest, actively enrolled in the course, holding `local/datacurso_heatmap:track`, not holding `local/datacurso_heatmap:viewreport`, and not using *Switch role to*. Teachers are never tracked.

Events are sent in batches every 60 seconds by default, and when the student leaves the page. Delivery is best effort. If the browser closes or the network drops, some events can be lost.

## Consent and privacy

Consent checking is optional and off by default. When it is off, every student who meets the conditions above is tracked. To turn it on you need the Policies admin tool (`tool_policy`) set as the site policy handler, and an optional policy for logged-in users with a current version.

The **Privacy** tab of the settings has two modes:

- **Requires authorization**: only students who accepted the chosen policy are tracked. Nobody is tracked until they accept.
- **Notice + objection**: every student is tracked unless they declined the policy. Students see the policy and can object at any time.

When a student declines or withdraws, their heatmap data is deleted by a background task. You can change that to keep existing data and only stop new tracking. When you first turn consent on, you also decide once what happens to the data collected before that point: keep it, or delete the data of the students who have not consented. Nothing is deleted until you make that choice.

The same tab links to a model consent notice and a DPIA template, in English and Spanish. They are templates, not legal advice.

Groups and grade levels with fewer students than the **Minimum group size** (5 by default) are not shown. This applies to the map, the grade level comparison, the calendar, the before/after comparison and the courses of the institutional view. With separate groups, teachers only see their own groups unless they have `moodle/site:accessallgroups`.

The plugin implements the Moodle Privacy API: data export and deletion work through the standard data requests.

## Capabilities

| Capability | Context | Default roles | What it allows |
|---|---|---|---|
| `local/datacurso_heatmap:track` | Course | Student | Being tracked. Custom student roles need it too. |
| `local/datacurso_heatmap:viewreport` | Course | Teacher, Editing teacher, Manager | Opening the course report and downloading it. |
| `local/datacurso_heatmap:intervene` | Course | Editing teacher, Manager | Sending a follow-up message to the students who have not opened an activity. |
| `local/datacurso_heatmap:viewinstitutional` | Category | Manager | Opening the institutional view of a category. |

The settings, the Data health tab and the model documents are for site administrators only.

Teachers open the report from the **DataCurso Heatmap** link in the course navigation.

## Settings

The settings page is in *Site administration > Plugins > Local plugins > DataCurso Heatmap* and has six tabs.

- **General**: the tracking switch, the tracked event types, how often the browser sends events (60 s), the idle timeout (30 s), a rate limit per user (600 events per minute), the weekly summary for teachers and the institutional view, each with its time budget, and the follow-up message limits: 200 recipients per message, 10 messages per teacher per course per day and 24 hours before the same activity can be targeted again.
- **Availability**: turn the heatmap on or off per course and per category. A course rule wins over its category rule. In a disabled course nothing is tracked and the report shows a notice. Existing data is kept.
- **Privacy**: consent, as described above.
- **Retention & performance**: raw events are kept 14 days and daily and hourly aggregates 365 days. Aggregates can never be kept for less time than raw events. This tab also has the aggregation batch size and time budget, report snapshots, how many report views can be calculated at the same time (2), and for how many days recently viewed courses are prepared in advance (14).
- **Grade levels**: the grade thresholds for the high grades level (80% of the course grade range and above) and the at-risk level (below 60%), and the minimum group size. The report filter is called "Grade level" so it is not confused with site cohorts.
- **Data health**: row counts, the last aggregation and purge runs, lag, backfill progress and warnings, for example when cron is not running.

## Scheduled tasks

| Task | Default schedule | What it does |
|---|---|---|
| Merge interaction data into daily aggregates | Every 15 minutes | Merges new events and new log views into the daily and hourly tables, closes the 7-day follow-up window of sent messages and prepares the report of courses viewed recently. |
| Delete expired heatmap data | Daily, between 03:00 and 04:00 | Deletes raw events older than the raw retention, only once they have been merged, and aggregates older than the aggregate retention. |
| Build the institutional view | Daily at 03:15 | Rebuilds the categories that a manager opened recently. |
| Weekly heatmap summary for teachers | Mondays, between 06:00 and 07:00 | Sends each teacher one notification with the main findings of the courses whose report they opened recently. Weeks without findings send nothing. |

Longer work continues in ad hoc tasks, and the **Refresh now** button in the report queues one aggregation run. Teachers can turn the weekly summary off in their notification preferences.

## The report

The course report has four tabs, each with its own filters:

- **Course map**: every section and activity coloured by reach, time, scroll depth or frustration. Frustration has its own red scale, where more colour means a worse result. Clicking an activity opens a detail panel.
- **Activity per hour**: active students per hour for each date, plus a daily trend. Hours before the oldest kept data are marked as outside the available period.
- **Before / after**: each activity in the current period against the previous or a custom period.
- **Findings**: rule-based observations such as cold activities, drops in a section, shallow reading, high frustration, gaps between grade levels and submissions made without viewing the material. Each one lists possible causes.

The report also has an AI analysis card. This release ships no AI provider, so the button shows a message saying the analysis is not available yet.

## Institutional view

Managers get an aggregated view per category, and a site-wide one in *Site administration > Reports > Institutional view*. It shows participation, mean reach, courses without activity, cold activities and a 30-day trend, then the subcategories and the courses of the category with their status.

It is built to avoid ranking people. Courses are listed by name only, can only be filtered by status, and a course with too few students shows its status without numbers. Reach counts enrolments, not people.

The view is built at night and the first time a category is opened. Only courses with tracking on and activity in the last 60 days are computed; the rest show their status (not tracked, out of period or no activity) without numbers, and courses with no activity do not count towards participation or mean reach. You can turn it off in the General tab.

## Exports

Every report tab has an Excel and a PDF download that matches the view on screen, with the filters that were applied. The institutional view has its own Excel and PDF export. Each download is logged as an event.

## Limits

- Daily figures are grouped by UTC day. On sites outside UTC, daily numbers near midnight can fall on the neighbouring day. The calendar uses hourly data and is exact in the teacher's time zone.
- Active time is an estimate. It is not attention, attendance or proof of learning.
- The data comes from the student's browser. Rate limits and server checks reduce abuse, but a student can still alter their own events.
- Frustration clicks are detected inside the page's main region (`#region-main`). Themes that remove that region get no frustration data.

## Upgrading

From 1.0.2 on, the plugin has no upgrade steps: its database tables are defined only at install time. A release that changes the tables, such as 1.0.2 itself, needs a reinstall: uninstall the plugin (this deletes its data), add the new folder and run the upgrade. Settings return to their defaults, so note them first. A release that does not change the tables installs over the previous one by replacing the folder and running the upgrade, keeping all data.

Versions before 0.7.0 used the component name `local_datcursoheatmap`. The new install finds the old data and adopts it: tables, settings, permissions, message preferences and tasks. Do it in this order:

1. Back up the database.
2. Delete the old folder `local/datcursoheatmap` (`public/local/datcursoheatmap` on Moodle 5.1). Do not uninstall the old plugin from Moodle, because that drops its tables.
3. Add the new folder `local/datacurso_heatmap`.
4. Run the upgrade.

The install stops without changing anything if the old folder is still there.

## Uninstalling

Uninstall from *Site administration > Plugins > Plugins overview*. Moodle drops the plugin's tables, so all heatmap data is deleted. Export anything you want to keep first. Messages already sent to students and teachers stay in their Moodle messages.

## Documentation

- [How it works](docs/how-it-works.md): views, metrics, privacy, consent, availability, exports, the weekly summary and follow-up messages, for administrators and teachers. [En español](docs/how-it-works.es.md).
- [Technical reference](docs/technical.md): data sources, data flow, tables, tasks, settings that affect load and measured resource use, for developers and sysadmins. [En español](docs/technical.es.md).

## License

GNU GPL v3 or later. See [LICENSE.txt](LICENSE.txt).

Copyright 2026 DataCurso.

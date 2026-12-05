# How DataCurso Heatmap works

This guide is for site administrators and teachers. It describes what version 1.0.2 shows, where the numbers come from and what it hides on purpose. The developer and sysadmin view is in [technical.md](technical.md).

[Leer en español](how-it-works.es.md)

## Contents

- [Where the data comes from](#where-the-data-comes-from)
- [Who counts as a student](#who-counts-as-a-student)
- [The course report](#the-course-report)
- [Metrics](#metrics)
- [Findings](#findings)
- [The institutional view](#the-institutional-view)
- [Privacy protections](#privacy-protections)
- [Consent](#consent)
- [Availability per course and category](#availability-per-course-and-category)
- [Exports](#exports)
- [The weekly summary](#the-weekly-summary)
- [Follow-up messages](#follow-up-messages)
- [What administrators configure](#what-administrators-configure)
- [When cron does not run](#when-cron-does-not-run)
- [Known limits](#known-limits)

## Where the data comes from

The plugin combines two sources.

1. **Its own tracker.** A small script runs in the student's browser on an activity's own page (a page, a quiz, a forum and so on). It is not loaded on the course page. It records one summary per visit: the deepest scroll position reached, active time and, if an administrator enables it, rage clicks and dead clicks. Ordinary clicks are not recorded. It never records page text, form contents, coordinates or the page's CSS selectors. It sends what it collected about once a minute, and again when the student leaves or hides the page.
2. **Moodle's standard log.** Every time a student opens an activity, Moodle writes a "course module viewed" entry in its standard log. The plugin reads those entries to count views. This part does not depend on the browser script.

A scheduled task merges both sources into daily and hourly totals every 15 minutes. The report is built from those totals, never from the raw visit summaries.

## Who counts as a student

The plugin calls this group the *trackable population* of a course. A user is in it when all of these are true:

- they have an active enrolment in the course,
- they hold `local/datacurso_heatmap:track` there (the student role has it by default),
- they do **not** hold `local/datacurso_heatmap:viewreport` there, so teachers and managers are never counted, even if they also have a student role,
- when consent is on, the consent rules allow them to be tracked (see [Consent](#consent)).

When a group is selected, only members of that group count. Every percentage in the report uses this population as its base.

## The course report

**Who sees it:** users with `local/datacurso_heatmap:viewreport` in the course. By default that is the non-editing teacher, the editing teacher and the manager. A link called **DataCurso Heatmap** appears in the course navigation when the heatmap is available for that course.

The report has four tabs. Each tab keeps its own period, group and grade level filters, so changing one tab does not change the others.

| Tab | Longest period | Default period |
|---|---|---|
| Course map | 180 days | Since the course started, capped at 180 days |
| Activity per hour | 31 days | Last 30 days |
| Before / after | 90 days per period | Last 30 days, compared with the period of the same length right before it |
| Findings | 180 days | Since the course started, capped at 180 days |

A longer period is shortened to the maximum, and the tab says so.

In a course with separate groups, a teacher without `moodle/site:accessallgroups` only sees their own groups. If they are in no group, the tabs show nothing instead of whole-course numbers.

The *grade level* filter has three values: all participants, high grades and at risk. It uses the course total in the gradebook. A student at or above 80% of the grade range is in the high grades level, and a student below 60% is at risk. Students in between, and students with no course total, are in neither. Both thresholds can be changed. The filter is unavailable when the course has no usable course total.

### Course map

The map shows the course sections and their activities, built from the course structure. A section that only holds items without a page of their own, such as labels, is left out. Hidden and restricted activities are shown with a marker. Each activity is coloured by the metric you pick: reach, time on task or scroll depth. Frustration is offered too, but only when some activity in the period has frustration data. The colour scale uses fixed limits, so the same colour means the same thing in every course and period:

| Metric | Limits between colours |
|---|---|
| Reach | 20%, 40%, 60%, 80% |
| Scroll depth | 20%, 40%, 60%, 80% |
| Time on task | 5, 15, 30, 60 minutes |
| Frustration | 0.5, 1, 2, 4 events per student |

The first step is always a real zero. An activity with no data at all is drawn with a separate pattern, and so is an activity with views but no measured time on the Time on task metric ("No data", never "0 min"). Reach, time and scroll depth go from dark green to deep orange. Frustration has its own light-to-dark red scale, because more frustration is a worse result: the more intense the red, the worse. The legend says so when Frustration is selected.

Clicking an activity opens a detail panel with its reach, average time, how many students have not opened it yet, a comparison between the high grades and at risk levels (only when both levels are large enough to show; when the course has no course total, it says there are no grade levels to compare), the trend against the period of the same length right before the map period, for a book its chapters, related findings and, for users who can send them, the follow-up message history and button.

### Activity per hour

One row per real date (up to 31) and one column per hour, in the viewer's own timezone. Each cell is the number of different students who were active in that hour. "Active" means the student had a tracker event or opened an activity in the standard log. Below the grid there is a daily trend of different active students. The grade level filter does not apply here, because the hourly totals do not keep per-student detail.

### Before / after

Compares the tab's period with a second period that must not overlap it. For each activity it shows views before and after, reach before and after, the change in reach and the average time per student with measured time. The change is given in percentage points and as a relative percentage, for example "from 75% to 35% (−40 points, −53%)"; the relative percentage is left out when the first value is 0. The indicators above the table show the average reach and the average time across activities, and how many activities lost 20 points of reach or more.

### Findings

A list of automatic observations about the period, grouped by severity. See [Findings](#findings).

### Freshness and the refresh button

The report shows "Data from ... ago". The age is counted from the older of two moments: when the oldest prepared view on the page was built, and when the merge task last completed a run. A view built today from totals that have not been merged for days therefore shows its real age. When no prepared view was used, the report shows "Updated ... ago", counted from the last run of the merge task. If the merge task has never run, it says "Data freshness unknown yet." The **Refresh now** button asks Moodle to run the merge task as soon as cron picks it up. It can be used once every 5 minutes per course.

Some views are prepared in advance. When a view is not ready yet, the tab shows "Calculating…" and loads by itself when the view is ready. While the tab waits, it checks every 5 seconds and tries to build one missing view itself on each check, so it does not depend on cron for that. After 36 checks (about 3 minutes) it stops and shows a message.

## Metrics

| Metric | What it measures | How it is calculated |
|---|---|---|
| Reach | How many students touched the activity | Students with at least one view in the standard log, or some recorded active time on that activity in the period, divided by the trackable population. Shown as a percentage and as "reached / population". |
| Time on task | How long students spent on it | Total recorded active seconds on the activity, divided by the number of students with measured time. With views but no measured time it shows "No data". |
| Scroll depth | How far down the page students got | The median of each student's deepest scroll in the period, over the students with a scroll reading. Scroll depth is how much of the page has been on screen, as a percentage of its height. A page shorter than the window counts as 100%. |
| Frustration | Clicks that seem to go nowhere | Rage clicks plus dead clicks on the activity, divided by the students with any signal on it, frustration included. Only when frustration tracking is on. |
| Views | How often the activity was opened | Number of "course module viewed" entries in the standard log. Used by the cold activity finding. |

How the tracker measures time and frustration:

- **Active time** only counts while the page is visible and the window has focus, and stops when the idle timeout (30 seconds by default, set by the administrator between 5 and 600) has passed since the student's last key press, pointer press, scroll or mouse movement. A single sending reports at most one hour of time.
- **Quizzes, lessons and H5P** take their active time from Moodle's own durations instead: a finished quiz attempt, a completed lesson and an H5P attempt, on the day they ended.
- **A book** keeps its active time and scroll depth per chapter. The book's own figures still cover the whole book, and its detail panel lists each visible chapter with how many students read it, their average time and the median of their deepest scroll.
- **Scroll depth** is the highest percentage of the page reached. It is sent only when it goes up.
- **Rage click:** three or more clicks within one second on the same element, inside the main content area, when that element is not interactive. A burst is reported once, and its clicks are not also counted as dead clicks.
- **Dead click:** a single click, inside the main content area, on an element that looks clickable (a link, button, form field, widget role or pointer cursor) but is not interactive (not a link with an address, an enabled button or form field, a label, a summary, an element with a button, link, tab or menu item role, an element with an onclick attribute or a non-negative tabindex).

For rage and dead clicks only a coarse element type is stored, one of: link, button, image, media, heading, text, form field, embed, other.

## Findings

Every rule only uses aggregated totals. Thresholds are fixed in the code. A rule is skipped when there are fewer students than the minimum group size.

| Finding | When it appears |
|---|---|
| Cold activity | An activity's views are at or below 25% of the median views of the course's activities. Needs at least two activities and a median above zero. |
| Section drop | A section's reach falls 40 percentage points or more compared with the period of the same length right before. |
| Grade level gap | On an activity, the at risk level's average time is at or below half of the high grades level's. Both levels need at least the minimum number of reached students on that activity. |
| Shallow reading | On a page or book, the median of each student's deepest scroll is below 40%. Only students with a real scroll reading count, and there must be at least the minimum number of them. |
| High frustration | On an activity, the average of rage plus dead clicks per student is 3 or more. |
| Submitted without material | On an assignment or quiz, 30% or more of the students who submitted for the first time in the period had not viewed any of the material (a visible file, page, URL, book or folder without access restrictions) placed before it in the same section, by the UTC day of their first submission. Only in courses laid out in sections. |
| Before/after trend | An activity's reach changes by 20 percentage points or more between the two periods of the Before / after tab. Shown in the Findings tab. |

Severity is high, warning or information. It depends on how far the value is from the threshold, measured against the threshold itself. The wording only states measured facts.

## The institutional view

**Who sees it:** users with `local/datacurso_heatmap:viewinstitutional`. By default only the manager role has it. It is checked in each category, and the whole-site page is checked at site level. Category pages are linked from the category's own navigation. The whole-site page is under *Site administration > Reports*.

For a category and everything below it, the view shows:

- how many courses are in each status,
- participation: active students as a share of the trackable population, over the courses that can be counted,
- mean reach: the average, over those courses, of each course's share of students who were active,
- courses without activity, and cold activities with their share of all activities and a breakdown by activity type,
- a 30-day trend against the previous 30 days, for courses present in both periods, plus how many courses entered and left,
- the subcategories (20 per page) and the category's own courses (50 per page) as Moodle report tables (Report Builder system reports), sorted by name only, with filters by name and, for courses, by status. The figures are stored as JSON, so no column other than the name can be sorted, which also keeps the view from ranking courses.

Each course gets one status per 30-day window, the first that applies:

| Status | Meaning |
|---|---|
| Not tracked | The heatmap is not available for the course |
| Out of period | The course is hidden, starts after the window or ended before it |
| Privacy | Fewer students than the minimum, because consent left some out |
| No students | No trackable students |
| Few students | Fewer students than the minimum |
| No activity | Enough students, none of them active |
| Active | Enough students, at least one active |

Only "No activity" and "Active" courses add numbers to the totals. When the totals cover fewer students than the minimum, the figures are replaced by "Too little data". No teacher or student names appear anywhere in this view.

The page never calculates anything when it is opened. The data is rebuilt every night at 03:15, server time, for categories that someone opened in the last 14 days (the *Snapshot prebuild window* setting), or for every category once someone opened the whole-site page in that time. The first time a category is opened, the page queues a build and shows "Calculating…" until it is done.

The page shows "Updated ... ago", counted from the older of two moments: when the category's figures were built, and when the merge task last completed a run. While the figures are being prepared, or if the merge task has never run, it says "Data freshness unknown yet."

## Privacy protections

### Minimum group size

The minimum group size (default 5) is a floor below which the plugin shows no numbers for a group of students. What happens below it:

- **Course map:** the whole map is hidden for that period, group or grade level, with the message "Fewer than N contributing students: data hidden to protect their privacy."
- **High grades and at risk levels:** selecting a level with fewer members than the minimum shows that same message instead of the map, and the detail panel does not compare the two levels.
- **Calendar and daily trend:** hidden.
- **Findings:** the rule is skipped (each rule checks its own count, see the table above).
- **Institutional view:** the course keeps its status but adds no numbers, and small totals show "Too little data".

### Teachers do see names in one place

The follow-up message window lists the students, by name, who have not opened the selected activity in the chosen period. Only users with `local/datacurso_heatmap:intervene` can open it (editing teachers and managers by default). This list is **not** limited by the minimum group size. It is the only place where the plugin shows individual students. The detail panel also shows how many students have not opened the activity.

### What is not stored

The tracker sends no user id (the server takes it from the session), no page text, no form values, no coordinates and no CSS selectors. If an older version of the tracker still sends a selector, the server checks it and discards it; nothing taken from the page is stored. Reports, snapshots, hourly totals and the institutional view keep no user ids.

## Consent

Consent is **off** by default. An administrator turns it on in the **Privacy** tab of the plugin settings and picks a policy from Moodle's policies tool (`tool_policy`). A **Manage policies** link under the picker opens Moodle's policy administration. The plugin reads each student's answer to the current version of that policy.

| Mode | Who is tracked |
|---|---|
| Requires authorization | Only students who accepted the policy |
| Notice + objection | Everyone except students who declined it |

If the policy cannot be read (the policies tool is missing, no policy is picked, the policy was deleted or has no current version), "Requires authorization" tracks nobody and "Notice + objection" tracks everybody. The Privacy tab shows the state of the chosen policy and warns when something is wrong, for example when the policy is not optional or the site does not use the policies tool as its policy handler.

For a student who may not be tracked: the tracker is not loaded, anything sent is rejected, their records are left out of the merge and they are not counted in the population.

Every tab shows a note under the filters with how many students are not included and why, for example "6 students are not included because they objected to the tracking" ("One student is not included..." when there is only one), or "Fewer than N students..." when the number is below the minimum group size. When so few students remain that the report shows no figures, the note says so on every tab. The note is also added to exports.

**Withdrawal.** When a student declines or revokes the chosen policy, a background task runs on the next cron. By default it deletes, in every course, the data recorded about that student: their visit summaries, their daily totals and the follow-up rows that name them as a recipient. Follow-up messages they sent as a teacher are kept and still name them as sender, because the consent policy is about being tracked. If the administrator chose to keep data on withdrawal, the data stays, the student is no longer counted and the course's prepared views are discarded.

**Data collected before consent was turned on.** The administrator decides once whether to keep it or delete it. Deleting runs in the background, course by course, and only when the policy is in a valid state.

The Privacy tab also links to a model consent notice and a DPIA template, in English and Spanish, that administrators can read and download. They are templates, not legal advice.

## Availability per course and category

In the **Availability** tab an administrator can limit the plugin to some courses. There are two settings, one for courses and one for categories, each a standard Moodle drop-down list with three modes:

- **All courses** / **All categories** (default): no restriction.
- **Hide in selected courses** / **categories**: off in the listed ones.
- **Show only in selected courses** / **categories**: on only in the listed ones.

Rules:

- A category includes all its subcategories.
- When a course is listed in the course setting, the course setting decides, whatever the category setting says.
- Each setting keeps at most 500 ids. "Show only in selected" with an empty list cannot be saved, and an empty list always behaves as "All".
- The tab shows a live summary of the effect.

In a course where the heatmap is off: the tracker is not loaded, anything sent is rejected, standard log views are no longer merged, the navigation link disappears, the report shows a notice (with a link to the Availability tab of the settings for administrators), follow-up messages and refresh are refused, no views are prepared in advance, the weekly summary skips it and the institutional view shows it as "Not tracked". Data already recorded is kept. Activity from the time the course was off is not recovered when it is turned back on.

## Exports

Each tab of the course report can be downloaded as Excel (`.xlsx`) or PDF, with the same filters as the screen. The Excel file is one sheet with the main table first and the other tables below it; the PDF titles and table headers use the site theme's colour. Both include the report details: the period, group, grade level, data age (the same text as the status card), the minimum group size, the consent note when there is one, the name of the user who exported it and the date. A download never calculates anything: if a view is still being prepared, you go back to the report with a message to try again shortly. Each download is logged as a `report_exported` event.

The institutional view can also be downloaded as Excel or PDF, for the category being viewed or the whole site, under the same permission. The Excel sheet starts with the courses of the category (the subcategories when it has no courses of its own, as the whole site) and the PDF runs from the summary to the detail on as few pages as it needs, leaving out empty sections. It is logged as an `institutional_exported` event. The courses table also offers Moodle's own table download (CSV, Excel and other formats); that download is not logged as `institutional_exported`.

## The weekly summary

Every Monday at 06:xx, server time (the minute is picked at random when the task is installed), the plugin prepares one message per teacher.

- It covers courses whose report someone opened in the last 14 days (the *Snapshot prebuild window* setting), where the teacher holds `viewreport` and has an active enrolment. In a separate groups course the teacher also needs `moodle/site:accessallgroups`.
- For each course it lists the top 3 findings of the last 7 days, most severe first, for up to 20 recent courses that have findings. The rest is summarized as "+N more".
- A course whose last 7 days view is not ready is skipped that week. The summary never calculates views itself.
- No message is sent when there are no findings. Each teacher gets at most one per ISO week.
- It is sent through Moodle messaging as "Weekly summary of heatmap findings". Teachers can turn it off in their notification preferences. Administrators can turn it off for everyone in the plugin settings or in Moodle's notification settings.

## Follow-up messages

From the detail panel of an activity, a user with `local/datacurso_heatmap:intervene` can message the students who have not opened it in the chosen period.

- The window lists those students by name, all checked. The teacher can uncheck some and edit the subject and text.
- On sending, the server builds the list again from current data and only sends to students who are still on it. A changed request cannot add other students.
- Limits: at most 200 recipients per message, at most 10 messages per teacher per course in any 24 hours, and the same activity cannot be targeted again for 24 hours. The three limits can be changed in the **General** tab of the plugin settings.
- Messages go through Moodle messaging as "Teacher follow-up intervention", by default as a notification and by email.
- For 7 days the plugin watches whether each recipient comes back to the course; only returns within those 7 days count. After that it keeps only "N contacted, M came back" and deletes the per-student follow-up rows. That history is visible next to the button.
- Each sending is logged as an `intervention_sent` event, with the number of recipients but not their names.
- The stored record of a sending holds the activity, the rule, the date window and group, the sender and the counts. It does not store the subject or the text. When a course's data is erased with Moodle's privacy tools, these records stay with their counts and the sender is removed. The same happens to a teacher's own records when that teacher's data is erased.

## What administrators configure

All settings are in *Site administration > Plugins > Local plugins > DataCurso Heatmap*.

| Tab | Setting | Default |
|---|---|---|
| General | Enable tracking | On |
| General | Tracked event types (Scroll depth, Active time, Frustration) | Scroll depth and active time on, frustration off |
| General | Client flush interval | 60 seconds (5 to 300) |
| General | Idle timeout | 30 seconds (5 to 600) |
| General | Rate limit (events per user per minute) | 600 (60 to 10000) |
| General | Weekly summary for teachers | On |
| General | Weekly summary time budget | 60 seconds (10 to 300) |
| General | Enable the institutional view | On |
| General | Institutional build batch size | 50 courses (1 to 1000) |
| General | Institutional build time budget | 60 seconds (10 to 300) |
| General | Follow-up message limits: recipients per message, messages per teacher per course per day, wait before the same activity again | 200, 10, 24 hours |
| Availability | Availability by course, Availability by category | All courses, all categories |
| Privacy | Enable consent tracking | Off |
| Privacy | Legal basis mode | Requires authorization |
| Privacy | Privacy policy | None |
| Privacy | Delete data when consent is withdrawn | Delete |
| Privacy | Existing data | Not decided |
| Retention & performance | Retention period (raw events) | 14 days (1 to 3650) |
| Retention & performance | Aggregate retention | 365 days (1 to 3650, never below the raw retention) |
| Retention & performance | Aggregation batch size | 50000 rows (1000 to 200000) |
| Retention & performance | Aggregation time budget | 120 seconds (10 to 300) |
| Retention & performance | Enable report snapshots | On |
| Retention & performance | On-demand compute slots | 2 (1 to 8) |
| Retention & performance | Snapshot prebuild window | 14 days (1 to 365) |
| Grade levels | High grades threshold | 80% |
| Grade levels | At-risk threshold | 60% |
| Grade levels | Minimum group size | 5 (1 to 1000) |
| Data health | Panel with the last merge run, lag, row counts and warnings | - |

Tracking is on as soon as the plugin is installed. If you want to set up consent or availability first, turn **Enable tracking** off right after installing. While it is off, the tracker is not loaded and the server ignores what it receives.

Capabilities and their default roles:

| Capability | What it allows | Default roles |
|---|---|---|
| `local/datacurso_heatmap:track` | Being tracked | Student |
| `local/datacurso_heatmap:viewreport` | Course report, weekly summary | Non-editing teacher, editing teacher, manager |
| `local/datacurso_heatmap:intervene` | Follow-up messages and the list of students who have not opened an activity | Editing teacher, manager |
| `local/datacurso_heatmap:viewinstitutional` | Institutional view and its export | Manager |

## When cron does not run

Almost everything after the visit depends on Moodle's scheduled tasks. If cron stops:

- The tracker keeps sending and the server keeps storing raw events.
- Nothing new reaches the report, because the merge task does not run. The report keeps showing the data merged up to the last run. Its "Data from ... ago" text is never newer than that last run, so the age it shows keeps growing. The **Data health** tab also shows when the merge last ran.
- The **Refresh now** button queues a task that also needs cron.
- Views that are missing are still built when a teacher opens or waits on a tab. Views that are out of date keep being shown with their age, because their rebuild runs in the background. The exception is a view built under a different minimum group size or different consent settings: it is never shown, and is built again like a missing view.
- Raw events are never deleted, so the raw events table keeps growing. The retention task also needs cron, and it only deletes events that the merge has already processed.
- No weekly summary is sent, the institutional view is not rebuilt (a category opened for the first time stays on "Calculating…"), follow-up windows are not closed and consent withdrawals are not acted on.
- The **Data health** tab warns "The aggregation task is not running" when the merge task has never run, or its last run is more than 30 minutes old. It also warns when an administrator disabled the merge task.

## Known limits

- **Days are UTC days.** Daily totals are stored per UTC day. The edges of a period chosen in another timezone are rounded to whole UTC days, and the daily trend is labelled by UTC date. Activity per hour is the exception: it uses hourly totals and shows them in the viewer's timezone.
- **Only activity pages are tracked.** The tracker is added only to pages whose page type starts with `mod-` and that belong to an activity. The course page, the dashboard and other pages are not tracked.
- **No JavaScript, no tracker signals.** If JavaScript is off or the script is blocked, there are no time, scroll or frustration data for that student. Views still come from Moodle's standard log, so reach still counts them.
- **Views need the standard log.** If `logstore_standard` is disabled, views are not recorded and the report says the data is partial.
- **Not inside frames.** The tracker does not start when the activity page is loaded inside an iframe.
- **One tracker per page.** Each open activity page runs its own tracker and sends on its own.

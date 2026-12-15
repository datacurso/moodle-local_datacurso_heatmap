# DataCurso Heatmap

`local_datacurso_heatmap` shows teachers how students use the activities of a course. It records one summary per visit to an activity page (scroll depth, active time and, if you enable it, frustration clicks), combines them with the views Moodle already logs, and turns them into a summary of the course, a course map, an activity-per-hour view, a before/after comparison and a list of findings. Teachers see aggregates, and small groups are hidden. The one exception is the list of students who have not opened an activity yet, which editing teachers see when they send those students a follow-up message.

[Leer en español](README.es.md)

## Contents

- [Prerequisites](#prerequisites)
- [Installation by uploading the ZIP file](#installation-by-uploading-the-zip-file)
- [Manual installation](#manual-installation)
- [Post-installation steps](#post-installation-steps)
- [Upgrading from an earlier version](#upgrading-from-an-earlier-version)
- [Configuration](#configuration)
  - [Open the settings page](#open-the-settings-page)
  - [General tab](#general-tab)
  - [Availability tab](#availability-tab)
  - [Privacy tab (consent)](#privacy-tab-consent)
  - [Retention & performance tab](#retention--performance-tab)
  - [Grade levels tab](#grade-levels-tab)
  - [AI analysis tab](#ai-analysis-tab)
  - [Data health tab](#data-health-tab)
  - [Capabilities](#capabilities)
- [Using the plugin](#using-the-plugin)
  - [Open the course report](#open-the-course-report)
  - [Filters](#filters)
  - [Summary](#summary)
  - [Reading the charts](#reading-the-charts)
  - [Course map](#course-map)
  - [Activity detail panel](#activity-detail-panel)
  - [Follow-up messages](#follow-up-messages)
  - [Activity per hour](#activity-per-hour)
  - [Before / after](#before--after)
  - [Findings](#findings)
  - [Downloads (Excel and PDF)](#downloads-excel-and-pdf)
  - [Course story (PDF and Excel)](#course-story-pdf-and-excel)
  - [Refresh now](#refresh-now)
  - [Institutional view](#institutional-view)
  - [AI analysis with Jedomi](#ai-analysis-with-jedomi)
  - [Weekly summary for teachers](#weekly-summary-for-teachers)
  - [What students experience](#what-students-experience)
- [What gets collected](#what-gets-collected)
  - [Privacy and AI](#privacy-and-ai)
  - [Export and deletion](#export-and-deletion)
- [Scheduled tasks](#scheduled-tasks)
- [Limits](#limits)
- [Uninstalling](#uninstalling)
- [Further documentation](#further-documentation)
- [License](#license)

## Prerequisites

1. Moodle 4.5 to 5.1 (`version.php` requires Moodle 4.5, build 2024100700, and declares support up to 5.1).
2. PHP: whatever your Moodle version supports, that is 8.1 to 8.3 on Moodle 4.5 and 8.2 to 8.4 on Moodle 5.0 and 5.1.
3. MySQL, MariaDB or PostgreSQL, in the versions required by your Moodle release. The plugin only uses Moodle's database API and has no database-specific code, so there are no known database limitations.
4. Cron must run. Aggregation, retention, report snapshots, the weekly summary and the institutional view all depend on scheduled tasks. See [Scheduled tasks](#scheduled-tasks).
5. The standard log store (`logstore_standard`) should be enabled in *Site administration > Plugins > Logging > Manage log stores*. Reach and views come from it; without it the report says the data is partial.
6. Optional, only if you want consent checking: the Policies admin tool (`tool_policy`) set as the site policy handler, with an optional policy for logged-in users. See [Privacy tab (consent)](#privacy-tab-consent).

No other plugins, API keys or external services are required. The optional AI analysis needs Jedomi (`local_jedomi`); see [AI analysis with Jedomi](#ai-analysis-with-jedomi).

Jedomi is a separate plugin and is not declared as a dependency: Heatmap installs and works the same without it, and Heatmap itself needs no credentials. Jedomi in turn needs the Datacurso AI Provider plugin (`aiprovider_datacurso`) and an AI service configured in Jedomi: either the Datacurso AI service, with a license key set in the provider's settings, or a custom OpenAI-compatible endpoint with your own API key. How to obtain and set those credentials is explained in the READMEs of Jedomi and of the Datacurso AI Provider.

Tested on Moodle 4.5 with PostgreSQL 14 and PHP 8.1, Moodle 5.0 with MySQL 8.4 and PHP 8.2, and Moodle 5.1 with PostgreSQL 16 and PHP 8.3 and with MariaDB 10.11 and PHP 8.4.

## Installation by uploading the ZIP file

1. Log in to your Moodle site as an administrator and go to *Site administration > Plugins > Install plugins*.
2. Click **Choose a file...** (1), select the plugin ZIP file (it must contain a single `datacurso_heatmap` folder) and click **Install plugin from the ZIP file** (2). You are only asked for extra details if the plugin type is not detected automatically.

   ![Install plugin from ZIP file](__docs/images/install-plugins.png)

3. Check the plugin validation report and click **Continue** until the installation finishes.
4. Moodle shows the plugin settings at the end of the installation. You can save them as they are and review them later (see [Configuration](#configuration)).

> **Tracking starts right after installation.** If you want to set up consent or limit the plugin to some courses first, turn **Enable tracking** off as soon as the installation finishes (see [General tab](#general-tab)).

## Manual installation

1. Unzip the plugin and copy the `datacurso_heatmap` folder to:
   - Moodle 4.5 and 5.0: `{your/moodle/dirroot}/local/datacurso_heatmap`
   - Moodle 5.1: `{your/moodle/dirroot}/public/local/datacurso_heatmap` (5.1 moved the web root to `public/`)

   The folder must be named exactly `datacurso_heatmap` and contain `version.php` directly.
2. Log in as an administrator and go to *Site administration > Notifications* to complete the installation.

   Alternatively, run this from the Moodle root to complete the installation from the command line:

   ```bash
   php admin/cli/upgrade.php
   ```

## Post-installation steps

There are no required post-installation steps. Two things to check after either installation method:

1. **Tracking starts right after installation.** If you want to set up consent or limit the plugin to some courses first, turn **Enable tracking** off in the [General tab](#general-tab) before students use the site.
2. **Cron must be running.** The report, the weekly summary and the institutional view are built by scheduled tasks (see [Scheduled tasks](#scheduled-tasks)).

## Upgrading from an earlier version

From 1.0.2 on, the plugin has no upgrade steps: its database tables are defined only at install time.

- **A version that changes the tables, such as 1.0.2 itself, needs a reinstall, even when the release number stays the same.** Uninstall the previous version first (see [Uninstalling](#uninstalling); this deletes its data), then install the new one by ZIP or by hand. Settings return to their defaults, so note them down before uninstalling. Export any report you want to keep.
- **A version that does not change the tables** installs over the previous one: replace the folder and run the upgrade. All data is kept.

Versions before 0.7.0 used the component name `local_datcursoheatmap`. The new install finds the old data and adopts it: tables, settings, permissions, message preferences and tasks. Do it in this order:

1. Back up the database.
2. Delete the old folder `local/datcursoheatmap` (`public/local/datcursoheatmap` on Moodle 5.1). Do not uninstall the old plugin from Moodle, because that drops its tables.
3. Add the new folder `local/datacurso_heatmap`.
4. Run the upgrade.

The install stops without changing anything if the old folder is still there.

## Configuration

All settings are on one page with seven tabs. Only site administrators can open it.

### Open the settings page

1. Go to *Site administration > Plugins*.
2. In the **Local plugins** block, click **DataCurso Heatmap**.

   ![DataCurso Heatmap in the Local plugins list](__docs/images/local-plugins-list.png)

3. The settings page opens on the **General** tab. All tabs belong to one form: the **Save changes** button at the bottom saves every tab at once, so you can change several tabs and save once.

### General tab

Path: *Site administration > Plugins > Local plugins > DataCurso Heatmap > General*.

**Tracking**

1. Click the **General** tab (1).
2. **Enable tracking** (2): turns tracking on or off for the whole site. It is on after installation. When it is off, the tracker is not loaded and the server drops anything it receives.
3. **Tracked event types** (3): check what the tracker records. *Scroll depth* and *Active time* are on by default. *Frustration (rage/dead clicks)* is off by default; check it to detect clicks that seem to go nowhere.
4. Adjust, if needed:
   - **Client flush interval (seconds)**: how often the browser sends what it measured while the page stays open. Default 60, from 5 to 300.
   - **Idle timeout (seconds)**: seconds without interaction after which active time stops counting. Default 30, from 5 to 600.
   - **Rate limit (events per user per minute)**: enforced on the server. Default 600, from 60 to 10000.

   ![General tab: tracking settings](__docs/images/settings-general-tracking.png)

**Weekly summary and follow-up messages**

5. **Weekly summary for teachers** (1): sends each teacher one weekly notification with the main findings of the courses they can view the report in. A course is included only when someone opened its report recently and it has findings in the last 7 days; a teacher with no such course gets nothing. On by default. **Weekly summary time budget (seconds)** limits one run (default 60, from 10 to 300).
6. Follow-up message limits (2), used by the [follow-up messages](#follow-up-messages):
   - **Follow-up messages: recipients per message**: default 200, from 1 to 5000.
   - **Follow-up messages: wait before another message about the same activity**: default 1 day (24 hours), from 5 minutes to 30 days.
   - **Follow-up messages: messages per teacher and course in 24 hours**: default 10, from 1 to 500.

   ![General tab: weekly summary and follow-up limits](__docs/images/settings-general-digest-followup.png)

**Institutional view**

7. **Enable the institutional view** (1): turns the [institutional view](#institutional-view) on or off: its page, the category navigation link and the nightly build. On by default. **Institutional build batch size (courses)** (default 50, from 1 to 1000) and **Institutional build time budget (seconds)** (default 60, from 10 to 300) control the size of each build run.
8. Click **Save changes** (2).

   ![General tab: institutional view and Save changes](__docs/images/settings-general-institutional.png)

### Availability tab

Use it to limit the plugin to some courses or categories. By default it is on everywhere. Each setting is a standard Moodle settings row: a drop-down list, a description that says what each option does, and the default value under it.

1. Click the **Availability** tab (1).
2. In **Availability by course** (2), choose one mode in the list:
   - **All courses** (default): no restriction.
   - **Hide in selected courses**: off only in the courses you pick.
   - **Show only in selected courses**: on only in the courses you pick.

   When you choose one of the last two, a course picker appears under the list. Type part of a course name and select it.
3. In **Availability by category** (3), choose the same kind of mode for categories. A category includes all its subcategories.
4. Read **Current effect** at the bottom: it summarises what your choice does before you save, followed by what disabling a course or category means.
5. Click **Save changes**.

![Availability tab](__docs/images/settings-availability.png)

Rules:

- When a course is listed in **Availability by course**, that setting decides, whatever **Availability by category** says.
- Each picker keeps at most 500 entries. "Show only in selected" with an empty list cannot be saved.
- In a disabled course the tracker is not loaded, the navigation link disappears, the report shows a notice, follow-up messages and refresh are refused, the weekly summary skips it and the institutional view shows it as "Not tracked". Data already recorded is kept, but activity from the time the course was off is not recovered.

**Example:** to try the plugin in two pilot courses only, choose **Show only in selected courses**, pick the two courses and save. Leave **Availability by category** on **All categories**.

### Privacy tab (consent)

Consent checking is optional and **off** by default. While it is off, every student who can be tracked is tracked. To turn it on you need the Policies admin tool (`tool_policy`) set as the site policy handler (*Site administration > Users > Privacy and policies > Policy settings*, **Site policy handler** = *Policies*) and an optional policy for logged-in users with a current version.

1. Click the **Privacy** tab (1). The top of the tab shows the current state and warns about anything missing, for example when the site policy handler is not `tool_policy`. It also links to a **Model consent notice** and a **DPIA template** (see below).
Every setting of this tab is a standard Moodle settings row with a drop-down list; its description says what each option does and the default is shown under it. The state and data-health notices keep Moodle's own alert colours.

2. **Enable consent tracking** (2): choose **On** to start checking consent, or leave **Off** (default).
3. **Legal basis mode** (3):
   - **Requires authorization**: only students who accepted the chosen policy are tracked. Nobody is tracked until they accept.
   - **Notice + objection**: every student is tracked unless they declined the policy. Moodle shows the policy at login and students can object at any time.
4. **Privacy policy** (4): pick the optional policy that serves as the legal basis. Only current-version, optional policies for logged-in users are listed. **Manage policies** opens Moodle's policy administration.
5. **Where consent is required** (5): **Whole site** (default), or **Selected courses and categories** (see below).
6. **Delete data when consent is withdrawn** (6):
   - **Delete** (default): when a student declines or withdraws, a background task deletes their heatmap data.
   - **Keep**: existing data stays, but the student is no longer counted in the reports and no new activity is recorded.
7. **Existing data** (7): a one-time decision about data collected before consent was turned on. It starts on **Not decided yet** (default); choose **Keep existing data**, or **Delete existing data** of the students who have not consented. Deleting requires ticking the confirmation checkbox under the list, which shows how many students are affected. Nothing is deleted until you choose. Once the decision is applied, the list is disabled and shows the date.
8. Click **Save changes**.

**Where consent is required.** Choose where the single policy applies:

- **Whole site** (default): every course asks for consent, as described above.
- **Selected courses and categories**: only the chosen courses, and the courses of the chosen categories and their subcategories, ask for consent. Pick courses, categories or both (at most 500 of each); saving this option with nothing chosen is refused, and if the selection ends up empty (for example because the chosen courses were deleted) the plugin applies consent to the whole site.

Courses outside the selection track students without asking, exactly as if consent were off; their reports show no consent note and a withdrawal does not touch their data. Moving a course to another category can bring it into the selection or take it out, and that change applies at once. A course that comes into the selection through a selected category reopens the **Existing data** decision; a course that leaves it is tracked without asking from then on. Moving a whole category under a selected one, or out of it, does the same for all its courses. Deleting a selected course or category removes it from the selection, and deleting the last selected item returns consent to the whole site and reopens the decision. Widening the selection, going back to the whole site, or turning consent on again reopens the **Existing data** decision, which then counts only the students of courses inside the selection. Courses that leave the selection keep their data.

![Privacy tab](__docs/images/settings-privacy.png)

The model documents open inside Moodle and can be downloaded, in English and Spanish. They are templates, not legal advice.

![Model consent notice](__docs/images/consent-notice-document.png)

If the policy cannot be read (the policies tool is missing, no policy is picked, or the policy has no current version), "Requires authorization" tracks nobody and "Notice + objection" tracks everybody. What students see is described in [What students experience](#what-students-experience).

**How the notice reaches students.** The plugin shows no notice of its own: Moodle presents the site policy. It appears at login and, while the student has not answered it, Moodle sends them to the policy from any page, every course included, even when consent is required only in some courses. Once they accept or decline, it does not appear again until a new version of the policy is published.

### Retention & performance tab

1. Click the **Retention & performance** tab (1).
2. **Retention period (days)** (2): how long raw events are kept. Default 14, from 1 to 3650. Raw events are deleted only after they have been merged. Raising it above the aggregate retention raises that one too.
3. **Aggregate retention (days)** (3): how long daily and hourly aggregates are kept. Default 365. It can never be lower than the raw retention.
4. **Enable report snapshots** (4): prepares report views in advance so tabs open fast. On by default.
5. Adjust, if needed:
   - **Cleanup time limit**: the longest time one run of the cleanup task spends deleting old data. When the time is up, the run stops and the next run continues where it left off. Default 5 minutes, from 1 minute to 1 hour; any other value uses 5 minutes.
   - **Aggregation batch size (rows)**: default 50000, from 1000 to 200000.
   - **Aggregation time budget (seconds)**: default 120, from 10 to 300.
   - **On-demand compute slots**: how many report views can be calculated at the same time. Default 2, from 1 to 8.
   - **Snapshot prebuild window (days)**: for how many days recently viewed courses (and categories of the institutional view) are prepared in advance. Default 14, from 1 to 365.
6. Click **Save changes**.

![Retention & performance tab](__docs/images/settings-retention.png)

### Grade levels tab

The report's **Grade level** filter splits students by their course total in the gradebook. It is called "grade level" so it is not confused with site cohorts.

1. Click the **Grade levels** tab (1).
2. **High grades threshold (%)** (2): students at or above this percentage of the course grade range are in the *High grades* level. Default 80, from 0 to 100.
3. **At-risk threshold (%)** (3): students below this percentage are *At risk*. Default 60, from 0 to 100. Students in between, and students without a course total, are in neither level.
4. **Minimum group size** (4): groups and grade levels with fewer students than this are not shown, to protect privacy. Default 5, from 1 to 1000. It applies to the map, the grade level comparison, the calendar, the before/after comparison, the findings, the courses of the institutional view and the figures sent to the AI assistant (see [How the functions answer](#how-the-functions-answer)).
5. Click **Save changes**.

![Grade levels tab](__docs/images/settings-grade-levels.png)

### AI analysis tab

The report can be analysed with the site's AI assistant, Jedomi (`local_jedomi`), when it is installed. The plugin works the same without it.

1. Click the **AI analysis** tab (1).
2. **Suggested prompt** (2): the question the **Ask Jedomi** button suggests. The report adds the tab and the filters on screen, and the teacher can change the text before sending it. The field starts with the default text; clear it to use the default text in each user's language.
3. Click **Save changes** (3).

![AI analysis tab](__docs/images/settings-ai.png)

There are no switches to turn the AI analysis on or off: Jedomi reaches the plugin only through its web service functions, which Moodle protects with the report capabilities (`viewreport`, `viewinstitutional`), the context of the course or category and the availability rule of the plugin. The **Ask Jedomi** button appears in a course report when the user can view the report and Jedomi offers its chat on the page (see [Turn it on](#turn-it-on)); the plugin does not depend on Jedomi to work.

### Data health tab

1. Click the **Data health** tab (1).
2. Read the message at the top (2): it says whether the aggregation task runs on schedule, or warns, for example, "The aggregation task is not running" when cron has stopped.
3. The table (3) shows row counts, the last aggregation run and its duration, raw data and log store lag, backfill progress, whether the log store is enabled, the last purge and the retention in use.
4. When a course could not be calculated, a yellow warning at the top of the tab says how many, and a table lists each one with its **Calculation** (**Course figures** or **Institutional view**), the **Consecutive failures** and the **Last failure**. Click the course name to open its report. A course leaves the list by itself as soon as it calculates fine again; the technical detail is in the log of the scheduled tasks. Courses skipped only because another calculation was running are retried and are not listed.

There is nothing to save on this tab. Use it to check the plugin is working after installation, and whenever the report looks out of date.

![Data health tab](__docs/images/settings-data-health.png)

With courses that could not be calculated, the tab starts with the warning (1) and the list (2):

![Data health tab with courses that could not be calculated](__docs/images/settings-data-health-failures.png)

### Capabilities

| Capability | Context | Default roles | What it allows |
|---|---|---|---|
| `local/datacurso_heatmap:track` | Course | Student | Being tracked. Custom student roles need it too. |
| `local/datacurso_heatmap:viewreport` | Course | Non-editing teacher, Teacher, Manager | Opening the course report, downloading it and receiving the weekly summary. |
| `local/datacurso_heatmap:intervene` | Course | Teacher, Manager | Sending a follow-up message to the students who have not opened an activity. |
| `local/datacurso_heatmap:viewinstitutional` | Category | Manager | Opening the institutional view of a category and exporting it. |

Change them in *Site administration > Users > Permissions > Define roles*, or per course in *Participants > Permissions*. The settings, the Data health tab and the model documents are for site administrators only.

## Using the plugin

The examples below use a demo course, *Heatmap analysis course*, with 40 demo students in two groups.

### Open the course report

1. Open the course as a teacher.
2. In the course navigation, click **More** (1) and then **DataCurso Heatmap** (2). On a wide screen the link can appear directly in the navigation bar.

   ![DataCurso Heatmap link in the course navigation](__docs/images/course-navigation-link.png)

3. The report opens on the **Summary** view. It has six areas:
   - (1) The side menu with the five views: **Summary**, **Course map**, **Activity per hour**, **Before / after** and **Findings**. On a narrow screen, such as a phone, it is a **View** list above the content.
   - (2) The title row of the view: the title on the left and, on the right, the data age with **Refresh now**, then **Download**, which opens a menu with **PDF** and **Excel** (on the map the menu also has the **Course story**), and, when the AI analysis is offered, **Ask Jedomi**. The Summary has no **Download** button. On a phone they stack under the title.
   - (3) The **Filters** of the view at the full width, closed, with the filters applied written on it. Click **Filters** to open the panel.
   - (4) Five figures of the course, each with a small weekly trend.
   - (5) **Quick read**, one sentence that sums up the period.
   - (6) The charts of the course. See [Summary](#summary).

   ![Course report overview](__docs/images/report-overview.png)

On the other views, below the filters line you find the colour legend (Course map and Activity per hour), with how many students contribute and how many are left out by the privacy policy, and then the view itself.

When a view has no data yet (for example a new course, a course without enrolled students, or fewer students than the minimum group size), it shows a welcome message instead of an empty page, with a drawing marked as an example: what you will see there, why it is empty now and what you can do meanwhile. It fills in by itself once there are enough students with data.

![Welcome view of a course without data](__docs/images/report-empty-view.png)

When a view is not ready yet, the tab shows "Calculating… this view is being prepared and will load automatically." Wait on the page: it loads by itself, usually within a few seconds.

### Filters

Each view keeps its own filters, so changing one view does not change the others. Click **Filters** above the view to open them; the line itself already says what is applied. It opens by itself when it has a notice, for example a period that was shortened. Each choice is a standard Moodle field (dates, radio buttons and lists) and applies at once; **Reset** at the bottom goes back to the defaults.

1. **Period** (1): choose **Last 7 days**, **Last 30 days** or **Since the start of the course** in the list, or **Custom** and then pick the **From** and **To** dates and click **Apply**. Each tab has a maximum period (180 days for the map and findings, 31 for activity per hour, 90 for before/after); a longer period is shortened and the tab says so.
2. **Group** (2): all participants or one group. With separate groups, teachers only see their own groups unless they have `moodle/site:accessallgroups`.
3. **Grade level** (3): **All participants**, **High grades** or **At risk** (see [Grade levels tab](#grade-levels-tab)). Unavailable when the course has no course total. Not offered in the Summary or in Activity per hour.
4. **Metric** (4), course map only: what the colours mean.

The Summary uses only **Period** and **Group**. The data age and **Refresh now** are in the title row.

![Report filters](__docs/images/report-filters.png)

**Example:** to see how the at-risk students of *Grupo Demo A* used the course in the last month, click **Last 30 days**, then **At risk**, and choose *Grupo Demo A* in **Group**. If the selection has fewer students than the minimum group size, the map is hidden with a privacy message.

### Summary

The **Summary** tab is the first view of the report: the course at a glance, with no need to open the other tabs. It follows the **Period** and **Group** chosen in its **Filters**, the same ones as the course map, and has no grade level filter.

1. The five figures (4 in the [overview](#open-the-course-report)) are **Contributing students**, **Activities visited** (for example `14/15`), **Average reach**, **Not visited** and **Vs. previous period**. Each has a small line with the weekly trend of the period.
2. **Quick read** (5) is one line that sums up the period: dates, active students, activities visited and not visited, and the most visited one. When it does not fit in one line, click **more** to read it all and **less** to fold it.
3. **Active students** is a line chart of the students active each day, against the previous period. Use **By day** and **By week** to group it.
4. **Participation by type** is a ring with the share of views by type of activity (page, assignment, quiz and others).
5. **Most and least visited** ranks the five activities with the highest and the five with the lowest reach, as horizontal bars. Activities with no data are drawn hatched.
6. **Active students by month** shows the students active in each month of the period, as bars.

The charts (6 in the overview) work as described in [Reading the charts](#reading-the-charts).

**Example:** in the demo course, the figures say that 14 of 15 activities were visited and that *Unit 2 slides*, with 4 of 40 students, is at the bottom of the ranking: the one to remind.

The previous period is the one of the same length right before. When it has no data, **Vs. previous period** says "No previous data" and the comparison line of the chart stays at zero.

**Privacy:** the charts never show a figure for fewer students than the minimum group size (5 by default). Those days, weeks, months, slices or bars are drawn hatched or labelled "No data", and the chart says how many were hidden ("Hidden for privacy: 11"). If the whole course has fewer contributing students than the minimum, the Summary says so and shows nothing else.

### Reading the charts

The charts of the Summary and of [Activity per hour](#activity-per-hour) work the same way.

1. **Legend** (1): click an item of the legend to hide that series and click it again to show it. In the ring, hiding a type leaves the others to share the circle.
2. **Tooltip** (2): move the pointer over a point, bar, slice or cell to read its exact value, for example "3 Nov · This period: 23".
3. **View as table** (3): click **View as table**, at the top right of the chart, to see the same figures as a table, readable by screen readers and easy to copy. Click **View as chart** to go back.

![Charts: legend and tooltip](__docs/images/report-charts-legend.png)

**Example:** to see only the views of assignments, quizzes and other activities, click **Page** in the legend of **Participation by type**: the **Page** slice is hidden and the legend item turns grey. In the example, the pointer is over 3 Nov in **Active students**, and its tooltip gives the value of this period and of the previous one. The table of a chart is shown as in the next image, for **Active students by month**.

![Active students by month as a table](__docs/images/report-charts-table.png)

### Course map

The map shows every section and activity, coloured by the metric you pick.

1. Open **Filters** and choose the metric in **Metric** (1): **Reach (views)**, **Time on task (avg. per student)**, **Scroll depth**, or **Frustration** (only when some activity in the period has frustration data).
2. The legend (2), above the map, is one line that explains the colours. Reach, time and scroll go from dark green (low) to deep orange (high). Frustration has its own red scale, where more intense means worse. Activities with no data are drawn with a hatched pattern. Under it, "40 students contributing · 22 without authorization" says how many students are counted and how many are left out by the privacy policy; click the **i** button next to it for the full note.
3. Three cards (3) in one strip show **Average reach**, **Students contributing** and **Activities not visited**. When the previous period has data, each one also says its change against it (see below).
4. Each tile (4) shows the activity name and its value, for example `95% (38/40)`: 38 of the 40 students counted opened it. Click a tile to open its [detail panel](#activity-detail-panel). Each section can be folded by clicking its name.
5. Click **View as table** (5), above the map, to see the same activities as a table, and **Course map** to go back. The table has the columns **Section**, **Activity**, **Type**, **Students reached**, **Reach**, **Views**, **Average time per student** and **Reading (scroll depth)**; a figure nobody measured says **No data**. It opens in the order of the course with 25 rows per page. Click a header to sort, use **Filters** above the table to look for a section, an activity or a type, and click an activity to open its detail panel. The table follows the period, group and grade level of the map and is hidden, like the map, when the group is smaller than the minimum size. The map is always the view you see first.

![Course map](__docs/images/report-course-map.png)

| Metric | Limits between colours |
|---|---|
| Reach | 20%, 40%, 60%, 80% |
| Scroll depth | 20%, 40%, 60%, 80% |
| Time on task | 5, 15, 30, 60 minutes |
| Frustration | 0.5, 1, 2, 4 events per student |

**Example:** in the demo course, *Unit 2 slides* is dark green with `10% (4/40)`: only 4 of 40 students opened it, a candidate for a reminder.

**Activities table:** the same activities as a Report Builder table.

![Course map as a table](__docs/images/report-activities-table.png)

1. The switch (1) between **Course map** and **View as table**.
2. The **Filters** button (2) to look for a section, an activity or a type.
3. The table (3), one row per activity, with its page numbers and download under it.

**Change against the previous period:** the map compares the period you chose with the one of the same length right before. When both have enough students, the cards say it in one line each (for example "35 points vs the previous 48 days"), one sentence under them sums it up, and **Show on the map** lets you switch between **Change vs previous period**, which writes the change on each tile, and **Figure only**. The report remembers your choice. When the previous period has no data, the map says "The previous period has no data to compare with."

![Course map with the change against the previous period](__docs/images/report-course-map-change.png)

1. The three cards (1) with their change.
2. The reading sentence (2), in one line; hover it to read it whole.
3. **Show on the map** (3): **Change vs previous period** or **Figure only**.

### Activity detail panel

Click any tile of the course map. The panel opens on the right and shows, for the map period:

1. **Summary** (1): reach, average active time per student who opened it, scroll depth and, when there is any, frustration.
2. How many students have not opened the activity yet and, for users who can send them, the **Send a message (N students)** button (2). The number is the exact count of students who will receive the message, also when the activity is restricted to some students. Once messages were sent, the follow-up history appears under the button ("Sent on …: N contacted, M came back to the activity"). See [Follow-up messages](#follow-up-messages).
3. **High grades vs. At risk** (3): reach and time of both grade levels, only when both are large enough to show. Otherwise the panel says "Hidden to protect privacy: fewer than the minimum group size in one of the two grade levels."
4. **Trend** (4): the change in reach against the period of the same length right before.
5. Related findings.

![Activity detail panel](__docs/images/report-detail-panel.png)

**Books:** for a book, the panel also lists its **Chapters**: each visible chapter with how many students read it, their average time and the median of their deepest scroll. In the example, 16 students read *Introduction* (scroll depth 73%), 22 read *Key concepts* (82%) and 21 read *Worked examples* (87%).

![Book chapters in the detail panel](__docs/images/report-detail-book-chapters.png)

The panel does not cover the map or darken it: you can keep using the map, and click another tile to change the panel. Close the panel with **×** or **Close**.

### Follow-up messages

Users with `local/datacurso_heatmap:intervene` (editing teachers and managers by default) can message the students who have not opened an activity in the chosen period.

1. Open the [detail panel](#activity-detail-panel) of the activity.
2. Click **Send a message (N students)**. N is exactly the number of students on the recipients list: only students who can see the activity are counted.

   ![The count in the detail panel](__docs/images/followup-message-count.png)

3. In the **Send follow-up message** window:
   - **Recipients** (1): the students, by name, all checked. Uncheck the ones you want to leave out, or use **Select all**.
   - **Subject** (2) and **Message** (3): prefilled; edit them as you like.
   - Click **Send** (4), or **Cancel** to close without sending.

![Send follow-up message](__docs/images/followup-message.png)

What happens next:

- The server rebuilds the list from current data and only sends to students who are still on it.
- Messages go through Moodle messaging as "Teacher follow-up intervention", by default as a notification and by email.
- For 7 days the plugin watches whether each recipient opens the activity. After that it keeps only "N contacted, M came back to the activity", shown in the detail panel, and deletes the per-student rows.
- Limits (set in the [General tab](#general-tab)): 200 recipients per message, 10 messages per teacher per course in 24 hours, and 24 hours before the same activity can be targeted again. The 24-hour wait applies to everyone in the course: during it the button reads "Message already sent: you can send again from …". Sends in one course are checked one at a time, so two sends at the same moment cannot both get past the limits; if another send of the course is still in progress, the new one is refused and can be retried.

This window is the only place where the plugin shows individual students, and it is not limited by the minimum group size.

### Activity per hour

The tab has two views, chosen with the **Typical week** and **By date** buttons (2). The report remembers your choice and opens on it the next time. It opens on **Typical week**.

1. Click the **Activity per hour** tab (1).
2. In **Typical week** (3) the first chart is a grid with one row per weekday and one column per hour, in your own time zone. Each cell is the average number of different students active in that hour on that weekday over the period: warmer colours mean more activity. Below it, **By weekday** and **By hour of the day** (4) show the same average as bars. Cells and bars with fewer students than the minimum group size are drawn hatched, and each chart says how many were hidden. The charts work as described in [Reading the charts](#reading-the-charts).

![Activity per hour, typical week](__docs/images/report-activity-per-hour.png)

3. In **By date** the grid (3) has one row per date and one column per hour. Each cell is the number of different students active in that hour on that date. Hours before the oldest kept data are marked as outside the available period.
4. Below the grid, **Daily trend** (4) shows the chart of different active students per day; click its title to fold it.

![Activity per hour, by date](__docs/images/report-activity-per-hour-by-date.png)

**Example:** in **Typical week**, a column that is consistently warm at 20:00–22:00 tells you students study in the evening, a good time to publish announcements. In **By date**, a block of zeros after the 18th shows that nobody came in since then. The grade level filter does not apply here, because hourly totals keep no per-student detail.

### Before / after

1. Click the **Before / after** tab (1).
2. In **Compare with** (2), keep **Previous period** (the period of the same length right before) or choose **Custom** and set the comparison dates. The two periods must not overlap. A line under the filters says which two periods are being compared, for example "Comparing 11 November – 10 December with 12 October – 10 November."
3. The cards at the top (3) show the average reach change, the average time per student ("from 2 min to 3 min") and how many activities dropped 20 points or more.
4. The table (4) is a Report Builder table with one row per activity, opened with the biggest drop first and showing 25 rows per page. Its columns are **Activity**, **Section**, **Reach before**, **Reach after**, **Reach change**, **Views before**, **Views after**, **Average time per student (before)**, **Average time per student (after)** and **What it means**. Times are written with units, for example "4 min 30 s". The change is in points and in words ("up 20 points", "down 10 points", "no change"). **What it means** is a short sentence, for example "Many fewer students entered; check whether it is still visible or useful". A note under the cards explains how the change is read, and it is shown only when both periods have at least the minimum group size of students. Click any column header to sort, use the **Filters** button above the table to look for an activity or a section, and use the page numbers under it. The download keeps the table's default order (the biggest drop first), not the order you picked on screen. Click a row to open the activity's detail panel. A change of less than 3 points counts as no change. A figure nobody measured says **No data**, never a lone dash.
5. When only one of the two periods has no activity (for example the previous 30 days of a course in its first two months), a notice names that period and its dates, the cards are hidden and the table shows the figures of the other period with **No data** in the empty period's columns and in the change. The welcome with the example drawing appears only when both periods are empty.

![Before / after](__docs/images/report-before-after.png)

**Example:** after reorganising unit 2 at the end of September, compare the last 30 days with the previous 30: *Unit 2 reading* rose from 23% to 55% reach. If one of the two periods has no data, the tab gives no growth figures, because they would not mean anything.

### Findings

1. Click the **Findings** tab (1). The badge on the tab shows how many findings the chosen period has (the before / after trends are listed apart and not counted).
2. Open **Filters** and choose the period (2). In the example, **Since the start of the course**.
3. Each finding card (3) states a measured fact, grouped under **Needs attention**, **Worth a look** and **Informational**, with a **High**, **Warning** or **Info** badge. Click **View detail** to open the activity's detail panel.
4. Expand **Possible causes** (4) for ideas on what to do.

![Findings](__docs/images/report-findings.png)

| Finding | When it appears |
|---|---|
| Cold activity | An activity's views are at or below 25% of the median views of the course's activities. |
| Section drop | A section's reach falls 40 points or more compared with the previous period of the same length. |
| Grade level gap | The at-risk level's average time is at or below half of the high grades level's. |
| Shallow reading | On a page or book, the median of the students' deepest scroll is below 40%. |
| High frustration | The average of rage plus dead clicks per active student is 3 or more, with at least the minimum group size of active students on the activity. |
| Submitted without material | 30% or more of the students who submitted an assignment or quiz had not viewed, by the day of their first submission, any of the material (file, page, URL, book or folder) placed before it in the same section. |
| Before/after trend | An activity's reach changes by 20 points or more between the two periods of the Before / after tab, and at least the minimum group size of students reached it in each of the two periods. |

Every rule is skipped when there are fewer students than the minimum group size. The Before / after tab can show a bigger change than 20 points with no trend finding: the tab counts an activity nobody (or almost nobody) opened in one period as 0, while the finding needs enough students who reached the activity in both periods. "No findings for this period." means no rule fired.

### Downloads (Excel and PDF)

1. Set the filters of the tab you want to download.
2. Next to the title of the view, click **Download**. The menu has a group **What you see in this tab** with **PDF** and **Excel**; on the course map it also has a group **Course story (whole course)** (see [Course story](#course-story-pdf-and-excel)). Click the format you want.

![Download buttons](__docs/images/report-downloads.png)

The **PDF** tells the view as a story and the **Excel** is a flat table with its filters. Both match the view on screen and include the report details (on the before / after tab, both periods A and B): period, group, grade level, data age, minimum group size, the consent note when there is one, who exported it and when. The Excel file is one plain sheet: the table first (its header stays visible while scrolling), any other table below it, and the report details at the end. The PDF starts with the story of the view: the main figures in short sentences (**In short**), then one sentence per section, activity or finding (**Point by point**), and the report details at the foot of that first page; each table follows on its own page. The PDF uses the site theme's colour for its titles and table headers. If you changed a filter but did not click **Apply**, the report warns you first. While the view is still being prepared, the buttons are disabled until it is ready. A download never calculates anything: if the view is still being prepared, you go back to the report with a message to try again shortly. Each download is logged as a `report_exported` event.

### Course story (PDF and Excel)

On the **Course map** view, click **Download** and, in the **Course story (whole course)** group of the menu, choose **PDF** or **Excel**. The story covers the dates and the group applied on the map. Jedomi can also build it for you (see [AI analysis with Jedomi](#ai-analysis-with-jedomi)).

- The **PDF** tells what happened in the course, from the general to the detail: who came in, the visits and the active time and how they changed against the previous period of the same length, the busiest day (daily bars, last 31 days at most), the path through the sections, the three star activities (the ones most students opened, then stayed in longest, then read furthest) and the three that need a nudge, with the finding that names them, suggestions that follow from the findings, and how to read the report. Every activity card shows the activity's icon, and every colour is written next to its level word. Titles, rules and big numbers use the site theme's colour.
- The **Excel** is one plain sheet: the table of every activity first (section, type, students reached, reach with its heat colour and level, views, average time and reading), then the key figures and the report details.

The sentences are fixed texts of the plugin in the user's language, never written by an AI: the same period always gives the same story. The figures are the map's own, with the same minimum group size, consent and group rules; under the minimum group size every chapter says so and shows no figure. "Success" means participation: the plugin does not read grades or completion per activity. No student is named. Each download is logged as a `report_exported` event with the view `story`.

### Refresh now

The line of the **Filters**, under the title of the view, shows at its right how old the data is (1), for example "Data from 4 minutes ago". The report is built from totals the merge task updates every 15 minutes.

1. Click **Refresh now** (2) to ask Moodle to run the merge task as soon as cron picks it up.
2. The button can be used once every 5 minutes per course. The report reloads its views when the new data is ready.

![Data age and Refresh now](__docs/images/report-refresh-now.png)

If the merge task has never run, the card says "Data freshness unknown yet."; check the [Data health tab](#data-health-tab) and cron.

### Institutional view

Managers (`local/datacurso_heatmap:viewinstitutional`) get an aggregated view per category, and a site-wide one.

1. Site-wide: go to *Site administration > Reports* (1) and click **Institutional view** (2). For one category, open the category page (for example from *Courses > Course categories*) and choose **Institutional view** in the category navigation (under **More** when it does not fit).

   ![Institutional view in Site administration > Reports](__docs/images/institutional-admin-link.png)

2. Under the title, a line (1) gives the period and the data age, and **How this view is calculated** opens the policy and the meaning of each status. Four cards (2) show participation, mean reach, courses with no activity and cold activities. Each card says its 30-day change; when only some courses have data in both periods, it names them and gives both values, for example "In 2 of 12 courses with data in both periods: from 100% to 7.1% (−92.9 percentage points)".
3. The subcategories and the courses of the category (3) are Moodle report tables: sorted by name only, with paging and a **Filters** button above each table. In the courses table, filter by name or by status, for example **Active**; each status option shows how many courses have it. **View report** opens the report of a course for whoever can read it. Only reach is coloured, with the scale of the course map.
4. **Download** (4, top right) gives the plugin's Excel (one sheet, courses first) and PDF (from the summary to the detail, in the theme colour). The courses table also has Moodle's own download (CSV, Excel and other formats) under it.

![Institutional view of a category](__docs/images/institutional-view.png)

It is built to avoid ranking people: courses are listed by name only, can only be filtered by status, and a course with too few students shows its status without numbers. The view is built at night (03:15) and the first time a category is opened; until then it shows "Calculating…". Only courses with tracking on and activity in the last 60 days are computed. You can turn it off in the [General tab](#general-tab).

### AI analysis with Jedomi

Jedomi (`local_jedomi`), the site's AI assistant, can read the report through eight read-only web service functions of this plugin and answer questions about it in its web chat, and hand the teacher the course story as a PDF or Excel file. It answers questions about the report with the figures of the report, never about individual students. Jedomi runs them as the user who is chatting, so it only sees the courses and groups that user sees in the report. The plugin works the same without Jedomi.

| Function | What it gives the assistant |
|---|---|
| `local_datacurso_heatmap_get_report_overview` | Period, groups the user can choose, students counted, grade levels that can be used |
| `local_datacurso_heatmap_get_course_map` | Reach, views, active time, scroll depth and frustration of every activity, worst first |
| `local_datacurso_heatmap_get_findings` | The findings of the period, most severe first, with possible causes |
| `local_datacurso_heatmap_compare_periods` | Two periods side by side, activity by activity, and the trend findings |
| `local_datacurso_heatmap_get_activity_calendar` | Active students per hour of the day, per weekday and per day (up to 31 days) |
| `local_datacurso_heatmap_get_activity_detail` | One activity: its figures, the previous period, the grade levels, its findings and how many students have not opened it |
| `local_datacurso_heatmap_get_institutional_summary` | The institutional view of a category or the site, with courses listed by name |
| `local_datacurso_heatmap_get_course_story` | A short summary of the course story of a period and a download link to its PDF or Excel |

The course story function answers with a short summary (students who came in, visits, active time, change against the previous period, the star activities and the ones that need a nudge) and a **download link** with plain parameters (course id, first and last day, group id and format). Opening the link needs the user to be logged in; the download checks the report access, the course, the group and the period again on every request, so an edited or invented link can only give what that user could already download from the report, and a link that does not make sense returns to the report with a notice. The link carries no session key, no token and no name, because the answer reaches the AI model and stays in the chat history. Ask for example "Generate the course story as a PDF from 1 to 24 November"; Jedomi gives the link as a card that downloads the file. The figures of the file never pass through the AI model.

#### Requirements

- Jedomi's web service tool enabled for the functions: in Jedomi's settings, **APIs** tab, enable the Heatmap functions (the same way as for any other plugin) for each role that should use them. Heatmap registers nothing in Jedomi.
- Do not enable `local_datacurso_heatmap_send_intervention`, `local_datacurso_heatmap_get_intervention_recipients` or `local_datacurso_heatmap_save_visits` for the assistant: they send messages, return the recipients of a follow-up or record visits, and are meant for the report page.
- For the **Ask Jedomi** button, a Jedomi version with its public API (`\local_jedomi\public_api::chat_available()` and the `local_jedomi/api` module). Without it the button is not shown and the report works as before.


#### Turn it on

1. In Jedomi's settings, **APIs** tab, enable the Heatmap read-only functions for the roles that should use them.
2. Check that Jedomi offers its chat to the roles that should use it (Jedomi's own settings decide which roles see the chat).
3. Open the Heatmap report of a course and click **Ask Jedomi** next to the title of the view (each view has its own button). Jedomi opens with the suggested prompt, the tab and its filters written in the message field; the user can change the text before sending it, and it is never sent alone. The button is shown only when Jedomi offers its chat on the page, the user can see the report and at least one of its groups. If Jedomi cannot open, the report says "Jedomi could not be opened on this page. Reload the page and try again."

What you can ask:

- Which activities few students opened, read too little, or struggled with, and the possible causes the findings give.
- How an activity or a group did in a period, and how two periods compare.
- At what hours and on which days students are most active.
- For a category (institutional view): participation, average reach, courses by status and activities with low reach by type.

Recent Jedomi versions receive the current date in the user's time zone, so relative periods such as "last month" are read against today. With an older Jedomi, give exact dates ("from 1 to 31 October").

#### What the AI receives from this plugin

- Names of the course, sections, activities, groups, categories and courses of a category, with their internal ids, the activity type and whether it is visible.
- The period, the group and the grade level selected, the number of students counted and the minimum group size.
- Aggregated figures: reach (students and percentage), views, average active time, scroll depth, frustration per active student, findings with their value and baseline, active students per hour, weekday and day, the comparison of two periods, and how many students have not opened an activity (a number, never who).
- The note on students excluded by the consent rules ("6 students are not included because…") and the data age.

It never receives from this plugin the name, email, username or user id of a student, a figure about one student, or the list of students who opened or did not open an activity. The functions only read: they cannot send follow-up messages, change the course or change any setting.

Jedomi adds its own data to each request (the conversation, its system message with the site name and URL, the user's chat role, the course name and id and the page title), passes the tool results through its anonymiser and sends everything to the Datacurso AI service. See [Privacy and AI](#privacy-and-ai).

#### How the functions answer

- **Heatmap not available for the course:** the functions answer "The heatmap is not available for this course." as the report does. With the institutional view turned off, the institutional function answers "The institutional view is disabled."
- **A period with no student activity:** the function says there is no data for the period and returns an empty list, so the assistant reports "no data" instead of showing 0 % for every activity or hour.
- **Fewer students than the minimum group size:** "Fewer than N students: the report shows no figures for this selection." It applies to the course and to the selected group in every course function, to the grade levels in the course map, the findings, the comparison and the activity detail, and to the courses and subcategories of the institutional view.
- **A group that is not available:** if the group asked for does not exist or is not available, the answer says that the figures are not that group's but those of the group it used instead (the whole course, or the user's default group), so the assistant does not present them as the group's.
- **A group the user cannot see** (separate groups): the function answers for the user's default group instead, as the report does, and adds a notice that the user does not have access to the requested group. A user who belongs to no group gets "You are not a member of any group in this course, so there is no data you can view.", with no figures.
- **Findings for one grade level:** the findings computed over every student of the group are listed too, as in the Findings tab, and each finding says whether it was computed over the grade level or over all the students of the group.
- **Data not prepared yet:** "The data is being prepared. Ask again in a minute." The first question about a new period or group can get this answer while the report prepares it in the background. Every function marks this answer with `meta.pending`, and a Jedomi version that supports it runs the function again by itself a few times (up to about 30 seconds) before answering; if the data is still not ready, Jedomi says it will be ready in about a minute. With an older Jedomi, repeat the question a minute later.
- **Long lists** of the course map, the findings and the comparison are cut at 50 rows by default (200 at most), and the answer says so. The institutional function lists the first 50 courses of the category.
- **Institutional view:** courses are listed by name only and never ordered by a number, and the function tells the assistant not to rank teachers.

#### Known limits

- **Jedomi's own tools are not bound by these rules.** For a site administrator (and for users who can update every course of the site) Jedomi can also query the database with its own SQL tool. In a test with a site administrator, a request for the names of the students who had not opened an activity was answered with a list of names built that way (including students who had refused the tracking policy, teachers and users of other courses), and a request for a teacher ranking was answered with one. With a teacher, Jedomi's SQL guard blocked those queries. This plugin cannot prevent it; it is decided in Jedomi.
- The answers are written by a language model. It can misread a figure (for example, active student hours as hours) or ignore part of what the functions returned. Check important figures in the report.
- The minimum group size protects small groups, but it does not stop someone who knows exactly who is in a group from drawing conclusions about them.

### Weekly summary for teachers

Every Monday between 06:00 and 07:00 (server time) each teacher receives one notification, "Weekly heatmap summary", with the top 3 findings of the last 7 days of each course they can view the report in, when someone opened that course's report recently (within the **Snapshot prebuild window**, 14 days by default). A teacher whose courses have no findings in the last 7 days gets nothing.

![Weekly summary notification](__docs/images/digest-notification.png)

The message links to the findings report of each course. It only contains aggregate figures, never individual students. To turn it off:

- **One teacher:** in *Preferences > Notification preferences*, switch off **Weekly summary of heatmap findings** under *DataCurso Heatmap*. The same block holds **Teacher follow-up intervention** for follow-up messages.

  ![Notification preferences](__docs/images/notification-preferences.png)

- **Everyone:** uncheck **Weekly summary for teachers** in the [General tab](#general-tab).

### What students experience

Students see no new pages, buttons or banners. The tracker runs silently on activity pages and sends a small summary in the background. What changes with the consent settings:

- **Consent off (default):** every enrolled student with the student role is tracked on activity pages.
- **Requires authorization:** Moodle shows the chosen policy at login. A student who accepts is tracked from then on; until they accept, the tracker is not even loaded for them.
- **Notice + objection:** the student is tracked unless they decline the policy. They can object at any time in *Profile > Policies and agreements*.
- **Consent in selected courses only:** the rules above apply in the selected courses; in every other course the student is tracked without being asked. Moodle still shows the policy itself as described in [Privacy tab (consent)](#privacy-tab-consent).
- **Accepting again:** when a student who had declined accepts the policy again, the course reports count them again: the report of each of their courses in the consent scope is refreshed in the background on the next cron run, so the change may take a few minutes to show. In *Notice + objection* mode a first acceptance changes nothing.
- **Withdrawal:** when a student declines or revokes the policy, a background task deletes the tracking data recorded about them on the next cron run. With **Keep**, the data stays but the student is no longer counted in the reports. In both cases no new activity is recorded. See [Export and deletion](#export-and-deletion).

Teachers see a note under the filters of every tab with how many students are not included and why, for example "6 students are not included because they objected to the tracking". The note is also added to downloads.

## What gets collected

The tracker runs only on an activity's own page (a page, quiz, forum and so on), not on the course page. It records:

- **Scroll depth**: the maximum percentage of the page the student scrolled to.
- **Active time**: seconds with the page visible and focused. Time stops counting after a period without interaction set by the administrator (**Idle timeout**, 30 seconds by default, from 5 to 600). Quizzes, lessons and H5P activities take their active time from Moodle's own durations instead: a finished quiz attempt, a completed lesson and an H5P attempt. A book keeps time and scroll per chapter.
- **Frustration clicks** (off by default): a dead click is a click on something that looks clickable but does nothing, such as a link without a destination, a disabled button or an element shown with the pointer cursor. Three or more clicks on the same non-interactive element within one second count as one rage click. For each one the plugin stores only a coarse element category such as text, image, link or button.

Ordinary clicks are not recorded. It never records coordinates, keystrokes, typed text, page content or CSS selectors. It uses no cookies. A visit summary the site has not confirmed yet is kept in the browser's local storage for up to 7 days and sent on the next visit.

Views are not collected by the tracker. They are read from Moodle's standard log, so they also cover views logged before the plugin was installed, as far back as the log goes.

Only users who meet all of these are tracked: tracking is on with at least one event type, the heatmap is available in the course (see [Availability tab](#availability-tab)), the activity is visible to them, they are logged in and not a guest or a suspended user, actively enrolled in the course, holding `local/datacurso_heatmap:track`, not holding `local/datacurso_heatmap:viewreport`, not using *Switch role to*, not in a *Log in as* session, and allowed by the consent rules when consent is on. Teachers are never tracked.

Events are sent in batches every 60 seconds by default, and when the student leaves the page. Delivery is best effort: if the browser closes or the network drops, some events can be lost.

The plugin itself makes no network call. When the site uses Jedomi and a user chats with it, Jedomi sends the answers of the plugin's read-only functions (aggregated figures and the names of courses, sections, activities and groups, never data about a student) to the Datacurso AI service, together with the conversation. See [Privacy and AI](#privacy-and-ai).

### Privacy and AI

- The plugin itself makes no network call and sends nothing to an AI service. Everything goes through Jedomi, and only when a user chats with it.
- Jedomi sends the conversation, its system message and the results of the tools to the Datacurso AI service, through the `aiprovider_datacurso` provider. The provider adds the site identifier, the site URL, the language and a pseudonymous user id (a keyed hash, not the Moodle user id). Jedomi declares this external location in its Privacy API (`jedomi_ai_service`).
- Before sending a tool result, Jedomi masks emails and name fields with its anonymiser (setting `anonymization_level`, *basic* by default; *strict* also masks usernames, other identifiers and long free text). This plugin's functions do not return student names in the first place.
- Group names are sent as they are: avoid putting student names in group names.
- In Moodle, Jedomi keeps the web chat only in the user's session (it is not saved in a table). The SQL queries Jedomi runs are logged for 30 days by default (Jedomi setting `profiler_retention_days`).
- What the Datacurso AI service keeps, where it runs and under which agreement is set by the contract with Datacurso, not by this plugin. The [DPIA template](docs/dpia-template.en.md) lists what to ask.

### Export and deletion

The plugin implements Moodle's Privacy API (`classes/privacy/provider.php`). Export and deletion requests go through Moodle's standard data requests (*Site administration > Users > Privacy and policies > Data requests*), and the result is part of the standard Moodle data request export.

**What is exported.** For each course where the user has data:

- their visit summaries (time, scroll depth, frustration counts, activity and chapter, visit times), in pages of 500 rows;
- their daily totals per activity (time, scroll depth, views, frustration counts), in pages of 500 rows;
- the follow-up messages they sent as a teacher: activity, rule, date window and group, number of recipients and how many came back, with no recipient names;
- the follow-up messages they received while the 7-day follow-up window is still open: activity, rule, sending date and return date.

The weekly summary preference (the last week a summary was sent to them) is exported as a user preference. The text of messages is kept by Moodle messaging and exported by Moodle's own messaging privacy provider.

**Deletion types.**

| Request | What is deleted |
|---|---|
| One user, in the approved courses | Their visit summaries, daily totals and follow-up recipient rows. On the follow-up messages they sent, the sender is set to 0 (anonymised); the rows and their counts stay. The course's prepared views are discarded. |
| All users in one course | Every visit summary, daily total and follow-up recipient row of the course. The sender of every follow-up message of the course is anonymised; the rows and their counts stay. All prepared views of the course are deleted. |
| A list of users in one course | The same as one user, for each user on the list. |

Follow-up message records are never deleted by a data request: they hold the activity, the rule, the date window, the group and the counts, never the message text or the recipients.

**Consent withdrawal.** When consent is on and a student declines or revokes the chosen policy, a background task runs on the next cron. It checks again that consent is still on and that the student has not accepted again. Then, in every course with tracking data about the student:

- **Delete** (default): deletes their visit summaries, daily totals and follow-up recipient rows, and discards the course's prepared views. Follow-up messages they sent as a teacher are kept and still name them as sender, because the consent policy is about being tracked.
- **Keep**: the data stays, the course's prepared views are discarded and the student is no longer counted in the reports.

In both cases no new activity is recorded for the student.

**What is not declared, and why.**

- Hourly totals (`local_datacurso_heatmap_hourly`): only the number of different active students per course, group and hour, with no user id.
- Prepared views (`local_datacurso_heatmap_snap`) and institutional category views (`local_datacurso_heatmap_catsnap`): aggregate figures per course or category, with no user id. When a user's data is deleted, the course's prepared views are discarded; the category sums keep that user's contribution, without identifying anyone, until the next nightly build.
- Processing bookkeeping (`local_datacurso_heatmap_state`, `local_datacurso_heatmap_crev`): watermarks, run times and course revisions, with no user id.
- The internal counters of the visit table (last segment received and amounts already merged): they only repeat the measured values. The `clicks` column of the daily table is no longer filled and is not exported.

## Scheduled tasks

Check them in *Site administration > Server > Tasks > Scheduled tasks*.

| Task | Default schedule | What it does |
|---|---|---|
| Merge interaction data into daily aggregates | Every 15 minutes | Merges new events and new log views into the daily and hourly tables, closes the 7-day follow-up window of sent messages and prepares the report of courses viewed recently. |
| Delete expired heatmap data | Daily, between 03:00 and 04:00 | Deletes raw events older than the raw retention, only once they have been merged, and aggregates older than the aggregate retention. It also deletes follow-up records older than the aggregate retention, prepared views of deleted courses and categories, and old course revision rows. Each run stops at the **Cleanup time limit** (5 minutes by default) and the next run continues. |
| Build the institutional view | Daily at 03:15 | Rebuilds the categories that a manager opened recently. |
| Weekly heatmap summary for teachers | Mondays, between 06:00 and 07:00 | Sends each teacher one notification with the main findings of the courses they can view the report in, when someone opened that course's report recently. |

Longer work continues in ad hoc tasks, and the **Refresh now** button queues one aggregation run. If cron stops, the report keeps showing the last merged data with its growing age, raw events are not purged, no weekly summary is sent and the Data health tab warns that the aggregation task is not running.

## Limits

- Daily figures are grouped by UTC day. On sites outside UTC, daily numbers near midnight can fall on the neighbouring day. The calendar uses hourly data and is exact in the teacher's time zone.
- Active time is an estimate. It is not attention, attendance or proof of learning.
- The data comes from the student's browser. Rate limits and server checks reduce abuse, but a student can still alter their own events.
- Without JavaScript there are no time, scroll or frustration data for that student; views still come from the standard log.
- Frustration clicks are detected inside the page's main region (`#region-main`). Themes that remove that region get no frustration data.
- The tracker does not start when the activity page is loaded inside an iframe.
- The AI analysis needs Jedomi. Jedomi's own tools are not bound by this plugin's rules (see [Known limits](#known-limits)).

## Uninstalling

1. Export any report you want to keep.
2. Go to *Site administration > Plugins > Plugins overview*, find **DataCurso Heatmap** and click **Uninstall**.

   ![Uninstall from Plugins overview](__docs/images/plugins-overview-uninstall.png)

3. Confirm. Moodle drops the plugin's tables, so all heatmap data is deleted. Messages already sent to students and teachers stay in their Moodle messages.
4. Delete the plugin folder from the server (`local/datacurso_heatmap`, or `public/local/datacurso_heatmap` on Moodle 5.1), also if you installed it from the ZIP file, so Moodle does not install it again.

> **Uninstall first, then delete the folder.** If the folder of a plugin that is still installed is deleted, its queued background tasks have no code left, and cron stops at them on every run, so no background task of the site runs. If the folder is already gone, copy the same version back, uninstall the plugin from *Plugins overview*, and then delete the folder.

## Further documentation

- [How it works](docs/how-it-works.md): views, metrics, privacy, consent, availability, exports, the weekly summary and follow-up messages, for administrators and teachers. [En español](docs/how-it-works.es.md).
- [Technical reference](docs/technical.md): data sources, data flow, tables, tasks, settings that affect load, measured resource use and the functions the AI assistant calls, for developers and sysadmins. [En español](docs/technical.es.md).
- [Model consent notice](docs/consent-notice.en.md) and [DPIA template](docs/dpia-template.en.md).

## License

GNU GPL v3 or later. See [LICENSE.txt](LICENSE.txt).

Copyright 2026 DataCurso.

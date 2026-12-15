# Changelog

## Unreleased

**Compatibility note:** This version is compatible from **Moodle 4.5** to **Moodle 5.1**.

### Added

- A welcome in place of the loose sentence when a tab has no data yet: the course map, the activity calendar, the before / after comparison, the findings and the institutional view show one component with an example drawing of the tab (labelled as an example, not data of the course), what the tab will show, why it is empty now and what to do meanwhile. The reason is detected: the data is not calculated yet, the course or group has no students, the students who did not give their consent are not counted, there are fewer students than the minimum group size, or nobody was active in the period; each one has its own text in English and Spanish. A findings tab with data but no warnings says so with a green check instead
- The descriptions of the web service functions say what each one answers, when to use it, what it does not do and the English and Spanish words of a teacher, so an assistant such as Jedomi finds the right function; the functions only the report page calls say that an assistant must not call them (the descriptions are refreshed on the next plugin upgrade)
- Administrators can set the three follow-up message limits in the General tab of the plugin settings
- A new AI analysis tab in the plugin settings with the prompt that the Ask Jedomi button suggests
- A data service the AI assistant reads the report through: course overview, course map, findings, compared periods, activity calendar, one activity and the institutional summary, with the report's own minimum group size, consent and group rules and no data about any student
- Seven read-only web service functions that an AI assistant such as Jedomi can call to analyse the report: `local_datacurso_heatmap_get_report_overview`, `_get_course_map`, `_get_findings`, `_compare_periods`, `_get_activity_calendar`, `_get_activity_detail` and `_get_institutional_summary` (the plugin must be upgraded: new services)
- The course story is also a read-only web service function, `local_datacurso_heatmap_get_course_story`; Jedomi reaches Heatmap only through its web service functions, protected by Moodle's own capabilities and the availability of the heatmap, and the plugin registers nothing in Jedomi
- An "Ask Jedomi" card at the end of the right-hand column of the course report, where the former AI analysis card was, one per tab: it opens the Jedomi chat with the suggested prompt of the AI settings followed by the tab and its filters, written in the message field so the teacher can change it before sending it. It is shown only when Jedomi offers its chat to the user on the page (`\local_jedomi\public_api::chat_available()`), the user can see the report and the AI analysis of the course report is allowed; it uses Jedomi's `local_jedomi/api` module and needs a Jedomi version that has it. Without Jedomi, or with a Jedomi without that module, the button is not shown and the report works as before. The button is enabled once the page has loaded, and the seven Jedomi tools declare that they only read, so Jedomi runs them without its confirmation card
- The README explains how to enable the AI analysis with Jedomi and what can and cannot be asked; the technical reference lists the functions; the DPIA template has an AI assistant section and the consent notice says the course figures may be analysed by the site's AI assistant
- Quizzes, lessons and H5P activities take their active time from Moodle's own durations (finished quiz attempts, completed lessons and H5P attempts) instead of the browser estimate
- The report refreshes itself once the data requested with "Refresh now" is ready
- The consent policy picker has a "Manage policies" link to Moodle's policy administration
- Every download shows the data age in its filters section, with the same text as the screen
- A book keeps active time and scroll depth per chapter, and its detail panel lists each chapter with its readers, average time and typical scroll depth (the plugin must be reinstalled: the visit and daily tables gain a chapter column)
- Administrators can set the maximum time of each cleanup run in the Retention tab; a run stops at that time and the next one continues
- A "Course story" report, in PDF and Excel, downloaded from the map's download card: it tells what happened in the course between the dates applied on the map, from the general to the detail (who came in, visits and time against the previous period, the busiest day, the sections, the three star activities and the three that need a nudge, suggestions and how to read it), with fixed sentences in English and Spanish, the activity icons, the heat colours with their level words and the theme colour in the PDF; the Excel is one plain sheet with the table of every activity first. It uses the same figures, minimum group size, consent and group rules as the map, and names no student
- A read-only web service function, `local_datacurso_heatmap_get_course_story`, that returns a short summary and a download link to the course story for the teacher who asked. The link is plain (course, first and last day, group and format, no token) and every request checks the report access, the group and the period again, so an edited link only gives what the user could already download from the report It is a local tool of the plugin's tool catalogue, not a web service, so the plugin version does not change

### Removed

- The old visit endpoint `ajax/save_batch.php`: visit summaries only reach the server through the `local_datacurso_heatmap_save_visits` web service
- The internal `ingestor::save_batch()` method that only that endpoint used; the visit ingestion code is split into smaller classes in `classes/local/ingest/`, with no change in behaviour
- The "AI analysis" card and its request in the course report: it was a placeholder that answered that the analysis was not available, and the figures it prepared did not apply the minimum group size
- The report data function that only that card used

### Changed

- The data age ("Data from … · Refresh now") sits in the title row of every report tab, between the title and the Download and Ask Jedomi buttons, and the filters panel below takes the full width, so an open panel no longer leaves blank space at its right. On a phone the title, the data age and the buttons stack above the filters
- `tools/build_site_zip.sh` builds an installation ZIP that includes the Spanish language pack. Release archives keep leaving `lang/es` out for the Moodle Marketplace, so a site installed from one shows the plugin in English
- The course report takes less height above the data: the title and its subtitle share one line with the Download and Ask Jedomi buttons, and the colour legend is one line (the colour scale, "No data", "N students contributing · M without authorization" and an info icon); the full privacy text, the explanation of the change arrows and the "more is worse" note open from the info icon, with keyboard support. The notice of an update in the background is a short text next to the data age
- The daily trend of the activity per hour view is open when the teacher enters the view; it can still be hidden and shown again from its title
- The institutional view shows the colour legend as one line just above the first table, and each table (subcategories and courses) has a "Rows per page" choice of 10, 20, 50 or 100 that is kept while paging, sorting and filtering
- The activity detail panel of the course map darkens the page with Moodle's backdrop and keeps it from scrolling while open (a click on the backdrop, the × or Escape closes it), shows the activity's section and an "Open activity" link under its title, lays out its summary cards without gaps, uses the short level names "High grades" and "At risk", shortens the follow-up button to "Send a message (N students)", and only shows a trend when both periods have data, saying "There is no data from the previous period to compare with." otherwise instead of a rise from 0 %
- Each tab of the course report has a single "Download" button with a menu: the PDF and Excel of what the tab shows, with the tab's name, and the PDF and Excel of the course story (whole course, with the dates and group applied on the map), now offered in every tab; "Ask Jedomi" stays next to it
- The filters of the four report tabs sit in one row, in the same order (Period, Group, Grade level, then Metric on the map or Compare with on the before / after view), with Apply and Reset at the end; Period, Grade level and Compare with are drop-down lists, From and To show only for Custom, everything applies with Apply except Metric, which still recolours the map at once, and a download warns about any filter changed and not applied yet. Saved report links keep working
- The course report uses Moodle's own components: findings are a Moodle list with the priority only in its badge, the detail panel cards come from a template with Moodle progress bars, an info alert and Moodle's close button, the before / after figures are cards over a striped table, each map section folds and the daily trend of the hourly view can be hidden from its title, and the documentation page renders through a template
- The heat legend sits above the view, the filters panel no longer repeats the applied filters in a Showing card, and the note on students left out by the privacy policy shows below the panel even when it is closed
- A category of the institutional view with too little data shows one notice instead of four cards, and the reach reads with one decimal in the card, the Excel and the PDF
- The Availability and Privacy tabs of the plugin settings look like the rest of Moodle's settings: every setting is a standard row with its name, technical name, a drop-down list, a description that says what each option does and the default value, without option cards, coloured icons or a framed "Current effect" box. The stored settings and their values do not change. "Existing data" has a "Not decided yet" option, its default, and its list is disabled once the decision is applied. The option labels no longer say "(default)", since the row shows the default
- The course report has a side menu with its four views (course map, activity per hour, before / after, findings), with Moodle's list look and the chosen view highlighted, instead of tabs that wrapped to two rows; on narrow screens it becomes a "View" select. The right-hand column is gone: the title of each view is visible, with Excel, PDF, the course story (map) and "Ask Jedomi" next to it and the data age with "Refresh now" below, and the colour legend goes under the map or the hourly grid. The filters fold into a "Filters" panel above the view, closed by default and with what is applied on its summary line; it opens by itself when it has a notice to read. The views get the full width, and the before / after table no longer breaks activity names. Links with `#dchm-tab=` and the downloads with the applied filters work as before
- The PDF of each course tab (course map, activity by hour, before / after, findings) is told as a story: page 1 says the main figures in short sentences ("In short"), then one sentence per section, activity or finding ("Point by point"), with the report details only at its foot; then each table follows on its own page with just its title, and there is no "Filters" page. The sentences use the figures the tab already shows, in English and Spanish, and name no student; a group below the minimum size gets the same single sentence as the screen. The Excel files and the institutional PDF do not change
- The course download code is split into one class per tab, with no change in behaviour
- The follow-up message window is now Moodle's standard dialog: the same recipients, select all, editable subject and message, limits and messages, with Moodle's own keyboard, focus and screen reader handling; its texts are loaded as language strings instead of being embedded in the page
- The course map, its detail panel, the metric selector, the activity calendar and the availability settings load the texts they show from Moodle's language strings (`core/str`) in the user's language, instead of receiving them pre-rendered in the page; the page data no longer carries those texts
- The course report calls the server through Moodle web service functions with `core/ajax` instead of its own endpoints: "Refresh now" (`local_datacurso_heatmap_request_refresh`), the new data check (`_get_refresh_status`) and the "Calculating…" poll (`_get_snapshot_status`) keep their permission, availability, group and 5-minute checks and answer only the plugin's own error codes; `ajax/refresh.php`, `ajax/refresh_status.php` and `ajax/snapshot_status.php` are removed. The follow-up dialog lists the recipients and sends through `_get_intervention_recipients` and `_send_intervention`, with the same checks, rate limits, course lock and messages; `ajax/get_recipients.php` and `ajax/send_intervention.php` are removed. The report page functions are never offered to the AI assistant (the plugin must be upgraded: new services)
- The activity tracker sends its visit summaries to a new web service function, `local_datacurso_heatmap_save_visits` (AJAX, write, read-only session), through Moodle's `lib/ajax/service.php`: through `core/ajax` while the page is open, and as a keepalive request (or a beacon) with the same call when the student leaves. Background sends no longer extend the student's session and never send the page to the login screen. Login, session key, enrolment, role switch, consent, availability and rate limit checks are the same (the plugin must be upgraded: new service)
- Frustration has its own red colour scale on the course map, where more colour means a worse result, and the legend says so
- Every tab explains under its filters why consent leaves the report without figures, not only the course map
- The grade level help explains that students without a course total are in no level
- Every Spanish text uses the neutral "usted" register with correct accents
- Every Excel download (the four course tabs and the institutional view) is one plain sheet: the main table starts in row 1 with its header frozen, the other tables follow below it with their titles (the trend under the calendar, the summary under the before-after table, the summary, subcategories, cold activities and policy under the institutional courses table), each legend sits under its table, and a "Report details" block with the course, period, group, filters, data age, author, date and privacy minimum closes the sheet. The "Filters" sheet is gone and no cell is merged, so the table can be sorted and filtered
- The institutional view follows Moodle's look in one column: a line with the period and the data age, the policy and the status explanations in a collapsible "How this view is calculated", one **Download** button, four Moodle cards (participation, mean reach, courses with no activity, cold activities), and the subcategories and courses as Report Builder system reports with their own **Filters** button (name, and status with the number of courses of each), paging and, for the courses, Moodle's own table download. Tables sort by name only. Only reach is coloured, with the course map's heat scale, now shared in one class. The right-hand column is gone
- Each 30-day change of the institutional view says its base: when only some courses have data in both periods it reads "In 2 of 12 courses with data in both periods: from 100% to 7.1% (−92.9 percentage points)", instead of a bare "−92.9 points" next to a figure of all the courses; the downloads use the same wording
- The institutional download leaves out empty sections: the whole site no longer leads its Excel sheet with an empty "Courses" table (the subcategories go first), and the PDF runs from the summary to the detail on shared pages instead of one almost empty page per section
- Every PDF download shows its titles and column headers in the site theme's primary colour (the theme's compiled colour, otherwise its brand colour, otherwise Moodle's blue), with white or dark header text chosen by contrast; the heat scale keeps its fixed colours
- The README and the How it works and Technical reference guides describe release 1.0.2 in English and Spanish
- The README describes the AI analysis with Jedomi as it works today (requirements, the Ask Jedomi button, what the AI receives and never receives, how the functions answer and the known limits) and has a new Privacy and AI section; the DPIA template lists what Jedomi and the AI provider add to each request and the known gaps, and the consent notice no longer promises the minimum group size for the assistant
- Saving a visit reads the student's last reported time through a new index instead of all their visits (the plugin must be reinstalled: the visit table gains an index)
- Building the institutional view checks which courses have students in one query per category instead of several per course
- The README matches the current code in English and Spanish: seven settings tabs, the cleanup time limit, where consent is required, the AI analysis tab and the Ask Jedomi card, how follow-up returns and the weekly summary recipients are counted, the before/after sort, how the AI functions answer, and uninstalling before deleting the folder; the settings and download screenshots are retaken
- The Excel downloads are flatter: the main table has Excel's filter on its header row, the map lists one row per activity with its section and no section title rows, findings carry their priority in a new first column instead of group title rows, the days of the activity by hour view are real Excel dates, the map's times are rounded to the second, the institutional view names activity types in the reader's language and the coloured map column reads "Reach (views), coloured"
- The course story PDF tells more: it says whether participation, the change against the previous period and the path through the sections are good, fair or worrying, leads from one chapter to the next, names unnamed sections "Section N", gives the dates of the daily chart and explains a quiet stretch at its end, shows the suggestions as cards with icons (introducing activities not shown before with their section), ends with an "In short" chapter (the good, what worries and the first step) and fits the reading guide under it; the Excel does not change
- The institutional PDF (site and category) is told as a story before its tables: four figures read as good, fair or worrying (participation, mean reach, courses without activity, activities without visits), sentences that explain them and the change against the previous 30 days (only when both periods have data), the subcategories with data as bars (at most ten; those with too little data in one sentence), up to three courses that stand out and three that need attention (only courses with at least the minimum group size; no teacher is named), the activity types without visits and an "In short" closing; the summary and policy tables leave the PDF, and the Excel does not change
- The PDF of each course tab (course map, activity by hour, before / after, findings) opens with a story in pictures: big figures coloured by how they read (good, fair or worrying), a chart (the average of each section on the map, the 24 hours of the day, the reach before and after of the activities that moved the most), cards with the activity icons (the best and weakest activities on the map, the first finding of each group) and a closing with the good, what worries and the first step; the tables follow as before and the Excel files do not change
- README and README.es: every screenshot is retaken and annotated for the current views (side menu, single Download menu, AI analysis tab, follow-up and weekly summary), and the text says when the weekly summary is sent, that the report refreshes in the background when a student accepts the policy again, what Jedomi answers and that the AI tools say "no data" for a period without activity. Documentation only

### Fixed

- Before / after: when only one of the two periods has no activity (for example the default previous 30 days of a course in its first two months), the tab no longer shows the "Nobody entered the course on the dates chosen" welcome. It shows the table with the figures of the period that has data, "No data" in the columns of the empty period and in the change, and a notice that names the empty period with its dates. The welcome stays for the case where both periods are empty
- Course story: a course or group without tracked students (nobody enrolled, or no student who accepted the tracking) no longer ends in an error page; the story says there are no students. When a prepared view still counts more students than the course has today and the course is now under the minimum group size, the story hides every figure instead of showing "0 active students" next to the old figures
- AI answers: a period with no activity now says that no student took part (`activestudents` is 0) and no longer reads the students the report counts as participants; the overview gives `studentscounted`, `activestudents` and `activepercent` of the period and group, which answers what share of a group took part; the course story link comes with its text in the language of the user (`downloadlabel`)
- The answers of the AI tools tell when a period has no student activity (`meta.nodata`, notice `nodata`, an empty list) instead of listing 0 % for every activity or hour, and say that the figures are not the figures of the group asked for when that group is not available (notice `invalidgroup` with a message); the group parameter says to use the group id of the overview. No version change
- A student who withdrew the tracking consent and accepted the policy again is counted again in the course report right away: accepting the policy again now queues a background refresh of the prepared views of their courses in the consent scope (nothing is rebuilt in the student's request, and a first acceptance in objection mode queues nothing), which used to stay as they were until the course data changed
- Course tab PDFs: "In short" says what the figures mean (good, normal or worrying) instead of repeating them; long figures such as the before/after time shrink to fit their box (the time reads "6 min 36 s"); the report details never sit alone on a page; unnamed sections read "Section 1…N" on the map; the closing cards keep their "+", "!" and arrow icons and "The good" is real good news or says there is none; the activity-by-hour PDF adds the daily chart with its quiet stretch and tells the busiest single hour of one day apart from the busiest hour overall; an activity without data in the earlier period is shown as new, never as a gain
- Plugin settings: with one category chosen the availability summary reads in the singular ("Hidden in the category: X"), and the duration range error says "1 minute" instead of "1 minutes"
- Downloads: every Excel column and header wraps its text; nested activities use Excel's own indent instead of leading spaces; the course story Excel of a period without activity has only the "no data" sentence, and its PDF prints that sentence once; a single day reads "On 4 November 2026" in the course story; the hourly activity download of a single day has no trend table; the findings PDF counts only the period's findings in "the other N findings"; activities without measured time show "—" in the before/after view and its downloads instead of "0 minutes"
- Institutional view: the sort and page links of its tables stay on the view of the same category (also opened in a new tab or without JavaScript); a category that does not exist shows Moodle's error page with a way back (404) instead of an exception; the site level offers Report Builder's own download of the subcategory table; Excel table headers use the theme colour of the PDF headers, and the Excel reach cell displays like the card ("80,0 %")
- Every percentage of the report is written the same way on screen, in the PDF and in the Excel text, in the user's language ("95 %", "+125 %" and a decimal comma in Spanish), and the Excel percent cells display the same way
- Course view: the story buttons come in the same order as the downloads (Excel, PDF); the before/after time pair stays on one line when there is room; Moodle's "?" button no longer covers the end of the before/after table; the before/after filters show a single "Current period" title and the filter groups use the full width; a link to a view (`#dchm-tab=compare`) no longer shows the course map for a moment before the view opens
- After a failed save, the plugin settings page opens on the tab that holds the error instead of General
- Institutional PDF: the courses that stand out and those that need attention also come from the subcategories (so the site PDF names them too), only from categories the user may see in the institutional view; each chapter after the first opens with a short sentence that leads into it; a short table no longer leaves a few rows alone on the last page, and a long table repeats its title as "(continued)" and its column header on every page it runs onto
- Numeric plugin settings reject values outside their limits on save with Moodle's standard error (for example inactivity 99999 or retention 0), using the limits their descriptions already give
- The availability summary says no course or category has been chosen yet instead of "0 course(s)" or "categories: .", and uses proper singular and plural sentences
- The plugin settings keep a space between a description's list and the next setting
- Back, Forward or a hash typed by hand switch the view of the course report; opening a view adds a history entry
- The institutional view no longer scrolls sideways on a phone, and an unknown category shows Moodle's invalid category error instead of a database error
- The course story Excel shows the change against the previous period without a literal apostrophe, written like the PDF card
- An Excel of a view with nothing to tell writes the same no-data sentence as its PDF instead of a table of dashes
- The findings badge counts only the findings of the chosen period, not the before / after trends
- Ask Jedomi stays level with the download buttons when a note appears under them, and the active menu item shows its keyboard focus
- Course tab PDFs: a table of one-line rows that would leave two or three rows on an almost empty last page (the daily trend of a 30 or 31 day range) uses slightly shorter rows and ends on fewer pages; a tab with nothing to tell (no data, no students, below the minimum group size) prints only its sentence, without empty tables
- Findings: the story and the "no findings" sentence count only the findings of the chosen period; the before / after trends are told apart and say they compare the two periods of the before / after tab (also on screen), and "the other N findings" is said only after some were listed
- Course story: the change figure of the PDF shows its arrow instead of a missing-glyph box; the Excel fills the reading depth only for pages, books and files, like the PDF, and shows "—" without a previous period
- Durations read in full words in English too ("6 minutes 23 seconds", "0 minutes"), like in Spanish; the before / after story opens with full sentences
- Decimals in the findings use the language's decimal separator ("7,3" in Spanish), like the map and the detail panel
- The before / after story says which period has no activity instead of telling every activity "went up from 0 %"; the activity by hour story of a single day speaks of that day
- The before / after downloads name "Period B" also when the default range (the previous period) is used
- The summary of the before / after Excel shows the reach change in words ("from 39% to 54% (+15 points, +38%)") instead of a bare number, and its labels wrap
- Long section and activity names wrap in the Excel of the course map, the before / after and the findings
- Durations use the singular of each unit in every language ("4 minutos 1 segundo" instead of "4 minutos 1 segundos"), on the map, the findings, the downloads and the course story
- The course story tells the reading depth only for pages, books and files; each suggestion names the activity its finding is about and why; a course without students or a period without activity says so in one sentence instead of zero figures or a 100% drop; the daily chart names the month under its first day and where a month starts
- A course story link with a tampered period, or the story button with an unknown format, returns to the report with a notice instead of an error page
- The institutional summary for the AI assistant now says in `meta.pending` that its figures are still being prepared, as the course answers do, so Jedomi asks again instead of answering without figures; the root `pending` field stays
- In the before/after tab, changing the period with "Previous period" selected compares with the period right before the new one: before, the old comparison dates were still sent as a custom range, overlapped the new period and left the tab empty. "Custom" uses the typed dates as before, old links that carry comparison dates keep working as a custom range, and choosing "Previous period" after a custom range is no longer blocked by the custom date limits
- When the comparison cannot run (an invalid or overlapping custom range), the before/after tab shows the error message instead of an empty panel
- The "Ask Jedomi" card is back where the former AI analysis card was, at the end of the right-hand column with its same layout, instead of flush against the download card
- The AI findings for one grade level inside a group count the students of that grade level in the group: under the minimum group size no finding is returned (before, the whole group was counted and the findings were returned). Findings computed over every student of the group are still listed, as in the Findings tab, and each finding now says whom it was computed over (`scope`), with an `allstudentsfindings` notice
- The last 90 days of a whole course are prepared in the background and then shown: before, the report stayed on "Calculating…" and the AI functions answered "pending" forever, because the background build only prepared the standard views. The same happened to the default period of a course that started exactly 90 days ago
- The first before/after comparison of a large course with no prepared period answers at once that it is being prepared and prepares both periods in the background, instead of computing them in the request for several seconds; small courses still compute it right away, with the same figures
- The activity detail for the AI compares with the previous period of the same number of whole days, also across a clock change, writes its dates as YYYY-MM-DD, and prepares the previous period and the findings together with the period, so one background build is enough
- The aggregation takes a stable time on large courses: it reads the existing daily totals by course and day only, so the database can no longer pick a plan that reads every daily row of the course on each batch
- Two follow-up messages sent at the same time in a course can no longer both pass the waiting time and daily limits
- The institutional view shows "No students" for a tracked course without enrolled students that never had data, as its legend defines, instead of "No activity"
- After "Refresh now", a teacher limited to one group sees the report reload once that group's views are rebuilt
- A queued report build counts a group's current members, even in a long-running cron process
- A group's report views are rebuilt when a student joins or leaves the group, and a deleted group's views are dropped
- The availability summary in the settings names the selected categories as soon as the page opens
- After the comparison page reloads (for example after choosing another period), the table keeps the sort chosen on its "Reach change" header, so the table and the next download always show the same order
- The weekly digest introduction reads correctly with its period in Spanish ("los hallazgos más relevantes del … al …") and in English ("findings from … to …")
- When a teacher declines the consent policy with "Delete" selected, only the data recorded about them as a student is erased: the follow-up messages they sent keep their name and stay in their privacy export
- A student's privacy export of daily totals no longer includes a clicks field that the plugin does not record nor declare
- Right after the minimum group size is raised, a report view prepared under the old minimum is computed again instead of being shown while it is rebuilt, so the activity detail panel never compares a grade level smaller than the new minimum
- Right after the consent mode or the consent policy changes, report views and institutional figures prepared under the old settings are computed again instead of being shown while they are rebuilt, so no report counts students the new consent settings leave out
- A confirmed deletion of data collected before consent completes once the policy is valid again
- Keeping the data collected before consent is recorded as a final, dated decision
- The site privacy declaration, the DPIA and the consent notice describe only the data 1.0.2 records
- Spanish variants receive the Spanish model documents
- Visit summaries sent when leaving a page stay queued until the site confirms them
- The course start shortcut of a course that has not started shows only today, so the report opens
- Each tab announces when an invalid date is replaced by the default period
- The map metric is kept when another tab applies a filter
- Frustration counts only clicks on elements that look clickable, and a burst only once
- The detail panel trend compares the map period with the period of the same length right before it
- An activity with views but no measured time shows "No data" instead of "0 min"
- An availability change reaches the institutional view on the next cron run
- The before / after row time is an average per student, like its indicator
- The follow-up recipients list only the students of the chosen grade level
- Only returns within 7 days of a follow-up message are counted
- The site-wide institutional download leaves out the front page
- The weekly summary uses the 20 most recent courses that have findings
- Requesting the AI analysis keeps every tab filter and the active tab
- The aggregate retention is raised with the retention period so it is never lower
- The data health tab warns that the aggregation is not running when its task is disabled
- Labels and other items without their own page are left out of the course map
- The detail panel says there are no grade levels to compare when the course has no course total, instead of blaming privacy
- The institutional view percentages use the decimal separator of the user's language
- The link of the course unavailable notice opens the Availability tab of the settings
- The consent note reads in the singular when one student is left out
- A selected Frustration metric is kept when the page reloads
- Course report and institutional view: "Apply" and "Reset" stay together at the right end of the filters row (on the course map and before / after views they wrap to the right of the next line); the "Download" menu is wide enough for its group headers to fit on one line on a computer and still fits a phone; the institutional "Download" menu lists PDF first and then Excel, like the course report

## 1.0.2

**Compatibility note:** This version is compatible from **Moodle 4.5** to **Moodle 5.1**.

**Upgrade note:** The database tables are now defined only in `db/install.xml`, with no upgrade steps. 1.0.2 changes the tables, so it must be installed by reinstalling the plugin: uninstall it (its data is deleted), add the new folder and run the upgrade. Settings return to their defaults

### Changed

- The tracker sends one summary per visit (active time and deepest scroll) instead of one event per gesture, and keeps unsent summaries in the browser to send them on the next visit
- Mouse movement now counts as activity for active time
- The report no longer has a row for the course page: only activities are measured
- Comparison changes show both points and percent, for example "from 75 % to 35 % (−40 points, −53 %)", biggest drop first
- Every finding uses the same severity rule
- The grade filter is called "Grade level" instead of "Cohort", and the calendar tab "Activity per hour", with hours outside the available period marked
- Findings, details and each tab name the period they cover
- Follow-up messages ask for confirmation, announce the wait before the next one and show who came back to the activity
- The report and its settings explain how student consent works
- The institutional view only computes tracked courses with data, and its texts were completed and corrected
- Spanish texts use a neutral register
- Faster report pages: each activity is sent once in the page data, pending views are polled once per group, and the health panel estimates row counts
- The development seed script only runs on sites with developer debugging, creates realistic data, accepts smaller loads and can remove everything it created
- The README states the PHP versions each Moodle release supports
- Each page visit is stored as one row, updated in place as the visit reports new segments, instead of one row per backup send; events from cached earlier tracker scripts are still accepted
- The aggregation reads and writes by batch and writes its progress marks once per batch, so its cost no longer grows row by row with the volume
- Deleting a course deletes its visits and aggregates in batches in a background task instead of one long statement during the deletion

### Fixed

- "Log in as" sessions are never tracked as the impersonated student
- Follow-up message recipients respect the minimum group size
- Reported active time can no longer exceed the real elapsed time
- Average time only counts students the tracker measured
- A page that fits the screen counts as fully read, the map shows the median scroll, and metrics without data show "no data"
- Course, activity, category and group names are no longer escaped twice
- An intervention return only counts on the activity of the message
- The frustration card counts frustrated students and averages over them, and frustration capture stays off until enabled
- The existing-data choice in the privacy settings is frozen once its purge is done
- A teacher without a group in a separate-groups course no longer triggers a whole-course calculation by polling the report
- The per-minute event limit applies to each student across all courses, not per course
- Follow-up messages have a length limit (subject 255 characters, message 4000), and the send endpoint only returns known error codes
- Follow-up messages and their recipients older than the aggregate retention are deleted, as are snapshots, course revisions and category rollups of deleted courses and categories, and course revisions of courses not viewed for a long time

### Security

- Report and institutional downloads require the session key, so a link from another site cannot trigger them

### Removed

- Runtime checks and fallbacks for tables and columns the plugin always installs
- The GitHub Actions workflow: continuous integration runs on Jenkins (`Jenkinsfile.moodleplugin`), which is left out of release archives
- The upgrade steps file: the schema lives only in the install definition
- Data no report read: the per-kind frustration table, the element selector, the hourly seconds, the modification times of daily and course revision rows, and the snapshot build durations
- Redundant database indexes already covered by longer ones
- The "Clicks" track type, which the tracker no longer captures

## 1.0.1

- Privacy: erasing a whole course now also removes the sender from the follow-up messages sent in it. Before, the teacher's user id stayed on those rows. The rows themselves stay, because they only hold counts.
- Privacy: the metadata now declares the rule parameters of a follow-up message and the last update time of the daily aggregates, and the export of sent follow-ups includes those parameters.
- Withdrawing consent now also anonymises the sender of the follow-up messages in courses where the user only sent messages and has no other data.
- The freshness text of the institutional view follows the same rule as the report: the older of the build time and the last completed aggregation, or unknown if none is recorded.
- The "Data from ... ago" text on the report is now based on the last completed aggregation, or on the snapshot build time if that is older. Before, a snapshot built today from aggregates that cron had not refreshed for days showed as new. With no aggregation recorded yet, the report shows that the freshness is unknown.

## 1.0.0

First stable release. Supports Moodle 4.5 to 5.1.

- Maturity is now stable, and version.php declares the supported range 4.5 to 5.1.
- Privacy: a data export now includes every open follow-up message a student received. Before, only one came back when a student had several.
- Privacy: the metadata declares that follow-up messages and the weekly summary go through core_message.
- Uninstalling removes the weekly summary user preference, which core does not clean up.
- Queries that took a whole population or recipient list in one IN clause now work in chunks, so large courses stay within database parameter limits.
- Two requests creating the same course revision row at the same time no longer end in an error. The second one updates the row instead.
- The data passed to the report page script is escaped, so an activity or section name cannot break out of it.
- The calendar and comparison notices for small groups show the configured minimum instead of a fixed 5.
- amd/build is now produced by Moodle's grunt task, minified and with real source maps.
- Full GPL headers in every file and other code style fixes.
- New README in English and Spanish.
- Rewrote the model consent notice and the DPIA template. The DPIA now lists every collected signal (clicks, scroll depth, active time, rage and dead clicks) and covers follow-up messages and the weekly summary sent through Moodle messaging.
- The AI analysis card now says that the analysis is not available on the site yet, instead of asking teachers to implement a provider.
- The retention task is now called "Delete expired heatmap data". The old name mentioned a fixed 90 days.
- Wording fixes in the English and Spanish strings. Removed strings that were no longer used.
- Fixed the example context of the institutional template, which closed its comment early in the template library.

## 0.10.1

- Snapshots: a view that is still missing when the page polls for it is now built during the poll, so the report no longer waits on cron.
- Snapshots: the session lock is released before polling, and a Retry button appears if polling gives up.
- Institutional view: fixed a renderer TypeError and missing `filelib.php` requires in the export pages.
- Institutional view: per-course suppression now uses the current minimum cohort size, even if it was raised after the nightly build.

## 0.10.0

- New institutional view per category and for the whole site: participation, mean reach, courses without activity, cold activities, 30-day trend, subcategories and a course list filtered by status.
- Institutional export to Excel and PDF.
- Nightly institutional build with a time budget, continued by ad hoc tasks.
- New capability `local/datacurso_heatmap:viewinstitutional`, given to managers.
- The download card moved to the right-hand column of the report, under the refresh button.
- Snapshot cleanup no longer removes institutional rows.

## 0.9.0

- Weekly summary for teachers with the top findings of the courses whose report they opened recently. It can be turned off site-wide or per user.
- New finding: students who submitted an activity without viewing the material before it in its section.
- AJAX endpoints run their POST-only check after Moodle is loaded.
- Calendar weekday labels are computed once per page.
- Code style and static analysis fixes.

## 0.8.0

- Optional consent based on a `tool_policy` policy, with two modes: requires authorization, or notice and objection.
- Withdrawing consent deletes the student's data, or only stops tracking if the site keeps it.
- One-time decision on data collected before consent was turned on, with a background purge.
- New Privacy settings tab, a privacy note for teachers in the report, and a page with a model consent notice and a DPIA template in English and Spanish.

## 0.7.0

- The component is now `local_datacurso_heatmap` (it was `local_datcursoheatmap`). A new install adopts the data, settings, permissions and tasks of the old one.
- Excel and PDF downloads of each report tab, matching the filters on screen.
- The report keeps one view state per tab and respects separate groups in downloads.
- Excel exports use real number formats. PDF headers wrap correctly and finding labels are translated.
- The report follows the theme's colour mode instead of the operating system's, and activity icons stay readable on every heat level.
- Singular and plural forms in freshness labels and counts.

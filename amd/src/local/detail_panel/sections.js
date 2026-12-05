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
// along with Moodle. If not, see <http://www.gpl.org/licenses/>.

/**
 * The content sections of the detail panel: the metric-card grid of an activity or a section,
 * the cohort comparison, the trend line, the related findings and a book's chapters.
 *
 * Every value comes from the activity's own `detail` object in the page's JSON island, every
 * label from the texts {@see module:local_datacurso_heatmap/local/detail_panel/strings} loads.
 * The cards are rendered from templates/detail_card.mustache; everything else is set via
 * `textContent`.
 *
 * @module     local_datacurso_heatmap/local/detail_panel/sections
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {buildCohortRow, cardContext, hideSection, renderCards} from 'local_datacurso_heatmap/local/detail_panel/elements';
import {fill} from 'local_datacurso_heatmap/local/detail_panel/strings';

/**
 * The reach card of an activity: its percentage, how many students it reached and a bar.
 *
 * @param {Object} detail The activity's detail.
 * @param {Object<string, string>} strings The panel's texts.
 * @return {Object} The card context.
 */
const reachCard = (detail, strings) => {
    if (typeof detail.reachpct !== 'number') {
        return cardContext(strings.reachlabel, strings.nodata, null, null);
    }
    const sub = fill(strings.reachsub, {reach: detail.reachcount, population: detail.reachpopulation});
    return cardContext(strings.reachlabel, fill(strings.percent, detail.reachpct), sub, detail.reachpct);
};

/**
 * The scroll-depth card of an activity, or its "no scroll data" card.
 *
 * @param {Object} detail The activity's detail.
 * @param {Object<string, string>} strings The panel's texts.
 * @return {Object} The card context.
 */
const scrollCard = (detail, strings) => {
    if (!detail.hasscrolldata) {
        return cardContext(strings.scrolllabel, strings.scrollnodata, null, null);
    }
    return cardContext(strings.scrolllabel, fill(strings.percent, detail.scrollpct), null, detail.scrollpct);
};

/**
 * Fill the "Resumen" grid of one activity: reach, average time, scroll depth and, when there is
 * data, frustration.
 *
 * @param {Element} cards The grid.
 * @param {Object} detail The activity's detail.
 * @param {Object<string, string>} strings The panel's texts.
 * @return {Promise<void>} Resolved once the cards are on the page.
 */
export const renderActivityCards = (cards, detail, strings) => {
    // The headline value is the formatted duration only ("23 mins 2 secs"), never the sentence.
    let avgtime = strings.nodata;
    if (detail.hasavgtimetext) {
        avgtime = detail.avgtimeduration;
    }
    const contexts = [
        reachCard(detail, strings),
        cardContext(strings.avgtimelabel, avgtime, strings.avgtimesub, null),
        scrollCard(detail, strings),
    ];
    if (detail.hasfrustrationtext) {
        const count = String(detail.frustrationcount || 0);
        contexts.push(cardContext(strings.frustrationlabel, count, detail.frustrationtext, null));
    }
    return renderCards(cards, contexts);
};

/**
 * Fill the grid of a section: one card per activity, with its reach and average time.
 *
 * @param {Element} cards The grid.
 * @param {Object[]} activities The section's own activities.
 * @param {Object<string, string>} strings The panel's texts.
 * @return {Promise<void>} Resolved once the cards are on the page.
 */
export const renderSectionCards = (cards, activities, strings) => {
    const contexts = activities.map(activity => {
        const detail = activity.detail || {};
        let value = strings.nodata;
        let barpct = null;
        if (typeof detail.reachpct === 'number') {
            value = fill(strings.percent, detail.reachpct);
            barpct = detail.reachpct;
        }
        let sub = null;
        if (detail.hasavgtimetext) {
            sub = detail.avgtimeduration;
        }
        return cardContext(activity.name || '', value, sub, barpct);
    });
    return renderCards(cards, contexts);
};

/**
 * Show the "High grades vs. At risk" comparison, its privacy note when it is hidden, or nothing.
 *
 * @param {?Element} section The cohort section.
 * @param {?Element} body Its body.
 * @param {Object} detail The activity's detail.
 * @param {Object<string, string>} strings The panel's texts.
 */
export const renderCohort = (section, body, detail, strings) => {
    if (!body || (!detail.cohortcompareavailable && !detail.hascohorthiddentext)) {
        hideSection(section, body);
        return;
    }
    body.innerHTML = '';
    if (detail.cohortcompareavailable) {
        // Short names on screen, so they never wrap; the section heading already says "Reach".
        const highlabel = `${strings.cohortreachlabel} – ${strings.cohorthigh}`;
        const risklabel = `${strings.cohortreachlabel} – ${strings.cohortrisk}`;
        body.appendChild(buildCohortRow(strings.cohorthigh, fill(strings.percent, detail.highreachpct),
            detail.highreachpct, highlabel));
        body.appendChild(buildCohortRow(strings.cohortrisk, fill(strings.percent, detail.riskreachpct),
            detail.riskreachpct, risklabel));
        const timeline = document.createElement('p');
        timeline.className = 'local-datacurso-heatmap-detail-cohort-time';
        timeline.textContent = detail.cohorttext || '';
        body.appendChild(timeline);
    } else {
        const note = document.createElement('p');
        note.className = 'local-datacurso-heatmap-detail-cohort-hidden';
        note.textContent = detail.cohorthiddentext;
        body.appendChild(note);
    }
    if (section) {
        section.hidden = false;
    }
};

/**
 * Show the trend against the previous period with its arrow, the "no data from the previous
 * period" sentence without an arrow, or hide the section. The rule lives in PHP
 * (report_page::detail_trend()): this only paints what it decided.
 *
 * @param {?Element} section The trend section.
 * @param {?Element} body Its body.
 * @param {Object} detail The activity's detail.
 */
export const renderTrend = (section, body, detail) => {
    if (!body || (!detail.hastrendtext && !detail.hastrendnodatatext)) {
        hideSection(section, body);
        return;
    }
    body.innerHTML = '';
    if (!detail.hastrendtext) {
        const note = document.createElement('span');
        note.textContent = detail.trendnodatatext;
        body.appendChild(note);
        if (section) {
            section.hidden = false;
        }
        return;
    }
    const arrow = document.createElement('span');
    arrow.className = 'text-danger font-weight-bold fw-bold mr-1 me-1';
    arrow.textContent = '↓';
    if (detail.trendpositive) {
        arrow.className = 'text-success font-weight-bold fw-bold mr-1 me-1';
        arrow.textContent = '↑';
    }
    arrow.setAttribute('aria-hidden', 'true');
    const text = document.createElement('span');
    text.textContent = detail.trendtext;
    body.appendChild(arrow);
    body.appendChild(text);
    if (section) {
        section.hidden = false;
    }
};

/**
 * List the given findings, hiding the section when there is none.
 *
 * @param {?Element} section The findings section.
 * @param {?Element} list Its list.
 * @param {string[]} findings The findings' texts.
 */
export const renderFindings = (section, list, findings) => {
    if (!section || !list) {
        return;
    }
    list.innerHTML = '';
    findings.forEach(text => {
        const li = document.createElement('li');
        li.textContent = text;
        list.appendChild(li);
    });
    section.hidden = findings.length === 0;
};

/**
 * List a book's chapters, each with its own pre-formatted figures.
 *
 * @param {?Element} section The chapters section.
 * @param {?Element} list Its list.
 * @param {Object} detail The activity's detail.
 */
export const renderChapters = (section, list, detail) => {
    hideSection(section, list);
    if (!detail.haschapters || !Array.isArray(detail.chapters) || !detail.chapters.length || !section || !list) {
        return;
    }
    detail.chapters.forEach(chapter => {
        const li = document.createElement('li');
        li.textContent = (chapter.title || '') + ': ' + (chapter.text || '');
        list.appendChild(li);
    });
    section.hidden = false;
};

/**
 * The subsections among a section's children.
 *
 * @param {?Object} section A section of the island tree.
 * @return {Object[]} Its child sections.
 */
const childSections = section => {
    if (!section || !Array.isArray(section.children)) {
        return [];
    }
    return section.children.filter(child => child && child.issection);
};

/**
 * Find one section (or nested subsection) by id in the JSON island's own `sections` tree, the
 * same tree the course map itself is built from.
 *
 * @param {Array} sections Sections to search.
 * @param {string|number} id Section id to find.
 * @return {?Object} The matching section, or null.
 */
export const findSectionById = (sections, id) => {
    if (!Array.isArray(sections)) {
        return null;
    }
    for (const section of sections) {
        if (section && String(section.id) === String(id)) {
            return section;
        }
        const nested = childSections(section);
        const found = findSectionById(nested, id);
        if (found) {
            return found;
        }
    }
    return null;
};

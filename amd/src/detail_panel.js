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
 * Per-activity detail panel:
 * opens on a `dchm:select` event dispatched by local_datacurso_heatmap/map, renders a "Resumen"
 * metric-card grid (reach, average time, scroll depth, frustration), an optional highlighted
 * "N students have not opened this yet" callout, an optional "Notas altas vs. En riesgo" cohort
 * comparison (two bars), an optional trend section (vs. the previous period) and related findings
 * -- all already resolved server-side into the cm's own `detail` object in the page's JSON island
 * (no extra request), and never links to or acts on the course.
 *
 * Every value rendered here is set via `textContent` (never `innerHTML` on anything derived from
 * the JSON island's own strings), so an activity/section name or an AI-adjacent string can never
 * inject markup into the page.
 *
 * @module     local_datacurso_heatmap/detail_panel
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Read and parse the `dchm-data` JSON island, if present and valid.
 *
 * @param {Element} root Report root element.
 * @return {?Object} Parsed data, or null.
 */
const readIsland = root => {
    const island = root.querySelector('[data-region="dchm-data"]');
    if (!island) {
        return null;
    }
    if (island.dchmParsed === undefined) {
        // Parsed once per page: every module reading the island shares this one result.
        try {
            island.dchmParsed = JSON.parse(island.textContent);
        } catch (exception) {
            island.dchmParsed = null;
        }
    }
    return island.dchmParsed;
};

/**
 * Elements a focus trap should cycle through, in DOM order. `querySelectorAll` may be absent on a
 * bare test stub, in which case there is nothing to trap focus within and an empty list is
 * returned rather than throwing.
 *
 * @param {Element} panel Detail panel element.
 * @return {Element[]} Focusable descendants, in document order.
 */
const focusableIn = panel => {
    if (typeof panel.querySelectorAll !== 'function') {
        return [];
    }
    const selector = 'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), ' +
        'textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
    return Array.from(panel.querySelectorAll(selector));
};

/**
 * Build one metric-card element (item 3: "Resumen" grid, 2 columns desktop / 1 mobile via CSS).
 *
 * @param {string} label Card label (already localized).
 * @param {string} value Big headline value (already formatted).
 * @param {?string} sub Secondary, smaller line under the value, or null/undefined to skip.
 * @param {?number} barpct A 0-100 bar percentage, or null/undefined for no bar.
 * @return {Element} The card element.
 */
const buildCard = (label, value, sub, barpct) => {
    const card = document.createElement('div');
    card.className = 'local-datacurso-heatmap-detail-card';
    const labelEl = document.createElement('span');
    labelEl.className = 'local-datacurso-heatmap-detail-card-label';
    labelEl.textContent = label;
    const valueEl = document.createElement('span');
    valueEl.className = 'local-datacurso-heatmap-detail-card-value';
    valueEl.textContent = value;
    card.appendChild(labelEl);
    card.appendChild(valueEl);
    if (typeof barpct === 'number') {
        const bar = document.createElement('span');
        bar.className = 'local-datacurso-heatmap-detail-bar';
        const fill = document.createElement('span');
        fill.className = 'local-datacurso-heatmap-detail-bar-fill';
        fill.style.width = Math.max(0, Math.min(100, barpct)) + '%';
        bar.appendChild(fill);
        card.appendChild(bar);
    }
    if (sub) {
        const subEl = document.createElement('span');
        subEl.className = 'local-datacurso-heatmap-detail-card-sub';
        subEl.textContent = sub;
        card.appendChild(subEl);
    }
    return card;
};

/**
 * Build one labelled cohort bar row (item 3: "Notas altas vs. En riesgo").
 *
 * @param {string} label Row label (already localized).
 * @param {string} value Displayed value text alongside the bar.
 * @param {number} barpct A 0-100 bar percentage.
 * @return {Element} The row element.
 */
const buildCohortRow = (label, value, barpct) => {
    const row = document.createElement('div');
    row.className = 'local-datacurso-heatmap-detail-cohort-row';
    const labelEl = document.createElement('span');
    labelEl.className = 'local-datacurso-heatmap-detail-cohort-label';
    labelEl.textContent = label;
    const bar = document.createElement('span');
    bar.className = 'local-datacurso-heatmap-detail-bar';
    const fill = document.createElement('span');
    fill.className = 'local-datacurso-heatmap-detail-bar-fill';
    fill.style.width = Math.max(0, Math.min(100, barpct)) + '%';
    bar.appendChild(fill);
    const valueEl = document.createElement('span');
    valueEl.className = 'local-datacurso-heatmap-detail-cohort-value';
    valueEl.textContent = value;
    row.appendChild(labelEl);
    row.appendChild(bar);
    row.appendChild(valueEl);
    return row;
};

/**
 * Initialise the detail panel.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.detailInitialised) {
        return;
    }
    const panel = root.querySelector('[data-region="detail-panel"]');
    if (!panel) {
        return;
    }
    root.dataset.detailInitialised = '1';

    const backdrop = root.querySelector('[data-region="detail-backdrop"]');
    const data = readIsland(root) || {};
    const cmsbyid = new Map((Array.isArray(data.cms) ? data.cms : []).map(cm => [String(cm.cmid), cm]));
    const nodatalabel = (data.labels && data.labels.nodata) || '—';
    const strings = data.detailstrings || {};

    const icon = panel.querySelector('[data-region="detail-icon"]');
    const title = panel.querySelector('[data-region="detail-title"]');
    const cards = panel.querySelector('[data-region="detail-cards"]');
    const callout = panel.querySelector('[data-region="detail-callout"]');
    const cohortsection = panel.querySelector('[data-region="detail-cohort"]');
    const cohortbody = panel.querySelector('[data-region="detail-cohort-body"]');
    const trendsection = panel.querySelector('[data-region="detail-trend"]');
    const trendbody = panel.querySelector('[data-region="detail-trend-body"]');
    const findingssection = panel.querySelector('[data-region="detail-findings"]');
    const findingslist = panel.querySelector('[data-region="detail-findings-list"]');
    const chapterssection = panel.querySelector('[data-region="detail-chapters"]');
    const chapterslist = panel.querySelector('[data-region="detail-chapters-list"]');
    const closebutton = panel.querySelector('[data-region="detail-close"]');
    const closeiconbutton = panel.querySelector('[data-region="detail-close-icon"]');
    const intervenesection = panel.querySelector('[data-region="detail-intervene"]');
    const intervenebutton = panel.querySelector('[data-region="detail-intervene-button"]');
    const intervenehistory = panel.querySelector('[data-region="detail-intervene-history"]');

    let trigger = null;
    let currentcm = null;
    // While the intervention "send a message" dialog
    // (amd/src/intervention_modal.js) is open over this drawer, this drawer's OWN Escape (closes
    // the drawer) and Tab (focus trap) handling must be suspended -- otherwise a keystroke meant
    // for the nested dialog could also be acted on here, and this drawer's trap could steal focus
    // back from the dialog's own restore-focus-to-opener step on close. Same decoupled root-event
    // convention as `dchm:select`/`dchm:intervene`.
    let modalsuspended = false;

    const setOpenVisual = open => {
        // A bare test stub's panel/backdrop may have no real classList; guard rather than throw.
        if (panel.classList) {
            panel.classList.toggle('local-datacurso-heatmap-detail-open', open);
        }
    };

    const close = () => {
        panel.hidden = true;
        setOpenVisual(false);
        if (backdrop) {
            backdrop.hidden = true;
        }
        if (trigger && typeof trigger.focus === 'function') {
            trigger.focus();
        }
        trigger = null;
    };

    /**
     * Hide a section and clear its body, the shared shape for every optional section below.
     *
     * @param {?Element} section The section element, or null on a bare test stub.
     * @param {?Element} body The body element to clear, or null.
     */
    const hideSection = (section, body) => {
        if (section) {
            section.hidden = true;
        }
        if (body) {
            body.innerHTML = '';
        }
    };

    /**
     * The shared tail every "open" path (an activity or a section, item 3) ends
     * with: show the panel/backdrop, and move focus inside it.
     */
    const finishOpen = () => {
        panel.hidden = false;
        if (backdrop) {
            backdrop.hidden = false;
        }
        setOpenVisual(true);

        const focusable = focusableIn(panel);
        const first = focusable[0] || closeiconbutton || closebutton;
        if (first && typeof first.focus === 'function') {
            first.focus();
        }
    };

    const open = cm => {
        if (!cm) {
            return;
        }
        trigger = (typeof document.activeElement !== 'undefined') ? document.activeElement : null;
        currentcm = cm;
        const detail = cm.detail || {};

        if (title) {
            title.textContent = cm.name || '';
        }
        if (icon) {
            if (cm.iconurl) {
                icon.src = cm.iconurl;
                icon.hidden = false;
            } else {
                icon.hidden = true;
            }
        }

        if (cards) {
            cards.innerHTML = '';
            const hasreachdata = typeof detail.reachpct === 'number';
            cards.appendChild(buildCard(
                strings.reachlabel || 'Reach',
                hasreachdata ? detail.reachpct + '%' : nodatalabel,
                hasreachdata
                    ? (strings.reachsub || '').replace('{reach}', detail.reachcount)
                        .replace('{population}', detail.reachpopulation)
                    : null,
                hasreachdata ? detail.reachpct : null
            ));
            cards.appendChild(buildCard(
                strings.avgtimelabel || 'Average time',
                // The card's headline value is the formatted DURATION
                // only ("23 mins 2 secs"), never the full sentence -- `avgtimetext` (the sentence)
                // is a different, separate field, not used here.
                detail.hasavgtimetext ? detail.avgtimeduration : nodatalabel,
                strings.avgtimesub || null,
                null
            ));
            cards.appendChild(buildCard(
                strings.scrolllabel || 'Scroll depth',
                detail.hasscrolldata ? detail.scrollpct + '%' : (strings.scrollnodata || nodatalabel),
                null,
                detail.hasscrolldata ? detail.scrollpct : null
            ));
            if (detail.hasfrustrationtext) {
                cards.appendChild(buildCard(
                    strings.frustrationlabel || 'Frustration',
                    String(detail.frustrationcount || 0),
                    detail.frustrationtext,
                    null
                ));
            }
        }

        if (detail.hasnotyettext && callout) {
            callout.textContent = detail.notyettext;
            callout.hidden = false;
        } else {
            hideSection(callout, null);
        }

        // Intervention action: "Enviar mensaje a los N estudiantes que aún no
        // abren esta actividad" -- only ever shown for a real activity the viewer may intervene
        // on (`detail.showintervene`, resolved server-side, never inferred here from notyetcount
        // alone, since capability is not something this module can check on its own).
        if (detail.showintervene && intervenesection && intervenebutton) {
            intervenebutton.textContent = detail.intervenetext || '';
            // The wait between sends is announced on the button itself.
            intervenebutton.disabled = Boolean(detail.intervenedisabled);
            intervenebutton.hidden = false;
            intervenesection.hidden = false;
        } else {
            if (intervenebutton) {
                intervenebutton.hidden = true;
            }
            hideSection(intervenesection, null);
        }
        if (detail.hasinterventionhistory && intervenehistory) {
            intervenehistory.innerHTML = '';
            (detail.interventionhistory || []).forEach(text => {
                const line = document.createElement('p');
                line.textContent = text;
                intervenehistory.appendChild(line);
            });
            intervenehistory.hidden = false;
        } else {
            hideSection(intervenehistory, null);
        }

        if (detail.cohortcompareavailable) {
            cohortbody.innerHTML = '';
            cohortbody.appendChild(buildCohortRow(
                (strings.cohortreachlabel || 'Reach') + ' – ' + (strings.cohorthigh || 'High grades'),
                detail.highreachpct + '%', detail.highreachpct
            ));
            cohortbody.appendChild(buildCohortRow(
                (strings.cohortreachlabel || 'Reach') + ' – ' + (strings.cohortrisk || 'At risk'),
                detail.riskreachpct + '%', detail.riskreachpct
            ));
            const timeline = document.createElement('p');
            timeline.className = 'local-datacurso-heatmap-detail-cohort-time';
            timeline.textContent = detail.cohorttext || '';
            cohortbody.appendChild(timeline);
            if (cohortsection) {
                cohortsection.hidden = false;
            }
        } else if (detail.hascohorthiddentext) {
            cohortbody.innerHTML = '';
            const note = document.createElement('p');
            note.className = 'local-datacurso-heatmap-detail-cohort-hidden';
            note.textContent = detail.cohorthiddentext;
            cohortbody.appendChild(note);
            if (cohortsection) {
                cohortsection.hidden = false;
            }
        } else {
            hideSection(cohortsection, cohortbody);
        }

        if (detail.hastrendtext && trendbody) {
            trendbody.innerHTML = '';
            const arrow = document.createElement('span');
            arrow.className = detail.trendpositive
                ? 'local-datacurso-heatmap-detail-trend-up'
                : 'local-datacurso-heatmap-detail-trend-down';
            arrow.setAttribute('aria-hidden', 'true');
            arrow.textContent = detail.trendpositive ? '↑' : '↓';
            const text = document.createElement('span');
            text.textContent = detail.trendtext;
            trendbody.appendChild(arrow);
            trendbody.appendChild(text);
            if (trendsection) {
                trendsection.hidden = false;
            }
        } else {
            hideSection(trendsection, trendbody);
        }

        if (findingssection && findingslist) {
            findingslist.innerHTML = '';
            const findings = (detail && Array.isArray(detail.findings)) ? detail.findings : [];
            findings.forEach(text => {
                const li = document.createElement('li');
                li.textContent = text;
                findingslist.appendChild(li);
            });
            findingssection.hidden = findings.length === 0;
        }

        // A book's chapters, each with its own pre-formatted figures.
        const chapters = detail.haschapters && Array.isArray(detail.chapters) ? detail.chapters : [];
        hideSection(chapterssection, chapterslist);
        if (chapters.length && chapterssection && chapterslist) {
            chapters.forEach(chapter => {
                const li = document.createElement('li');
                li.textContent = (chapter.title || '') + ': ' + (chapter.text || '');
                chapterslist.appendChild(li);
            });
            chapterssection.hidden = false;
        }

        finishOpen();
    };

    /**
     * Find one section (or nested subsection) by id in the JSON island's own `sections` tree
     * (the exact same server-rendered tree the course map itself is built from, item 3: "from the
     * page JSON island data already present").
     *
     * @param {Array} sections Sections to search (top-level `data.sections`, or a section's own
     *                         `children` filtered to `issection` entries, when recursing).
     * @param {string|number} id Section id to find.
     * @return {?Object} The matching section, or null.
     */
    const findSectionById = (sections, id) => {
        for (const section of (Array.isArray(sections) ? sections : [])) {
            if (section && String(section.id) === String(id)) {
                return section;
            }
            const nested = (section && Array.isArray(section.children))
                ? section.children.filter(child => child && child.issection)
                : [];
            const found = findSectionById(nested, id);
            if (found) {
                return found;
            }
        }
        return null;
    };

    /**
     * Open a SECTION's own detail view (item 3): section name, one metric card per activity in
     * the section (reach %, average time -- reusing {@see buildCard()}, same as a single
     * activity's own "Resumen" grid), an "N activities not yet visited" callout, and the ONE
     * finding that was actually clicked (a section can carry more than one finding card, so this
     * never guesses which one the teacher meant). The cohort/trend sections never apply here (a
     * section as a whole has no single before/after or cohort comparison of its own) and are
     * always hidden.
     *
     * @param {string|number} sectionid Section id to open.
     * @param {string} findingtext The specific finding card's own already-rendered text.
     */
    const openSection = (sectionid, findingtext) => {
        const section = findSectionById(data.sections, sectionid);
        if (!section) {
            return;
        }
        trigger = (typeof document.activeElement !== 'undefined') ? document.activeElement : null;

        if (title) {
            title.textContent = section.name || '';
        }
        if (icon) {
            icon.hidden = true;
        }

        const activities = (Array.isArray(section.children) ? section.children : [])
            .filter(child => child && child.iscm)
            .map(child => cmsbyid.get(String(child.cmid)))
            .filter(activity => activity);
        if (cards) {
            cards.innerHTML = '';
            activities.forEach(activity => {
                const activitydetail = activity.detail || {};
                const hasreachdata = typeof activitydetail.reachpct === 'number';
                cards.appendChild(buildCard(
                    activity.name || '',
                    hasreachdata ? activitydetail.reachpct + '%' : nodatalabel,
                    activitydetail.hasavgtimetext ? activitydetail.avgtimeduration : null,
                    hasreachdata ? activitydetail.reachpct : null
                ));
            });
        }

        const notyetcount = activities.filter(activity => (activity.detail || {}).reachcount === 0).length;
        if (notyetcount > 0 && callout) {
            callout.textContent = (strings.sectionnotyet || '{count} activities have not had any visits yet.')
                .replace('{count}', String(notyetcount));
            callout.hidden = false;
        } else {
            hideSection(callout, null);
        }

        // A section as a whole has no single cohort-compare, before/after trend, or intervention
        // target of its own -- always hidden here.
        hideSection(cohortsection, cohortbody);
        hideSection(trendsection, trendbody);
        if (intervenebutton) {
            intervenebutton.hidden = true;
        }
        hideSection(intervenesection, null);
        hideSection(intervenehistory, null);
        hideSection(chapterssection, chapterslist);

        if (findingssection && findingslist) {
            findingslist.innerHTML = '';
            if (findingtext) {
                const li = document.createElement('li');
                li.textContent = findingtext;
                findingslist.appendChild(li);
            }
            findingssection.hidden = !findingtext;
        }

        finishOpen();
    };

    root.addEventListener('dchm:select', event => {
        const detail = (event && event.detail) || {};
        const type = detail.type || 'cm';
        if (type === 'section') {
            openSection(detail.id, detail.text || '');
            return;
        }
        open(detail.cm);
    });
    if (intervenebutton) {
        intervenebutton.addEventListener('click', () => {
            const detail = (currentcm && currentcm.detail) || {};
            if (!detail.showintervene || detail.intervenedisabled) {
                return;
            }
            // A DOM CustomEvent, dispatched on the shared report root -- same decoupled wiring
            // convention as `dchm:select` (spec-driven module independence, see this module's own
            // header docblock): amd/src/intervention_modal.js listens for this without either
            // module importing the other.
            root.dispatchEvent(new CustomEvent('dchm:intervene', {
                detail: {
                    cmid: currentcm.cmid,
                    criterion: detail.intervenecriterion,
                    activityname: currentcm.name || '',
                    notyetcount: detail.notyetcount,
                },
            }));
        });
    }
    // A send just went out (amd/src/intervention_modal.js): confirm it on the button and keep it
    // disabled until the wait is over, so the panel never invites a second send.
    root.addEventListener('dchm:intervened', event => {
        const sent = (event && event.detail) || {};
        if (!currentcm || String(currentcm.cmid) !== String(sent.cmid) || !intervenebutton) {
            return;
        }
        const detail = currentcm.detail || {};
        detail.intervenedisabled = true;
        detail.intervenetext = (strings.intervenesent || '')
            .replace('{count}', String(sent.sent || 0))
            .replace('{date}', sent.nextallowedtext || '');
        intervenebutton.textContent = detail.intervenetext;
        intervenebutton.disabled = true;
    });
    if (closebutton) {
        closebutton.addEventListener('click', close);
    }
    if (closeiconbutton) {
        closeiconbutton.addEventListener('click', close);
    }
    if (backdrop) {
        backdrop.addEventListener('click', close);
    }
    root.addEventListener('dchm:modalopen', () => {
        modalsuspended = true;
    });
    root.addEventListener('dchm:modalclose', () => {
        modalsuspended = false;
    });

    panel.addEventListener('keydown', event => {
        if (modalsuspended) {
            // The intervention dialog is open above this drawer; let IT handle this keystroke.
            return;
        }
        if (event.key === 'Escape') {
            close();
            return;
        }
        if (event.key !== 'Tab') {
            return;
        }
        // Focus trap: while the panel is open, Tab/Shift+Tab never leaves it.
        const focusable = focusableIn(panel);
        if (!focusable.length) {
            return;
        }
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        const active = (typeof document.activeElement !== 'undefined') ? document.activeElement : null;
        if (event.shiftKey && active === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && active === last) {
            event.preventDefault();
            first.focus();
        }
    });
};

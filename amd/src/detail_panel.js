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
 * (no extra request). Under the title it shows the activity's section and an "Open activity" link;
 * only a URL of this site ever becomes that link's href.
 *
 * The panel is a side region, not a modal dialog (task 3456): there is no backdrop and no focus
 * trap, and the map behind it keeps scrolling and responding to clicks. Selecting another cell, finding or
 * compare row while it is open updates it in place. A click anywhere outside the panel (the map's
 * background included) closes it, and so do Escape and the close button, which also return focus to
 * the control that opened it. Opening it moves focus to its heading. Only on a narrow screen, where the panel
 * covers the page, does a class of this plugin on the body stop the page scrolling (CSS; `modal-open`
 * is not used, because the follow-up message dialog removes it when it closes).
 *
 * Every value rendered here is set via `textContent` (never `innerHTML` on anything derived from
 * the JSON island's own strings), so an activity/section name or an AI-adjacent string can never
 * inject markup into the page. The panel's own labels come from core/str in the page language
 * ({@see module:local_datacurso_heatmap/local/detail_panel/strings}); a selection made while they
 * load is shown as soon as they arrive.
 *
 * @module     local_datacurso_heatmap/detail_panel
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {hideSection, readIsland, siteUrl} from 'local_datacurso_heatmap/local/detail_panel/elements';
import {
    findSectionById, renderActivityCards, renderChapters, renderCohort, renderFindings, renderSectionCards, renderTrend,
} from 'local_datacurso_heatmap/local/detail_panel/sections';
import {fill, loadDetailStrings} from 'local_datacurso_heatmap/local/detail_panel/strings';
import {applyRecipientCount, countRecipients} from 'local_datacurso_heatmap/local/detail_panel/intervene_count';

/**
 * Give a button with a short text its full sentence as accessible name and tooltip, or remove it.
 *
 * @param {Element} button The button.
 * @param {?string} label The full sentence, or null when the visible text says it all.
 */
const setFullLabel = (button, label) => {
    if (label) {
        button.setAttribute('aria-label', label);
        button.setAttribute('title', label);
    } else {
        button.removeAttribute('aria-label');
        button.removeAttribute('title');
    }
};

/**
 * Initialise the detail panel.
 *
 * @return {Promise<void>} Resolves once the panel's texts are loaded.
 */
export const init = async() => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.detailInitialised) {
        return;
    }
    const panel = root.querySelector('[data-region="detail-panel"]');
    if (!panel) {
        return;
    }
    root.dataset.detailInitialised = '1';

    const data = readIsland(root) || {};
    const cmsbyid = new Map((Array.isArray(data.cms) ? data.cms : []).map(cm => [String(cm.cmid), cm]));
    const stringsready = loadDetailStrings();
    let strings = null;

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
    const contextline = panel.querySelector('[data-region="detail-context"]');
    const sectionlabel = panel.querySelector('[data-region="detail-section"]');
    const activitylink = panel.querySelector('[data-region="detail-link"]');
    const closeiconbutton = panel.querySelector('[data-region="detail-close-icon"]');
    const intervenesection = panel.querySelector('[data-region="detail-intervene"]');
    const intervenebutton = panel.querySelector('[data-region="detail-intervene-button"]');
    const intervenehistory = panel.querySelector('[data-region="detail-intervene-history"]');
    const intervenenote = panel.querySelector('[data-region="detail-intervene-note"]');

    let trigger = null;
    let currentcm = null;
    // While the intervention "send a message" dialog
    // (amd/src/intervention_modal.js) is open over this panel, this panel's OWN Escape and
    // outside-click handling (both close it) must be suspended -- otherwise a keystroke or click
    // meant for the dialog could also close the panel. Same decoupled root-event
    // convention as `dchm:select`/`dchm:intervene`.
    let modalsuspended = false;

    const setOpenVisual = open => {
        // A bare test stub's panel may have no real classList; guard rather than throw.
        if (panel.classList) {
            panel.classList.toggle('local-datacurso-heatmap-detail-open', open);
        }
        const body = document.body;
        if (body && body.classList) {
            body.classList.toggle('local-datacurso-heatmap-detail-noscroll', open);
        }
    };

    /**
     * Show the line under the title: the section's name and the "Open activity" link. Only a URL
     * of this site becomes the link; without a section or a link the line is hidden.
     *
     * @param {?string} sectionname The activity's section name, or null in a section's own view.
     * @param {?string} url The activity's page, or null.
     */
    const renderContext = (sectionname, url) => {
        if (!contextline) {
            return;
        }
        const href = siteUrl(url);
        if (sectionlabel) {
            sectionlabel.textContent = sectionname ? fill(strings.insection, sectionname) : '';
        }
        if (activitylink) {
            if (href) {
                activitylink.setAttribute('href', href);
            } else {
                activitylink.removeAttribute('href');
            }
            activitylink.hidden = !href;
        }
        contextline.hidden = !sectionname && !href;
    };

    /**
     * Close the panel.
     *
     * @param {boolean} restorefocus True (Escape, the close button) to return focus to the control that
     *     opened the panel; false for a click elsewhere, which leaves the focus where the user put it.
     */
    const close = restorefocus => {
        panel.hidden = true;
        setOpenVisual(false);
        if (restorefocus && trigger && typeof trigger.focus === 'function') {
            trigger.focus();
        }
        trigger = null;
    };

    /**
     * Remember the control that has the focus, to give it back when the panel closes. Called on every
     * selection, so with the panel open the latest cell wins; a focus already inside the panel is never remembered.
     */
    const rememberTrigger = () => {
        const active = (typeof document.activeElement !== 'undefined') ? document.activeElement : null;
        const inside = active && typeof panel.contains === 'function' && panel.contains(active);
        if (active && !inside) {
            trigger = active;
        }
    };

    /**
     * The shared tail every "open" path (an activity or a section, item 3) ends
     * with: show the panel, and when it was closed move focus to its heading. A panel that is
     * already open is only updated: the focus stays where the user is (on the map).
     *
     * @param {boolean} wasopen True when the panel was already open.
     */
    const finishOpen = wasopen => {
        panel.hidden = false;
        setOpenVisual(true);

        if (!wasopen && title && typeof title.focus === 'function') {
            title.focus({preventScroll: true});
        }
    };

    /**
     * Show an activity's name, icon and place in the course.
     *
     * @param {Object} cm The activity.
     */
    const renderHeading = cm => {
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
        renderContext(cm.sectionname || null, cm.url || null);
    };

    /**
     * With access restrictions the button shows the real recipient count, asked when the activity
     * opens; an answer that arrives after another activity was opened is dropped.
     *
     * @param {Object} cm The activity the count is for.
     */
    const checkRecipients = async cm => {
        if (!cm) {
            return;
        }
        const count = await countRecipients(data.reqcontext || {}, cm);
        if (currentcm !== cm) {
            return;
        }
        applyRecipientCount({button: intervenebutton, note: intervenenote}, cm.detail, count, strings);
    };

    /**
     * Intervention action: "Send a message to the N students who have not opened this activity
     * yet" -- only ever shown for a real activity the viewer may intervene on
     * (`detail.showintervene`, resolved server-side, never inferred here from notyetcount
     * alone, since capability is not something this module can check on its own).
     *
     * @param {Object} detail The activity's detail.
     */
    const renderIntervention = detail => {
        hideSection(intervenenote, null);
        if (detail.showintervene && intervenesection && intervenebutton) {
            intervenebutton.textContent = detail.intervenetext || '';
            // The short text ("Send a message (3 students)") keeps the full sentence as its name.
            setFullLabel(intervenebutton, detail.intervenelabel);
            // The wait between sends is announced on the button itself.
            intervenebutton.disabled = Boolean(detail.intervenedisabled);
            intervenebutton.hidden = false;
            intervenesection.hidden = false;
            if (detail.intervenecheck) {
                checkRecipients(currentcm);
            }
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
    };

    const open = cm => {
        if (!cm) {
            return;
        }
        const wasopen = !panel.hidden;
        rememberTrigger();
        currentcm = cm;
        const detail = cm.detail || {};

        renderHeading(cm);

        if (cards) {
            renderActivityCards(cards, detail, strings);
        }

        if (detail.hasnotyettext && callout) {
            callout.textContent = detail.notyettext;
            callout.hidden = false;
        } else {
            hideSection(callout, null);
        }

        renderIntervention(detail);
        renderCohort(cohortsection, cohortbody, detail, strings);
        renderTrend(trendsection, trendbody, detail);
        let findings = [];
        if (Array.isArray(detail.findings)) {
            findings = detail.findings;
        }
        renderFindings(findingssection, findingslist, findings);
        renderChapters(chapterssection, chapterslist, detail);

        finishOpen(wasopen);
    };

    /**
     * Open a SECTION's own detail view (item 3): section name, one metric card per activity in
     * the section (reach %, average time -- the same card as a single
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
        const wasopen = !panel.hidden;
        rememberTrigger();

        if (title) {
            title.textContent = section.name || '';
        }
        if (icon) {
            icon.hidden = true;
        }
        renderContext(null, null);

        const activities = (Array.isArray(section.children) ? section.children : [])
            .filter(child => child && child.iscm)
            .map(child => cmsbyid.get(String(child.cmid)))
            .filter(activity => activity);
        if (cards) {
            renderSectionCards(cards, activities, strings);
        }

        const notyetcount = activities.filter(activity => (activity.detail || {}).reachcount === 0).length;
        if (notyetcount > 0 && callout) {
            callout.textContent = fill(strings.sectionnotyet, notyetcount);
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

        const findings = [];
        if (findingtext) {
            findings.push(findingtext);
        }
        renderFindings(findingssection, findingslist, findings);

        finishOpen(wasopen);
    };

    /**
     * Run an action that shows texts, once the texts are loaded (at once when they already are).
     *
     * @param {Function} action The action.
     * @return {Promise<void>}
     */
    const whenReady = async action => {
        if (!strings) {
            strings = await stringsready;
        }
        action();
    };

    root.addEventListener('dchm:select', event => {
        const detail = (event && event.detail) || {};
        const type = detail.type || 'cm';
        if (type === 'section') {
            whenReady(() => openSection(detail.id, detail.text || ''));
            return;
        }
        whenReady(() => open(detail.cm));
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
        whenReady(() => {
            const detail = currentcm.detail || {};
            detail.intervenedisabled = true;
            detail.intervenetext = fill(strings.intervenesent, {count: sent.sent || 0, date: sent.nextallowedtext || ''});
            intervenebutton.textContent = detail.intervenetext;
            detail.intervenelabel = null;
            setFullLabel(intervenebutton, null);
            intervenebutton.disabled = true;
        });
    });
    if (closeiconbutton) {
        closeiconbutton.addEventListener('click', () => close(true));
    }
    root.addEventListener('dchm:modalopen', () => {
        modalsuspended = true;
    });
    root.addEventListener('dchm:modalclose', () => {
        modalsuspended = false;
    });

    // Controls that select an activity by themselves (a map cell, a finding's button, a row of a Report Builder
    // table) and the dialogs above the panel: a click on them must not close the panel, or switching
    // from one activity to another would close and reopen it.
    const keepsopen = '[data-region="detail-panel"], [data-region="map-cm"], [data-region="finding-button"], ' +
        '[data-region="compare-table-wrap"], [data-region="activities-table-wrap"], .modal, .modal-backdrop';

    document.addEventListener('click', event => {
        const target = event && event.target;
        if (panel.hidden || modalsuspended || !target) {
            return;
        }
        if (typeof target.closest === 'function' && target.closest(keepsopen)) {
            return;
        }
        close(false);
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !panel.hidden && !modalsuspended) {
            close(true);
        }
    });

    strings = await stringsready;
};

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
 * Intervention "send a follow-up message" dialog:
 * opens on a `dchm:intervene` event dispatched by local_datacurso_heatmap/detail_panel, fetches the
 * CURRENT recipient list from ajax/get_recipients.php (identities are resolved server-side ONLY in
 * that request), lets the teacher deselect students and edit the prefilled plain-text
 * subject/body, then posts to ajax/send_intervention.php, which fully revalidates before sending.
 *
 * A hand-built dialog with its own focus trap, the same pattern
 * local_datacurso_heatmap/detail_panel already uses -- this module does not depend on
 * core/modal_save_cancel; it is intentionally self-contained instead.
 *
 * @module     local_datacurso_heatmap/intervention_modal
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
 * Run `callback` after the current synchronous handler returns, deferred at least past the
 * browser's own next rendering update (a `requestAnimationFrame` callback always runs after style/
 * layout has processed whatever `hidden`/display change just happened) -- falling back to a plain
 * microtask when `requestAnimationFrame` is unavailable (a bare Node test stub has no `window`/rAF
 * at all, but always has `Promise`).
 *
 * @param {Function} callback Callback to run.
 * @return {void}
 */
const nextFrame = callback => {
    if (typeof requestAnimationFrame === 'function') {
        requestAnimationFrame(callback);
    } else {
        Promise.resolve().then(callback);
    }
};

/**
 * Elements a focus trap should cycle through, in DOM order.
 *
 * @param {Element} panel Modal element.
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
 * Initialise the intervention modal.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.interveneInitialised) {
        return;
    }
    const modal = root.querySelector('[data-region="intervene-modal"]');
    if (!modal) {
        return;
    }
    root.dataset.interveneInitialised = '1';

    const backdrop = root.querySelector('[data-region="intervene-backdrop"]');
    const island = readIsland(root) || {};
    const reqcontext = island.reqcontext || {};
    const strings = island.interventionstrings || {};

    const title = modal.querySelector('[data-region="intervene-title"]');
    const status = modal.querySelector('[data-region="intervene-status"]');
    const loading = modal.querySelector('[data-region="intervene-loading"]');
    const form = modal.querySelector('[data-region="intervene-form"]');
    const recipientslist = modal.querySelector('[data-region="intervene-recipients"]');
    const selectall = modal.querySelector('[data-region="intervene-selectall"]');
    const subjectinput = modal.querySelector('[data-region="intervene-subject"]');
    const bodyinput = modal.querySelector('[data-region="intervene-body"]');
    const sendbutton = modal.querySelector('[data-region="intervene-send"]');
    const cancelbutton = modal.querySelector('[data-region="intervene-cancel"]');
    const closeiconbutton = modal.querySelector('[data-region="intervene-close-icon"]');

    let trigger = null;
    let current = null;
    let checkboxes = [];

    const setStatus = text => {
        if (status) {
            status.textContent = text || '';
        }
    };

    /**
     * Toggle the background-scroll lock (item 1: "bloqueo del scroll de fondo") while this real
     * modal dialog is open. `document.body.classList` may be absent on a bare test stub; guard
     * rather than throw, same convention as {@see focusableIn}.
     *
     * @param {boolean} locked Whether the background should be scroll-locked.
     */
    const setBackgroundScrollLocked = locked => {
        if (document.body && document.body.classList) {
            document.body.classList.toggle('local-datacurso-heatmap-noscroll', locked);
        }
    };

    const close = () => {
        modal.hidden = true;
        if (backdrop) {
            backdrop.hidden = true;
        }
        setBackgroundScrollLocked(false);
        current = null;

        // Tell the detail drawer behind this dialog
        // (amd/src/detail_panel.js, listening for this on the same shared root, same decoupled
        // convention as `dchm:intervene`/`dchm:select`) that it can resume its OWN Escape/Tab
        // handling now -- synchronously, BEFORE the focus restore below. The drawer's own trap
        // was suspended for as long as this dialog was open (see the matching `dchm:modalopen`
        // dispatch in openModal()) so it could never react to a keystroke meant for this dialog.
        root.dispatchEvent(new CustomEvent('dchm:modalclose'));

        const opener = trigger;
        trigger = null;
        if (opener && typeof opener.focus === 'function') {
            // Deferred to the next rendering update: hiding this dialog's subtree removes focus
            // from whatever control inside it was focused, and the browser's own focus-fixup for
            // that (moving focus to <body> or elsewhere) runs asynchronously, not within this
            // handler -- restoring focus to the opener synchronously here could still lose that
            // race once the drawer's trap resumed, which is exactly the bug a visual
            // check caught (focus landing back on the drawer's own close icon
            // instead of on the "Send a message" button that opened this dialog). Running the
            // restore after guarantees it always wins.
            nextFrame(() => opener.focus());
        }
    };

    /**
     * Build one recipient's checkbox row (visible by name, individually deselectable,
     * checked by default).
     *
     * @param {Object} recipient {id, fullname}.
     * @return {Element} The list item.
     */
    const buildRecipientRow = recipient => {
        const li = document.createElement('li');
        const label = document.createElement('label');
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.checked = true;
        checkbox.value = String(recipient.id);
        label.appendChild(checkbox);
        const span = document.createElement('span');
        span.textContent = ' ' + (recipient.fullname || '');
        label.appendChild(span);
        li.appendChild(label);
        checkboxes.push(checkbox);
        return li;
    };

    const openModal = async detail => {
        if (!reqcontext.canintervene || !detail || !detail.cmid) {
            return;
        }
        current = {cmid: detail.cmid, criterion: detail.criterion};
        trigger = (typeof document.activeElement !== 'undefined') ? document.activeElement : null;

        // Suspend the detail drawer's own Escape/Tab handling for as long as this dialog is open
        // (see the matching `dchm:modalclose` dispatch + listener pair above/in detail_panel.js):
        // the drawer must never react to a keystroke meant for this nested dialog.
        root.dispatchEvent(new CustomEvent('dchm:modalopen'));

        if (title) {
            title.textContent = strings.modaltitle || '';
        }
        setStatus('');
        checkboxes = [];
        if (recipientslist) {
            recipientslist.innerHTML = '';
        }
        if (form) {
            form.hidden = true;
        }
        if (loading) {
            loading.hidden = false;
        }
        modal.hidden = false;
        if (backdrop) {
            backdrop.hidden = false;
        }
        setBackgroundScrollLocked(true);

        try {
            const body = new URLSearchParams({
                courseid: String(reqcontext.courseid || 0),
                cmid: String(detail.cmid),
                criterion: detail.criterion || '',
                groupid: String(reqcontext.groupid || 0),
                cohort: reqcontext.cohort || 'all',
                from: reqcontext.from || '',
                to: reqcontext.to || '',
                sesskey: reqcontext.sesskey || '',
            });
            const response = await fetch(reqcontext.getrecipientsurl, {
                method: 'POST',
                credentials: 'same-origin',
                body,
            });
            const payload = await response.json();
            if (loading) {
                loading.hidden = true;
            }
            if (!response.ok || !payload.success) {
                setStatus(strings.loaderror || '');
                return;
            }
            if (!payload.recipients || !payload.recipients.length) {
                setStatus(strings.norecipients || '');
                return;
            }
            payload.recipients.forEach(recipient => {
                if (recipientslist) {
                    recipientslist.appendChild(buildRecipientRow(recipient));
                }
            });
            if (selectall) {
                selectall.checked = true;
            }
            if (subjectinput) {
                subjectinput.value = payload.defaultsubject || '';
            }
            if (bodyinput) {
                bodyinput.value = payload.defaultbody || '';
            }
            if (form) {
                form.hidden = false;
            }
            const focusable = focusableIn(modal);
            const first = focusable[0] || closeiconbutton;
            if (first && typeof first.focus === 'function') {
                first.focus();
            }
        } catch (exception) {
            if (loading) {
                loading.hidden = true;
            }
            setStatus(strings.loaderror || '');
        }
    };

    const submit = async event => {
        if (event && typeof event.preventDefault === 'function') {
            event.preventDefault();
        }
        if (!current) {
            return;
        }
        const selectedids = checkboxes.filter(checkbox => checkbox.checked).map(checkbox => checkbox.value);
        if (!selectedids.length) {
            setStatus(strings.norecipients || '');
            return;
        }
        if (sendbutton) {
            sendbutton.disabled = true;
        }
        setStatus(strings.sending || '');
        try {
            const body = new URLSearchParams({
                courseid: String(reqcontext.courseid || 0),
                cmid: String(current.cmid),
                criterion: current.criterion || '',
                groupid: String(reqcontext.groupid || 0),
                from: reqcontext.from || '',
                to: reqcontext.to || '',
                subject: (subjectinput && subjectinput.value) || '',
                body: (bodyinput && bodyinput.value) || '',
                sesskey: reqcontext.sesskey || '',
            });
            selectedids.forEach(id => body.append('userids[]', id));
            const response = await fetch(reqcontext.sendinterventionurl, {
                method: 'POST',
                credentials: 'same-origin',
                body,
            });
            const payload = await response.json();
            if (response.ok && payload.success) {
                setStatus((strings.sentsuccess || '').replace('{count}', String(payload.sent || 0)));
                // The detail panel confirms the send on its own button and announces the wait.
                root.dispatchEvent(new CustomEvent('dchm:intervened', {
                    detail: {cmid: current.cmid, sent: payload.sent || 0, nextallowedtext: payload.nextallowedtext || ''},
                }));
                setTimeout(close, 1500);
            } else {
                setStatus((payload && strings[payload.errorcode]) || strings.senderror || '');
            }
        } catch (exception) {
            setStatus(strings.senderror || '');
        } finally {
            if (sendbutton) {
                sendbutton.disabled = false;
            }
        }
    };

    root.addEventListener('dchm:intervene', event => {
        openModal((event && event.detail) || {});
    });
    if (form) {
        form.addEventListener('submit', submit);
    }
    if (selectall) {
        selectall.addEventListener('change', () => {
            checkboxes.forEach(checkbox => {
                checkbox.checked = selectall.checked;
            });
        });
    }
    if (cancelbutton) {
        cancelbutton.addEventListener('click', close);
    }
    if (closeiconbutton) {
        closeiconbutton.addEventListener('click', close);
    }
    if (backdrop) {
        backdrop.addEventListener('click', close);
    }
    modal.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            close();
            return;
        }
        if (event.key !== 'Tab') {
            return;
        }
        const focusable = focusableIn(modal);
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

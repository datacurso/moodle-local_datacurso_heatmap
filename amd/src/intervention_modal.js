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
 * Follow-up message dialog of the course report.
 *
 * Opens on the `dchm:intervene` event of local_datacurso_heatmap/detail_panel as a
 * core/modal_save_cancel dialog (focus trap, Escape, backdrop and focus return come from core).
 * It loads the current recipients from the server, lets the teacher deselect students and edit
 * the prefilled subject and message, and sends. On success it fires `dchm:intervened`, so the
 * detail panel shows the wait on its button. `dchm:modalopen` and `dchm:modalclose` tell the
 * detail panel to leave the keyboard to this dialog while it is open.
 *
 * @module     local_datacurso_heatmap/intervention_modal
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import ModalSaveCancel from 'core/modal_save_cancel';
import ModalEvents from 'core/modal_events';
import Notification from 'core/notification';
import Templates from 'core/templates';
import Selectors from './local/intervention_modal/selectors';
import {
    readIsland, loadTexts, recipientsContext, answered, refused, succeeded, errorText,
} from './local/intervention_modal/content';
import {fetchRecipients, sendIntervention} from './local/intervention_modal/requests';

const TEMPLATE = 'local_datacurso_heatmap/intervention_recipients';
const CLOSE_DELAY = 1500;

/**
 * @param {Element} checkbox Recipient checkbox.
 * @return {boolean} Whether it is selected.
 */
const isChecked = checkbox => checkbox.checked;

/**
 * @param {Element} checkbox Recipient checkbox.
 * @return {string} Its user id.
 */
const valueOf = checkbox => checkbox.value;

/** One follow-up dialog at a time for the report page. */
class FollowUpDialog {
    /**
     * @param {Element} root Report root element.
     * @param {Object} reqcontext Report filters, permission and limits.
     */
    constructor(root, reqcontext) {
        this.root = root;
        this.reqcontext = reqcontext;
        this.texts = null;
        this.modal = null;
        this.body = null;
        this.current = null;
        this.opening = false;
        this.sending = false;
        this.handleIntervene = this.handleIntervene.bind(this);
        this.handleSave = this.handleSave.bind(this);
        this.handleHidden = this.handleHidden.bind(this);
        this.handleOutsideClick = this.handleOutsideClick.bind(this);
        this.handleSelectAll = this.handleSelectAll.bind(this);
    }

    /**
     * @param {CustomEvent} event `dchm:intervene` with {cmid, criterion}.
     */
    handleIntervene(event) {
        const detail = (event && event.detail) || {};
        const opening = this.open(detail);
        opening.catch(Notification.exception);
    }

    /**
     * Open the dialog for one activity, unless one is already open.
     *
     * @param {Object} detail {cmid, criterion}.
     * @return {Promise<void>}
     */
    async open(detail) {
        if (!this.reqcontext.canintervene || !detail.cmid || this.modal || this.opening) {
            return;
        }
        this.opening = true;
        try {
            await this.create(detail);
        } finally {
            this.opening = false;
        }
        await this.loadRecipients(this.modal);
    }

    /**
     * Create and show the dialog with its loading text.
     *
     * @param {Object} detail {cmid, criterion}.
     * @return {Promise<void>}
     */
    async create(detail) {
        const opener = document.activeElement;
        this.current = {cmid: detail.cmid, criterion: detail.criterion || ''};
        if (!this.texts) {
            this.texts = await loadTexts();
        }
        const html = await this.render({loading: true});
        const modal = await ModalSaveCancel.create({
            title: this.texts.modaltitle,
            body: html,
            buttons: {save: this.texts.sendaction},
            removeOnClose: true,
            returnElement: opener,
        });
        this.modal = modal;
        this.body = null;
        this.sending = false;
        const modalroot = modal.getRoot();
        modalroot.on(ModalEvents.save, this.handleSave);
        modalroot.on(ModalEvents.hidden, this.handleHidden);
        modalroot.on(ModalEvents.outsideClick, this.handleOutsideClick);
        modal.setButtonDisabled('save', true);
        modal.show();
        this.root.dispatchEvent(new CustomEvent('dchm:modalopen'));
    }

    /**
     * Load the recipients and show them, unless the dialog was closed meanwhile.
     *
     * @param {Object} modal The dialog the recipients are for.
     * @return {Promise<void>}
     */
    async loadRecipients(modal) {
        const result = await this.request(fetchRecipients);
        if (this.modal !== modal) {
            return;
        }
        const context = recipientsContext(result, this.texts);
        const html = await this.render(context);
        if (this.modal !== modal) {
            return;
        }
        modal.setBody(html);
        this.bindBody(modal);
        modal.setButtonDisabled('save', !context.hasrecipients);
    }

    /**
     * Run one web service call; a refusal or a network failure becomes a failed result.
     *
     * @param {Function} requester fetchRecipients or sendIntervention.
     * @param {Object} message Message to send, for sendIntervention.
     * @return {Promise<Object>} {ok, data, errorcode}.
     */
    async request(requester, message) {
        try {
            const data = await requester(this.reqcontext, this.current, message);
            return answered(data);
        } catch (exception) {
            return refused(exception);
        }
    }

    /**
     * @param {Object} context Template context.
     * @return {Promise<string>} Rendered dialog body.
     */
    async render(context) {
        const {html} = await Templates.renderForPromise(TEMPLATE, context);
        return html;
    }

    /**
     * Wire the rendered body: Enter in the form sends, "select all" toggles every recipient.
     *
     * @param {Object} modal The dialog.
     */
    bindBody(modal) {
        this.body = modal.getBody()[0];
        const form = this.body.querySelector(Selectors.regions.form);
        if (form) {
            form.addEventListener('submit', this.handleSave);
        }
        const selectall = this.body.querySelector(Selectors.regions.selectAll);
        if (selectall) {
            selectall.addEventListener('change', this.handleSelectAll);
        }
    }

    /**
     * Send instead of closing the dialog (Send button) or reloading the page (Enter in the form).
     *
     * @param {Event} event Save or submit event.
     */
    handleSave(event) {
        event.preventDefault();
        const sending = this.send();
        sending.catch(Notification.exception);
    }

    handleHidden() {
        this.modal = null;
        this.body = null;
        this.current = null;
        this.root.dispatchEvent(new CustomEvent('dchm:modalclose'));
    }

    handleOutsideClick() {
        this.closeIfCurrent(this.modal);
    }

    handleSelectAll() {
        const selectall = this.body.querySelector(Selectors.regions.selectAll);
        for (const checkbox of this.recipientBoxes()) {
            checkbox.checked = selectall.checked;
        }
    }

    /**
     * @param {Object} modal Dialog to close if it is still the open one.
     */
    closeIfCurrent(modal) {
        if (modal && this.modal === modal) {
            modal.destroy();
        }
    }

    /** @return {Element[]} Recipient checkboxes. */
    recipientBoxes() {
        const boxes = this.body.querySelectorAll(Selectors.regions.recipient);
        return Array.from(boxes);
    }

    /**
     * @param {string} selector Field selector.
     * @return {string} Field value, empty when the field is missing.
     */
    fieldValue(selector) {
        const field = this.body.querySelector(selector);
        if (!field) {
            return '';
        }
        return field.value;
    }

    /**
     * @param {string} text Status text, announced by the live region.
     */
    setStatus(text) {
        const status = this.body && this.body.querySelector(Selectors.regions.status);
        if (status) {
            status.textContent = text;
        }
    }

    /**
     * Send the message to the selected recipients. The server checks everything again.
     *
     * @return {Promise<void>}
     */
    async send() {
        const modal = this.modal;
        if (!modal || !this.body || this.sending) {
            return;
        }
        const boxes = this.recipientBoxes();
        const checked = boxes.filter(isChecked);
        if (!checked.length) {
            this.setStatus(this.texts.norecipients);
            return;
        }
        this.sending = true;
        modal.setButtonDisabled('save', true);
        this.setStatus(this.texts.sending);
        const message = {
            subject: this.fieldValue(Selectors.regions.subject),
            body: this.fieldValue(Selectors.regions.message),
            userids: checked.map(valueOf),
        };
        const result = await this.request(sendIntervention, message);
        if (succeeded(result)) {
            this.confirm(modal, result.data);
            return;
        }
        const text = await errorText(result, this.reqcontext);
        this.setStatus(text);
        this.sending = false;
        modal.setButtonDisabled('save', false);
    }

    /**
     * Confirm the send, tell the report and close the dialog shortly after.
     *
     * @param {Object} modal The dialog.
     * @param {Object} payload Answer of the send function: {sent, nextallowedtext}.
     */
    confirm(modal, payload) {
        const sent = payload.sent || 0;
        this.setStatus(this.texts.sentsuccess.replace('{count}', `${sent}`));
        this.root.dispatchEvent(new CustomEvent('dchm:intervened', {
            detail: {cmid: this.current.cmid, sent, nextallowedtext: payload.nextallowedtext || ''},
        }));
        setTimeout(this.closeIfCurrent.bind(this, modal), CLOSE_DELAY);
    }
}

/**
 * Initialise the follow-up message dialog of the report page.
 */
export const init = () => {
    const root = document.querySelector(Selectors.regions.report);
    if (!root || root.dataset.interveneInitialised) {
        return;
    }
    root.dataset.interveneInitialised = '1';
    const island = readIsland(root) || {};
    const dialog = new FollowUpDialog(root, island.reqcontext || {});
    root.addEventListener('dchm:intervene', dialog.handleIntervene);
};

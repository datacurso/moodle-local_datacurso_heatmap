/* Unit tests for the follow-up message dialog (core/modal_save_cancel with a visible, deselectable
   recipient list, prefilled subject and message, and its texts from core/str). */
'use strict';
// Cases: MDL-UNIT-033, MDL-UNIT-034, MDL-INT-027.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {coreStubs, makeDocument, fetchStub, flush} = require('./helpers/intervention_modal_fixture.cjs');
const {loadSource, loadBuild} = require('./helpers/amd_loader.cjs');

const plugin = path.resolve(__dirname, '..', '..');
const COMPONENT = 'local_datacurso_heatmap';

const REQCONTEXT = {
    courseid: 15, groupid: 0, cohort: 'risk', from: '2026-08-27', to: '2026-09-26', sesskey: 'sesskey123',
    canintervene: true, maxrecipients: 30,
    getrecipientsurl: 'https://example.test/ajax/get_recipients.php',
    sendinterventionurl: 'https://example.test/ajax/send_intervention.php',
};

const TWO = [{id: 5, fullname: 'Ana Pérez'}, {id: 6, fullname: 'Beto Ruiz'}];

for (const implementation of ['source', 'distribution']) {
    /**
     * Initialise the module against a fake report page.
     *
     * @param {object} options fetch responses and request context overrides.
     * @returns {object} The fixture.
     */
    const run = (options = {}) => {
        const core = coreStubs(plugin);
        const reqcontext = {...REQCONTEXT, ...(options.reqcontext || {})};
        const doc = makeDocument({reqcontext});
        const fetchFn = fetchStub(options.responses || [{payload: {success: true, recipients: []}}]);
        const timers = [];
        const globals = {
            document: doc.document, fetch: fetchFn, URLSearchParams, CustomEvent: doc.CustomEvent,
            setTimeout: callback => timers.push(callback),
        };
        let module;
        if (implementation === 'source') {
            module = loadSource(plugin, 'intervention_modal', core.stubs, globals);
        } else {
            module = loadBuild(plugin, `${COMPONENT}/intervention_modal`, core.stubs, globals);
        }
        module.init();
        return {...core, ...doc, fetchFn, timers, reqcontext};
    };

    /**
     * Open the dialog and wait for the recipient list.
     *
     * @param {object} fx Fixture.
     * @returns {Promise<object>} The created modal.
     */
    const open = async fx => {
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed', notyetcount: 2}});
        await flush();
        return fx.modals[0];
    };

    test(`${implementation}: no dialog exists until a dchm:intervene event arrives`, () => {
        const fx = run();
        assert.equal(fx.modals.length, 0);
    });

    test(`${implementation}: dchm:intervene opens a core save/cancel modal titled and labelled from core/str`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}]});
        const modal = await open(fx);

        assert.equal(fx.modals.length, 1);
        assert.equal(modal.config.title, 'Send follow-up message');
        assert.equal(JSON.stringify(modal.config.buttons), JSON.stringify({save: 'Send'}));
        assert.equal(modal.config.removeOnClose, true);
        assert.equal(modal.config.returnElement, fx.opener, 'Closing must give focus back to the opener.');
        assert.equal(modal.shown, true);
        assert.equal(fx.renders[0].name, `${COMPONENT}/intervention_recipients`);
        assert.equal(fx.renders[0].context.loading, true, 'The dialog first shows the loading text.');
    });

    test(`${implementation}: the dialog asks the server for the recipients with the report filters`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}]});
        await open(fx);

        const [call] = fx.fetchFn.calls;
        assert.equal(call.url, 'https://example.test/ajax/get_recipients.php');
        assert.equal(call.options.method, 'POST');
        assert.equal(call.options.credentials, 'same-origin');
        const body = call.options.body.toString();
        for (const part of ['courseid=15', 'cmid=7', 'criterion=notviewed', 'groupid=0', 'cohort=risk',
            'from=2026-08-27', 'to=2026-09-26', 'sesskey=sesskey123']) {
            assert.ok(body.includes(part), `missing ${part}`);
        }
    });

    test(`${implementation}: the recipients, subject and message are rendered and Send is enabled`, async() => {
        const fx = run({responses: [{payload: {
            success: true, recipients: TWO, defaultsubject: 'Following up on Page 1', defaultbody: 'Hi,\n\n...',
        }}]});
        const modal = await open(fx);

        const context = fx.renders[1].context;
        assert.equal(context.hasrecipients, true);
        assert.equal(JSON.stringify(context.recipients), JSON.stringify(TWO));
        assert.equal(context.subject, 'Following up on Page 1');
        assert.equal(context.message, 'Hi,\n\n...');
        assert.equal(modal.body.recipients.length, 2);
        assert.equal(modal.disabled.save, false);
    });

    test(`${implementation}: Send stays disabled while the recipients load`, async() => {
        const fx = run();
        fx.fetchFn.hold();
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        await flush();
        assert.equal(fx.modals[0].disabled.save, true);
    });

    test(`${implementation}: a viewer who cannot intervene never gets the dialog`, async() => {
        const fx = run({reqcontext: {canintervene: false}});
        await open(fx);
        assert.equal(fx.modals.length, 0);
        assert.equal(fx.fetchFn.calls.length, 0);
    });

    test(`${implementation}: an event without an activity is ignored`, async() => {
        const fx = run();
        fx.root.fire('dchm:intervene', {detail: {}});
        await flush();
        assert.equal(fx.modals.length, 0);
    });

    test(`${implementation}: a second dchm:intervene while the dialog is open does not stack another one`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}]});
        await open(fx);
        await open(fx);
        assert.equal(fx.modals.length, 1);
    });

    test(`${implementation}: an empty recipient list shows the "no recipients" message and no form`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: []}}]});
        const modal = await open(fx);

        const context = fx.renders[1].context;
        assert.equal(context.status, 'No students currently match this criterion.');
        assert.equal(context.hasrecipients, false);
        assert.equal(modal.disabled.save, true);
    });

    test(`${implementation}: a failed request shows the load-error message`, async() => {
        const fx = run({responses: [{ok: false, status: 500, payload: {success: false, errorcode: 'recipientsfailed'}}]});
        const modal = await open(fx);

        assert.equal(fx.renders[1].context.status, 'The recipient list could not be loaded.');
        assert.equal(modal.disabled.save, true);
    });

    test(`${implementation}: a request that throws shows the load-error message`, async() => {
        const fx = run({responses: [{throws: true}]});
        await open(fx);
        assert.equal(fx.renders[1].context.status, 'The recipient list could not be loaded.');
    });

    test(`${implementation}: Send keeps the dialog open and excludes a deselected recipient`, async() => {
        const fx = run({responses: [
            {payload: {success: true, recipients: TWO, defaultsubject: 'S', defaultbody: 'B'}},
            {payload: {success: true, sent: 1}},
        ]});
        const modal = await open(fx);
        modal.body.recipients[1].checked = false;
        modal.body.subject.value = 'Edited subject';
        modal.body.message.value = 'Edited body';

        const event = modal.trigger('save');
        await flush();

        assert.equal(event.defaultPrevented, true, 'Send must not close the dialog before the server answers.');
        const call = fx.fetchFn.calls[1];
        assert.equal(call.url, 'https://example.test/ajax/send_intervention.php');
        const body = call.options.body.toString();
        assert.ok(body.includes('userids%5B%5D=5'), 'Ana (still checked) must be included');
        assert.ok(!body.includes('userids%5B%5D=6'), 'Beto (deselected) must be excluded');
        for (const part of ['courseid=15', 'cmid=7', 'criterion=notviewed', 'subject=Edited+subject',
            'body=Edited+body', 'sesskey=sesskey123']) {
            assert.ok(body.includes(part), `missing ${part}`);
        }
    });

    test(`${implementation}: pressing Enter in the form sends instead of reloading the page`, async() => {
        const fx = run({responses: [
            {payload: {success: true, recipients: TWO}},
            {payload: {success: true, sent: 2}},
        ]});
        const modal = await open(fx);
        const event = modal.body.form.fire('submit');
        await flush();

        assert.equal(event.defaultPrevented, true);
        assert.equal(fx.fetchFn.calls.length, 2);
    });

    test(`${implementation}: Send with nobody selected says so and sends nothing`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}]});
        const modal = await open(fx);
        modal.body.recipients.forEach(checkbox => {
            checkbox.checked = false;
        });
        modal.trigger('save');
        await flush();

        assert.equal(fx.fetchFn.calls.length, 1);
        assert.equal(modal.body.status.textContent, 'No students currently match this criterion.');
    });

    test(`${implementation}: Send is disabled while the message goes out`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}]});
        const modal = await open(fx);
        fx.fetchFn.hold();
        modal.trigger('save');
        await flush();

        assert.equal(modal.disabled.save, true);
        assert.equal(modal.body.status.textContent, 'Sending…');
    });

    const errors = [
        ['interventioncooldown', 'An intervention for this activity was already sent recently. You can send ' +
            'again once the wait shown on the button is over.'],
        ['toomanyinterventionstoday', 'You have reached the daily limit of interventions for this course.'],
        ['toomanyinterventionrecipients', 'A single send cannot target more than 30 students.'],
        ['nointerventionrecipients', 'None of the selected students still match this criterion.'],
        ['invalidinterventionmessage', 'Write both a subject and a message before sending.'],
        ['interventionmessagetoolong', 'The subject or the message is too long. Shorten it and send again.'],
        ['sendfailed', 'The message could not be sent. Please try again.'],
        ['', 'The message could not be sent. Please try again.'],
    ];
    for (const [errorcode, expected] of errors) {
        test(`${implementation}: the server's "${errorcode || 'no code'}" answer shows its own message`, async() => {
            const fx = run({responses: [
                {payload: {success: true, recipients: TWO}},
                {ok: false, status: 400, payload: {success: false, errorcode}},
            ]});
            const modal = await open(fx);
            modal.trigger('save');
            await flush();

            assert.equal(modal.body.status.textContent, expected);
            assert.equal(modal.disabled.save, false, 'After an error the teacher can try again.');
            assert.equal(modal.destroyed, false);
        });
    }

    test(`${implementation}: a send that throws shows the send-error message`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}, {throws: true}]});
        const modal = await open(fx);
        modal.trigger('save');
        await flush();
        assert.equal(modal.body.status.textContent, 'The message could not be sent. Please try again.');
        assert.equal(modal.disabled.save, false);
    });

    test(`${implementation}: a successful send confirms it, tells the report and then closes`, async() => {
        const fx = run({responses: [
            {payload: {success: true, recipients: TWO}},
            {payload: {success: true, sent: 2, nextallowedtext: '18/10/26, 09:00'}},
        ]});
        const events = [];
        fx.root.addEventListener('dchm:intervened', event => events.push(event.detail));
        const modal = await open(fx);
        modal.trigger('save');
        await flush();

        assert.equal(modal.body.status.textContent, 'Sent to 2 student(s).');
        assert.equal(JSON.stringify(events), JSON.stringify([{cmid: 7, sent: 2, nextallowedtext: '18/10/26, 09:00'}]));
        assert.equal(modal.disabled.save, true, 'The same message is never sent twice from the open dialog.');
        assert.equal(modal.destroyed, false);
        assert.equal(fx.timers.length, 1);
        fx.timers[0]();
        assert.equal(modal.destroyed, true);
    });

    test(`${implementation}: "select all" checks and unchecks every recipient`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}]});
        const modal = await open(fx);

        modal.body.selectall.checked = false;
        modal.body.selectall.fire('change');
        assert.ok(modal.body.recipients.every(checkbox => checkbox.checked === false));
        modal.body.selectall.checked = true;
        modal.body.selectall.fire('change');
        assert.ok(modal.body.recipients.every(checkbox => checkbox.checked === true));
    });

    test(`${implementation}: opening tells the drawer to pause its keys and closing tells it to resume`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}]});
        const dispatched = [];
        fx.root.addEventListener('dchm:modalopen', () => dispatched.push('open'));
        fx.root.addEventListener('dchm:modalclose', () => dispatched.push('close'));
        const modal = await open(fx);
        assert.equal(JSON.stringify(dispatched), JSON.stringify(['open']));

        modal.destroy();
        assert.equal(JSON.stringify(dispatched), JSON.stringify(['open', 'close']));
    });

    test(`${implementation}: after closing, the next dchm:intervene opens a fresh dialog`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}]});
        const modal = await open(fx);
        modal.destroy();
        await open(fx);
        assert.equal(fx.modals.length, 2);
    });

    test(`${implementation}: a click outside the dialog closes it`, async() => {
        const fx = run({responses: [{payload: {success: true, recipients: TWO}}]});
        const modal = await open(fx);
        modal.trigger('outsideClick');
        assert.equal(modal.destroyed, true);
    });

    test(`${implementation}: closing before the recipients arrive leaves the closed dialog alone`, async() => {
        const fx = run();
        fx.fetchFn.hold();
        fx.root.fire('dchm:intervene', {detail: {cmid: 7, criterion: 'notviewed'}});
        await flush();
        fx.modals[0].destroy();
        fx.fetchFn.release({payload: {success: true, recipients: TWO}});
        await flush();
        assert.equal(fx.renders.length, 1, 'No recipient list is rendered into a closed dialog.');
    });
}

test('the module builds on core/modal_save_cancel and reads its texts from core/str', () => {
    const source = fs.readFileSync(path.join(plugin, 'amd/src/intervention_modal.js'), 'utf8');
    assert.match(source, /from 'core\/modal_save_cancel'/);
    assert.match(source, /from 'core\/modal_events'/);
    const content = fs.readFileSync(path.join(plugin, 'amd/src/local/intervention_modal/content.js'), 'utf8');
    assert.match(content, /getStrings\(/);
    assert.doesNotMatch(source, /interventionstrings/, 'No texts come from the page data island any more.');
    assert.doesNotMatch(source, /focusableIn|noscroll/, 'Focus trap and scroll lock belong to core/modal.');
});

test('the page no longer embeds the dialog texts and tells the dialog the recipient limit', () => {
    const php = fs.readFileSync(path.join(plugin, 'classes/output/report_page.php'), 'utf8');
    assert.doesNotMatch(php, /interventionstrings/);
    assert.match(php, /'maxrecipients' => /);
    const report = fs.readFileSync(path.join(plugin, 'templates/report.mustache'), 'utf8');
    assert.doesNotMatch(report, /intervention_recipients/, 'The dialog body is rendered by the modal, not the page.');
});

test('templates/intervention_recipients.mustache is a modal body, not a hand-built dialog', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/intervention_recipients.mustache'), 'utf8');
    assert.doesNotMatch(template, /role="dialog"|intervene-backdrop|intervene-close-icon/);
    assert.match(template, /data-region="intervene-status"[^>]*aria-live="polite"/);
    assert.match(template, /\{\{#recipients\}\}/);
    assert.match(template, /id="\{\{uniqid\}\}-subject"/);
    assert.match(template, /id="\{\{uniqid\}\}-message"/);
    assert.match(template, /maxlength="255"/);
    assert.match(template, /maxlength="4000"/);
});

test('styles.css keeps no rules for the old hand-built dialog', () => {
    const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
    const leftover = css.match(/intervene-backdrop|intervene-modal|intervene-closeicon|noscroll/);
    assert.equal(leftover && leftover[0], null, 'styles.css still styles the old dialog');
});

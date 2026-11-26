/*
 * Report Builder gives the institutional tables the site root as base URL, so their sort and page
 * links ("/?tsort=...") left the view when opened in a new tab. The server rewrites them on the
 * first render (institutional_page::rebase_links()); this module does the same after each AJAX
 * refresh of a table (core_table's tableContentRefreshed event).
 *
 * Run: node --test tests/js/institutional_links_test.cjs
 */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createLoader} = require('./helpers/amd_module.cjs');

const NAME = 'local_datacurso_heatmap/institutional_links';
const ROOT = 'https://moodle.test';
const EVENTS = {tableContentRefreshed: 'core_table/dynamic:tableContentRefreshed'};
// The ES source reads the default export, the AMD build the module object itself.
const events = Object.assign({default: EVENTS}, EVENTS);
const BASE = 'https://moodle.test/local/datacurso_heatmap/institutional.php?categoryid=4';

/**
 * A minimal document with links and an event target.
 *
 * @param {string[]} hrefs Link targets.
 * @returns {Object}
 */
const fixture = hrefs => {
    const listeners = {};
    const links = hrefs.map(href => ({
        getAttribute: () => href,
        setAttribute(name, value) {
            if (name === 'href') {
                href = value;
                this.href = value;
            }
        },
        href,
    }));
    const document = {
        querySelectorAll: () => links,
        addEventListener: (type, listener) => {
            listeners[type] = listener;
        },
    };
    return {document, links, listeners};
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const load = document => createLoader({document, M: {cfg: {wwwroot: ROOT}}},
        {'core_table/local/dynamic/events': events}, amd)(NAME);

    test(`${implementation}: root sort and page links point to the institutional view`, () => {
        const fx = fixture([ROOT + '/?tsort=c1_name&tdir=3', ROOT + '/?page=1', ROOT + '/course/view.php?id=2']);
        load(fx.document).init(BASE);
        assert.equal(fx.links[0].href, BASE + '&tsort=c1_name&tdir=3');
        assert.equal(fx.links[1].href, BASE + '&page=1');
        assert.equal(fx.links[2].href, ROOT + '/course/view.php?id=2');
    });

    test(`${implementation}: links are rewritten again after a table refresh`, () => {
        const fx = fixture([]);
        load(fx.document).init(BASE);
        const listener = fx.listeners['core_table/dynamic:tableContentRefreshed'];
        assert.equal(typeof listener, 'function');
        const link = fixture([ROOT + '/?page=2']).links[0];
        fx.document.querySelectorAll = () => [link];
        listener();
        assert.equal(link.href, BASE + '&page=2');
    });

    test(`${implementation}: the site view without parameters starts the query with "?"`, () => {
        const fx = fixture([ROOT + '/?page=2']);
        load(fx.document).init('https://moodle.test/local/datacurso_heatmap/institutional.php');
        assert.equal(fx.links[0].href, 'https://moodle.test/local/datacurso_heatmap/institutional.php?page=2');
    });
}

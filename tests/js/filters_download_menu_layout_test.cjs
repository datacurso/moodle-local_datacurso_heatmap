/* Layout of the filters row and of the "Download" menus (tasks 3219 and 3220, review fixes).
   - Apply and Reset stay together at the right end of the filters row; when a view has more
     controls than fit (Map with Metric, Before / after with Compare with), they wrap together
     to the right of the next line instead of the left. On a phone they keep the short column.
   - The course "Download" menu is wide enough for its group headers to fit on one line on a
     desktop, and never wider than the screen on a phone.
   - Every "Download" menu lists PDF first and then Excel, the institutional one included.
   Static source assertions, as in the other layout tests. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(plugin, file), 'utf8');
const css = read('styles.css');

/**
 * Returns the declarations of the first rule whose selector is exactly the one given (after a
 * closing brace or a comment).
 *
 * @param {string} source CSS text.
 * @param {string} selector Selector, written as in the file.
 * @returns {string|null} The declarations, or null when there is no such rule.
 */
const ruleBody = (source, selector) => {
    const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const match = source.match(new RegExp(`(?:^|\\}|\\*/)\\s*${escaped}\\s*\\{([^}]*)\\}`));
    return match ? match[1] : null;
};

/**
 * Returns the text inside the first media block whose condition is the one given.
 *
 * @param {string} condition Media condition, e.g. "(max-width: 575.98px)".
 * @returns {string} The block's text, or an empty string.
 */
const mediaBlock = condition => {
    const start = css.indexOf(`@media ${condition} {`);
    if (start === -1) {
        return '';
    }
    let depth = 0;
    for (let i = css.indexOf('{', start); i < css.length; i++) {
        depth += css[i] === '{' ? 1 : css[i] === '}' ? -1 : 0;
        if (depth === 0) {
            return css.slice(start, i + 1);
        }
    }
    return '';
};

test('Apply and Reset are pushed to the right end of the filters row, also when they wrap', () => {
    const actions = ruleBody(css, '.local-datacurso-heatmap-filteractions');
    assert.ok(actions, 'a rule for the filter actions');
    assert.match(actions, /margin-left:\s*auto/, 'the free space of the line goes before the buttons');
    assert.match(actions, /flex-wrap:\s*nowrap/, 'Apply and Reset never split apart');
    assert.match(actions, /justify-content:\s*flex-end/, 'right-aligned inside their own block');
});

test('on a phone the filters keep one short column with the buttons on their own line', () => {
    const phone = mediaBlock('(max-width: 575.98px)');
    const actions = ruleBody(phone.replace(/^@media[^{]*\{/, '}'), '.local-datacurso-heatmap-filteractions');
    assert.ok(actions, 'a phone rule for the filter actions');
    assert.match(actions, /flex:\s*1 1 100%/);
});

test('the course "Download" menu is wide enough for its group headers, and fits a phone', () => {
    const menu = ruleBody(css, '.local-datacurso-heatmap-exportcard .dropdown-menu');
    assert.ok(menu, 'a rule for the menu itself');
    assert.match(menu, /min-width:\s*18rem/, 'a phone keeps a readable width');
    assert.match(menu, /max-width:\s*calc\(100vw - 2rem\)/, 'never more than the screen minus its margins');
    const desktop = mediaBlock('(min-width: 576px)');
    const wide = ruleBody(desktop.replace(/^@media[^{]*\{/, '}'), '.local-datacurso-heatmap-exportcard .dropdown-menu');
    assert.match(wide, /min-width:\s*22rem/, 'about 350 px on a desktop');
    const header = ruleBody(desktop.replace(/^@media[^{]*\{/, '}'), '.local-datacurso-heatmap-exportcard .dropdown-header');
    assert.ok(header, 'a desktop rule for the group headers');
    assert.match(header, /white-space:\s*nowrap/, 'one line per group header on a desktop');
});

test('every "Download" menu lists PDF first and then Excel', () => {
    const menus = {
        'templates/exportcard.mustache': read('templates/exportcard.mustache'),
        'templates/storybuttons.mustache': read('templates/storybuttons.mustache'),
        'templates/institutional.mustache': read('templates/institutional.mustache'),
    };
    for (const [file, source] of Object.entries(menus)) {
        const pdf = source.indexOf('value="pdf"');
        const xlsx = source.indexOf('value="xlsx"');
        assert.notEqual(pdf, -1, `${file} has a PDF item`);
        assert.notEqual(xlsx, -1, `${file} has an Excel item`);
        assert.ok(pdf < xlsx, `${file}: PDF before Excel`);
    }
});

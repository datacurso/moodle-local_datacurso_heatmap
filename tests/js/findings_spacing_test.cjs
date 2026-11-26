/* Findings tab spacing: every group heading needs >=1.5rem of real
   top margin from the END of the previous group, >=0.75rem of margin-bottom down to its own first
   card, and a subtle separator and a hierarchical font size -- MEASURED, not eyeballed. The
   findings themselves are Boost list-group items (task 3201), so their padding comes from Moodle.

   Approach note: this plugin's Node tests deliberately avoid a jsdom dependency (see
   tests/js/fixtures_test.cjs), and even where jsdom is reachable it does not run a real layout engine
   -- getComputedStyle()/getBoundingClientRect() under jsdom do NOT report true rendered pixel
   values (percentages, shorthand expansion and box-model math are not computed there), so a jsdom
   "measurement" here would be theater, not verification. Instead this test parses styles.css into
   {selector, declarations} rules with a small line-based parser (below) and asserts the numeric rem
   values of the EXACT selectors templates/findings.mustache renders against the thresholds --
   including reasoning through CSS margin-collapsing explicitly (see the inline comments), rather
   than assuming a margin-top rule alone is the whole rendered gap. Parsing the real shipped files
   (not a hardcoded copy of their content) means a future edit that silently drops one of these
   rules fails this test instead of passing on a stale assumption. */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '..', '..');
const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
const mustache = fs.readFileSync(path.join(plugin, 'templates/findings.mustache'), 'utf8');

/**
 * Minimal CSS rule splitter: strips /* comments *\/, then splits the rest on top-level '}' so each
 * chunk is "<selector list>{<declarations>". Good enough for this plain, comment-and-flat-rules-only
 * stylesheet (no nesting, no @media bodies containing the selectors this test cares about) and
 * avoids the false-positive risk of a single "does this substring appear" regex matching PART of an
 * unrelated compound selector (e.g. the ".group" half of ".group + .group").
 */
function parseRules(source) {
    const withoutComments = source.replace(/\/\*[\s\S]*?\*\//g, '');
    const rules = [];
    for (const chunk of withoutComments.split('}')) {
        const brace = chunk.indexOf('{');
        if (brace === -1) {
            continue;
        }
        const selectorList = chunk.slice(0, brace).trim();
        const body = chunk.slice(brace + 1);
        // A comma-separated selector list is split into individual selectors so each one can be
        // looked up on its own, matching how the browser applies the SAME declarations to each.
        for (const selector of selectorList.split(',')) {
            rules.push({selector: selector.trim().replace(/\s+/g, ' '), body});
        }
    }
    return rules;
}

const rules = parseRules(css);

/** Returns the declaration body of the rule whose selector is EXACTLY `selector` (normalized whitespace). */
function ruleBlock(selector) {
    const normalized = selector.trim().replace(/\s+/g, ' ');
    const found = rules.find((rule) => rule.selector === normalized);
    assert.ok(found, `expected a CSS rule for the exact selector "${normalized}" in styles.css`);
    return found.body;
}

/** True if any parsed rule's selector is exactly `selector` (used for "must NOT exist" checks). */
function hasExactRule(selector) {
    const normalized = selector.trim().replace(/\s+/g, ' ');
    return rules.some((rule) => rule.selector === normalized);
}

/**
 * Reads a `property: <number>rem;` (or a bare unitless `property: 0;`, valid CSS for a zero length)
 * declaration out of a rule block and returns the number of rem.
 */
function remValue(block, property) {
    const pattern = new RegExp('(?:^|;)\\s*' + property + ':\\s*([0-9.]+)(rem)?\\b');
    const match = block.match(pattern);
    assert.ok(match, `expected "${property}" declared in rem (or unitless 0) in block:\n${block}`);
    const value = parseFloat(match[1]);
    assert.ok(value === 0 || match[2] === 'rem', `expected "${property}: ${match[1]}" to carry a "rem" unit unless it is exactly 0`);
    return value;
}

test('findings.mustache still renders the exact selectors this spacing test measures', () => {
    // If any of these drift, the CSS assertions below would be silently measuring dead rules.
    assert.match(mustache, /class="local-datacurso-heatmap-findings-group"/);
    assert.match(mustache, /class="h6 local-datacurso-heatmap-findings-group-heading"/);
    assert.match(mustache, /class="list-group local-datacurso-heatmap-findings-list"/);
});

test('task 3201: each finding is a Moodle list-group item, its priority only in the badge', () => {
    assert.match(mustache,
        /<li class="list-group-item\{\{#hastarget\}\} list-group-item-action\{\{\/hastarget\}\} local-datacurso-heatmap-finding"/);
    assert.match(mustache, /badge \{\{#ishigh\}\}badge-danger bg-danger\{\{\/ishigh\}\}/);
    assert.doesNotMatch(mustache, /local-datacurso-heatmap-finding-\{\{severity\}\}|finding-chevron|&rsaquo;/);
    assert.doesNotMatch(css, /#c0392b|#b8860b/i, 'no fixed severity colours');
    for (const selector of ['.local-datacurso-heatmap-finding', '.local-datacurso-heatmap-finding-btn:focus-visible',
        '.local-datacurso-heatmap-finding-high', '.local-datacurso-heatmap-finding-warn', '.local-datacurso-heatmap-finding-info',
        '.local-datacurso-heatmap-finding-affordance']) {
        assert.ok(!hasExactRule(selector), `${selector} is gone`);
    }
});

test('group heading top gap: >=1.5rem from the end of the PREVIOUS group, immune to margin collapse', () => {
    const block = ruleBlock('.local-datacurso-heatmap-findings-group + .local-datacurso-heatmap-findings-group');

    const marginTop = remValue(block, 'margin-top');
    assert.ok(marginTop >= 1.5, `margin-top ${marginTop}rem must be >= 1.5rem`);

    // A `border-top`/`padding-top` on this same box is what makes the 1.5rem margin-top the TRUE
    // rendered gap: per CSS 2.2 8.3.1, a block's top margin only collapses with its first in-flow
    // child's top margin when the block has no border/padding on that side. Any border-top width
    // (even 1px) or padding-top stops that collapse outright, so the heading's own top margin
    // (whatever a given theme sets it to) can only ADD to this 1.5rem, never eat into it.
    assert.match(block, /border-top:\s*\S+\s+solid/, 'a border-top prevents the section/heading margin-top from collapsing');
    const paddingTop = remValue(block, 'padding-top');
    assert.ok(paddingTop > 0, 'padding-top also prevents margin collapse and adds extra breathing room');

    // Total guaranteed visual gap between the previous group's last card and this heading's text:
    // margin-top + border-top + padding-top (the heading's own margin no longer factors in, since
    // it cannot collapse across that border).
    const borderMatch = block.match(/border-top:\s*([0-9.]+)px/);
    const borderPx = borderMatch ? parseFloat(borderMatch[1]) : 0;
    const borderRem = borderPx / 16;
    const totalGap = marginTop + paddingTop + borderRem;
    assert.ok(totalGap >= 1.5, `total guaranteed gap ${totalGap}rem must be >= 1.5rem`);

    // The heading itself must not declare its own margin-top that could compound this OR that
    // depends on a theme's reboot to be zero -- it is pinned to 0 explicitly (defense in depth).
    const headingBlock = ruleBlock('.local-datacurso-heatmap-findings-group-heading');
    const headingMarginTop = remValue(headingBlock, 'margin-top');
    assert.equal(headingMarginTop, 0, 'heading margin-top must be pinned to 0, not left to theme defaults');
});

test('the FIRST group gets no oversized top gap (no blanket margin-top on the bare group selector)', () => {
    // Only the "A + B" adjacent-sibling rule may set margin-top; a bare, non-combinator
    // ".local-datacurso-heatmap-findings-group" rule (which WOULD also match the first rendered
    // group, since it has no preceding sibling to satisfy "+") must not set one, so the first group
    // stays flush against the tab header/filters row above it.
    if (hasExactRule('.local-datacurso-heatmap-findings-group')) {
        const block = ruleBlock('.local-datacurso-heatmap-findings-group');
        assert.doesNotMatch(block, /margin-top/, 'the bare group selector (matches the FIRST group too) must not set margin-top');
    }
});

test('group heading bottom gap: >=0.75rem down to its own first card', () => {
    const headingBlock = ruleBlock('.local-datacurso-heatmap-findings-group-heading');
    const marginBottom = remValue(headingBlock, 'margin-bottom');
    assert.ok(marginBottom >= 0.75, `heading margin-bottom ${marginBottom}rem must be >= 0.75rem`);

});

test('a separator and a larger heading set each group apart', () => {
    const groupPlusBlock = ruleBlock('.local-datacurso-heatmap-findings-group + .local-datacurso-heatmap-findings-group');
    assert.match(groupPlusBlock, /border-top:\s*\S+\s+solid/, 'expected the border-top separator between groups');
    const headingFontSize = remValue(ruleBlock('.local-datacurso-heatmap-findings-group-heading'), 'font-size');
    assert.ok(headingFontSize > 1, `expected heading font-size (${headingFontSize}rem) > card text (1rem)`);
});

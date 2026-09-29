// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.

/**
 * B11: a documentation comment inside templates/findings.mustache literally contained a
 * double-brace mustache tag in its own prose ("Mustache HTML-escapes {{text}} by default...").
 * Mustache comments (`{{! ... }}`) close at the FIRST closing double-brace found after the
 * opening `{{!`, with no awareness of nested tag-like text -- so that comment closed right after
 * "{{text" (the first "}}" it could find), and everything after it up to the NEXT stray "}}"
 * (including the rest of that sentence, a second embedded tag, and the whole "Example context
 * (json)" block) fell OUT of the comment and rendered as literal, visible page text to the
 * teacher.
 *
 * This test does not require a real Mustache engine (none is vendored in this plugin's Node
 * toolchain): it replicates just the one relevant tokenizer rule -- a `{{!` comment tag closes at
 * the first `}}` that follows it -- against every template's raw source, then asserts that
 * nothing which is only ever meant to live inside a documentation comment (the "Example context"
 * marker, and this plugin's own doc-comment prose) survives outside of what actually got
 * recognized as a comment. Before the fix, this failed on templates/findings.mustache with
 * "Example context" (and the doc prose "keeps a future AI-provider string") appearing in the
 * would-be-rendered remainder.
 *
 * Run: node --test public/local/datacurso_heatmap/tests/mustache_comments_test.cjs
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const templatesdir = path.resolve(__dirname, '..', 'templates');
const templates = fs.readdirSync(templatesdir).filter(name => name.endsWith('.mustache'));

/**
 * Strip every `{{! ... }}` comment tag from a Mustache source string, using the same "closes at
 * the first `}}` found after the opening `{{!`" rule the real tokenizer uses (these templates
 * never redefine delimiters, so this matches their actual parsed behaviour exactly). Everything
 * NOT recognized as a comment this way is what would actually reach the rendered page (as either
 * a real tag or literal text) -- including, if a comment closes early, the leaked remainder of
 * what the author intended to be documentation-only.
 *
 * @param {string} source Raw template file contents.
 * @returns {string} The source with every real (correctly-scoped) comment tag removed.
 */
function stripComments(source) {
    let out = '';
    let index = 0;
    for (;;) {
        const start = source.indexOf('{{!', index);
        if (start === -1) {
            out += source.slice(index);
            break;
        }
        out += source.slice(index, start);
        const close = source.indexOf('}}', start + 3);
        if (close === -1) {
            // An unterminated comment tag is a template bug of its own; nothing after it is
            // recoverable as real markup, so stop here rather than guess.
            break;
        }
        index = close + 2;
    }
    return out;
}

for (const name of templates) {
    test(`${name}: no documentation-comment text leaks past a truncated comment tag`, () => {
        const source = fs.readFileSync(path.join(templatesdir, name), 'utf8');
        const rendered = stripComments(source);

        assert.ok(
            !rendered.includes('Example context'),
            `${name}: the "Example context" doc marker must never survive comment-stripping -- ` +
            'it appearing here means a real Mustache comment tag closed earlier than the author ' +
            'intended, leaking documentation prose as literal page output.'
        );
        assert.ok(
            !/keeps a future AI-provider string|Mustache HTML-escapes/.test(rendered),
            `${name}: known doc-comment-only prose must never survive comment-stripping.`
        );
    });
}

test('findings.mustache: the two license/doc comment blocks close exactly where authored', () => {
    const source = fs.readFileSync(path.join(templatesdir, 'findings.mustache'), 'utf8');
    const rendered = stripComments(source);
    // Once both leading comments are correctly stripped, rendering starts at the <section> tag:
    // nothing from either comment block should precede it.
    assert.ok(rendered.trimStart().startsWith('<section'),
        'Real markup must start at the <section> element once both header comments are stripped.');
});

/**
 * Round-2 hardening (coordinator feedback): a generic, content-agnostic static check that needs no
 * list of known-bad strings, so a NEW template with this same mistake is caught automatically. A
 * real `{{! ... }}` comment tag closes at the FIRST `}}` found after the opening `{{!` (the same
 * rule {@see stripComments} already encodes). This means any `{{` appearing *before* that first
 * `}}` -- e.g. an author writing a literal example tag like `{{analysis}}`, or a triple-mustache
 * `{{{value}}}`, inside their own prose -- is itself the first `{{`/`}}` pair the tokenizer will
 * hit, so the comment closes there instead of where the author intended, and everything after it
 * leaks out as literal page text. A well-formed comment in this codebase is always plain prose
 * that only ever *describes* the `{{...}}` syntax in words, never spells it out literally, so
 * finding one at all inside a comment's own span is treated as the bug itself.
 *
 * @param {string} source Raw template file contents.
 * @returns {{offset: number, line: number, snippet: string}[]} One entry per `{{!` comment whose
 *          span up to its own first `}}` contains a nested `{{`.
 */
function findTruncatedComments(source) {
    const problems = [];
    let index = 0;
    for (;;) {
        const start = source.indexOf('{{!', index);
        if (start === -1) {
            break;
        }
        const bodystart = start + 3;
        const close = source.indexOf('}}', bodystart);
        const bodyend = close === -1 ? source.length : close;
        const body = source.slice(bodystart, bodyend);
        const nested = body.indexOf('{{');
        if (nested !== -1) {
            const offset = bodystart + nested;
            const line = source.slice(0, offset).split('\n').length;
            problems.push({offset, line, snippet: source.slice(start, Math.min(source.length, offset + 40))});
        }
        index = (close === -1 ? source.length : close + 2);
    }
    return problems;
}

for (const name of templates) {
    test(`${name}: no {{! comment contains a nested {{ before its own real closing }}`, () => {
        const source = fs.readFileSync(path.join(templatesdir, name), 'utf8');
        const problems = findTruncatedComments(source);
        assert.deepEqual(problems, [],
            `${name}: found a {{! comment with a literal {{ inside it before the comment's own ` +
            'closing }} (line(s): ' + problems.map(p => p.line).join(', ') + '). The real Mustache ' +
            'tokenizer closes the comment at that inner }}, leaking the rest of the intended ' +
            'comment as visible page text -- describe the {{...}} syntax in prose, never spell it ' +
            'out literally, inside a comment block.');
    });
}

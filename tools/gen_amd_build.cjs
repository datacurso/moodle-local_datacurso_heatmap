'use strict';
/*
 * Generates a hand-authored-style AMD build file (amd/build/<name>.min.js) plus a matching,
 * exact source map (amd/build/<name>.min.js.map) from an ES module source file
 * (amd/src/<name>.js), following the same convention already used by this plugin's own
 * report.js/tracker.js build files:
 *   - The header (license + jsdoc) is kept verbatim.
 *   - The body is wrapped in `define('local_datacurso_heatmap/<name>', [], function() { 'use
 *     strict'; ... return {<exports>}; });` plus a sourceMappingURL comment.
 *   - Every `export const X = ...` becomes `const X = ...` (the "export " prefix is stripped,
 *     nothing else changes), so every body line maps 1:1 back to its source line.
 *
 * Usage: node gen_amd_build.cjs <name> <pluginRoot>
 *
 * The header/body split is NOT "the first `export ` line": a module may declare top-level
 * helpers (e.g. `const readIsland = ...`, or `let initialized = false;`) BEFORE its first
 * `export`, and those helpers are real executable code, not comment. If the split only kept
 * the leading comment/blank-line block as "header" (emitted verbatim, outside the `define(...)`
 * wrapper) and swept everything else — helpers included — into that header, every such helper
 * would land as a top-level declaration in the shared classic-script scope that RequireJS's
 * `requirejs.php` loads all AMD builds into. A second build file declaring the same top-level
 * `const`/`let` name then throws `SyntaxError: Identifier '...' has already been declared` and
 * neither module registers (regression: map.min.js/filters.min.js/detail_panel.min.js all
 * declared `const readIsland` outside `define`; tracker.min.js declared `let initialized` and
 * friends outside it too). So "header" here is strictly the maximal leading run of blank lines
 * and comment-only lines (`//...` or `/* ... *\/`, including multi-line block comments) — the
 * license banner plus the module-level JSDoc. The very first line that is actual code, whether
 * or not it starts with `export `, opens the body and goes INSIDE the `define(...)` wrapper,
 * along with everything after it.
 */
const fs = require('fs');
const path = require('path');

const name = process.argv[2];
const pluginRoot = process.argv[3];
if (!name || !pluginRoot) {
    console.error('usage: node gen_amd_build.cjs <name> <pluginRoot>');
    process.exit(1);
}

const srcPath = path.join(pluginRoot, 'amd/src', `${name}.js`);
const buildPath = path.join(pluginRoot, 'amd/build', `${name}.min.js`);
const mapPath = path.join(pluginRoot, 'amd/build', `${name}.min.js.map`);

const source = fs.readFileSync(srcPath, 'utf8');
const srcLines = source.replace(/\r\n/g, '\n').split('\n');
// Drop a single trailing empty line from a final-newline file; we re-add exactly one at the end.
if (srcLines.length && srcLines[srcLines.length - 1] === '') {
    srcLines.pop();
}

/**
 * Find where real code begins: the maximal leading run of blank and comment-only lines is the
 * "header" (kept verbatim, outside `define`); the first line that is not blank/comment-only is
 * where the body starts, regardless of whether that line happens to say `export `.
 *
 * @param {string[]} lines Source lines (no trailing newline entries).
 * @return {number} Index of the first body line.
 */
const findBodyStartIndex = lines => {
    let inBlockComment = false;
    for (let i = 0; i < lines.length; i++) {
        const trimmed = lines[i].trim();
        if (inBlockComment) {
            if (trimmed.includes('*/')) {
                inBlockComment = false;
            }
            continue;
        }
        if (trimmed === '' || trimmed.startsWith('//')) {
            continue;
        }
        if (trimmed.startsWith('/*')) {
            if (!trimmed.includes('*/')) {
                inBlockComment = true;
            }
            continue;
        }
        return i;
    }
    return -1;
};

const bodyStartIndex = findBodyStartIndex(srcLines);
if (bodyStartIndex === -1) {
    console.error('no top-level code found (file is all comments/blank lines)');
    process.exit(1);
}

const exportNames = [];
const header = srcLines.slice(0, bodyStartIndex);
const body = srcLines.slice(bodyStartIndex).map(line => {
    if (line.startsWith('export ')) {
        const match = line.match(/^export const (\w+)/);
        if (match) {
            exportNames.push(match[1]);
        }
        return line.slice('export '.length);
    }
    return line;
});

const wrapperOpen = [
    `define('local_datacurso_heatmap/${name}', [], function() {`,
    `'use strict';`,
];
const wrapperClose = [
    '',
    `return {${exportNames.join(', ')}};`,
    '});',
    `//# sourceMappingURL=${name}.min.js.map`,
];

// mapped[i] === null means the generated line at index i has no mapping segment; otherwise it is
// the 0-based source line/column this generated line's column 0 maps to.
const mapped = [];
const runtime = [];

header.forEach((line, index) => {
    runtime.push(line);
    mapped.push({sourceLine: index, sourceColumn: 0});
});
wrapperOpen.forEach(line => {
    runtime.push(line);
    mapped.push(null);
});
body.forEach((line, index) => {
    runtime.push(line);
    const sourceLine = bodyStartIndex + index;
    const original = srcLines[sourceLine];
    const sourceColumn = original.startsWith('export ') ? 'export '.length : 0;
    mapped.push({sourceLine, sourceColumn});
});
wrapperClose.forEach(line => {
    runtime.push(line);
    mapped.push(null);
});

const encodeVlq = value => {
    const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
    let vlq = value < 0 ? ((-value) << 1) | 1 : value << 1;
    let out = '';
    do {
        let digit = vlq & 31;
        vlq >>>= 5;
        if (vlq > 0) {
            digit |= 32;
        }
        out += ALPHABET[digit];
    } while (vlq > 0);
    return out;
};

let prevSourceLine = 0;
let prevSourceColumn = 0;
const segments = mapped.map(entry => {
    if (!entry) {
        return '';
    }
    const sourceLineDelta = entry.sourceLine - prevSourceLine;
    const sourceColumnDelta = entry.sourceColumn - prevSourceColumn;
    prevSourceLine = entry.sourceLine;
    prevSourceColumn = entry.sourceColumn;
    // [generatedColumn=0, sourceIndex=0 (always this file), sourceLine delta, sourceColumn delta].
    return encodeVlq(0) + encodeVlq(0) + encodeVlq(sourceLineDelta) + encodeVlq(sourceColumnDelta);
});
const mappings = segments.join(';');

const runtimeText = runtime.join('\n') + '\n';
fs.writeFileSync(buildPath, runtimeText, 'utf8');

const map = {
    version: 3,
    file: `${name}.min.js`,
    sources: [`../src/${name}.js`],
    names: [],
    mappings,
    x_datacurso_heatmap_mapping_note: 'Directly authored AMD. Maps exact shared line starts only; wrapper lines intentionally unmapped.',
};
fs.writeFileSync(mapPath, JSON.stringify(map), 'utf8');

console.log(`wrote ${buildPath}`);
console.log(`wrote ${mapPath}`);

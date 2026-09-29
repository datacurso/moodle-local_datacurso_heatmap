// Regenerates a hand-authored AMD build's .min.js.map. The runtime file's body (between an
// anchor line and an end marker) is line-for-line identical to the source body (module wrapper
// aside), so lines map 1:1 by offset; a per-line suffix fallback handles the rare line where the
// runtime text is a trailing substring of the source line (e.g. "export " stripped).
'use strict';
const fs = require('fs');
const path = require('path');

const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

function vlq(value) {
    let signed = value < 0 ? ((-value) << 1) | 1 : value << 1;
    let out = '';
    do {
        let digit = signed & 31;
        signed >>>= 5;
        if (signed > 0) {
            digit |= 32;
        }
        out += ALPHABET[digit];
    } while (signed > 0);
    return out;
}

function findLine(lines, needle, fromIndex = 0) {
    for (let i = fromIndex; i < lines.length; i++) {
        if (lines[i].includes(needle)) {
            return i;
        }
    }
    throw new Error(`anchor not found: ${needle}`);
}

/**
 * @param {string} srcPath Source .js file path.
 * @param {string} runtimePath Built .min.js file path.
 * @param {string} outPath Output .min.js.map path.
 * @param {string} note Free-text note stored in the map for humans.
 * @param {string} anchor Substring identifying the first body line (present in both files).
 * @param {string} endMarker Substring identifying the first line AFTER the body, in the runtime
 *   file (e.g. "return {init};"). Everything from here on is left unmapped.
 */
function genMap(srcPath, runtimePath, outPath, note, anchor, endMarker) {
    const source = fs.readFileSync(srcPath, 'utf8').split(/\r?\n/);
    const runtime = fs.readFileSync(runtimePath, 'utf8').split(/\r?\n/);
    const sourceRel = path.relative(path.dirname(outPath), srcPath).replace(/\\/g, '/');

    const srcAnchor = findLine(source, anchor);
    const runtimeAnchor = findLine(runtime, anchor);
    const runtimeEnd = findLine(runtime, endMarker, runtimeAnchor);

    let cumSourceLine = 0;
    let cumSourceCol = 0;
    const lineSegments = [];

    for (let i = 0; i < runtime.length; i++) {
        const rline = runtime[i];
        let matchIdx = -1;
        let colOffset = 0;
        if (i >= runtimeAnchor && i < runtimeEnd) {
            const sidx = srcAnchor + (i - runtimeAnchor);
            const sline = source[sidx];
            if (sline === rline) {
                matchIdx = sidx;
                colOffset = 0;
            } else if (rline !== '' && sline !== undefined && sline.endsWith(rline)) {
                matchIdx = sidx;
                colOffset = sline.length - rline.length;
            } else {
                throw new Error(`body line ${i} does not correspond to source line ${sidx}:\n  runtime: ${JSON.stringify(rline)}\n  source:  ${JSON.stringify(sline)}`);
            }
        }
        if (matchIdx === -1) {
            lineSegments.push('');
            continue;
        }
        const sourceLineDelta = matchIdx - cumSourceLine;
        const sourceColDelta = colOffset - cumSourceCol;
        lineSegments.push(vlq(0) + vlq(0) + vlq(sourceLineDelta) + vlq(sourceColDelta));
        cumSourceLine = matchIdx;
        cumSourceCol = colOffset;
    }

    const mappings = lineSegments.join(';');
    const map = {
        version: 3,
        file: path.basename(runtimePath),
        sources: [sourceRel],
        names: [],
        mappings,
        x_datacurso_heatmap_mapping_note: note,
    };
    fs.writeFileSync(outPath, JSON.stringify(map));
    return map;
}

module.exports = {genMap};

if (require.main === module) {
    const [, , src, runtime, out, note, anchor, endMarker] = process.argv;
    if (!src || !runtime || !out || !anchor || !endMarker) {
        console.error('usage: node gen_map.cjs <source.js> <runtime.min.js> <out.min.js.map> <note> <anchor> <endMarker>');
        process.exit(1);
    }
    genMap(src, runtime, out, note, anchor, endMarker);
}

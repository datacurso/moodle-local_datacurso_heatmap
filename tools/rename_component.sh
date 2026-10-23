#!/usr/bin/env bash
#
# Idempotent rewrite of the frankenstyle component name:
#   local_datcursoheatmap -> local_datacurso_heatmap
#
# Applies the ordered substitution map from sdd/component-rename/explore over
# every git-tracked file, then git-mv's the lang files. Safe to run more than
# once: after the first run no tracked file contains the strings any rule
# looks for, so a second run is a no-op (verify with `git status`).
#
# Skips itself, tools/check_no_legacy_name.sh, and the (not-yet-created)
# legacy_adoption class + its test, which intentionally keep the legacy
# component name to talk to existing installs.
# Any line containing "formerly local_datcursoheatmap" is a deliberate history note and is
# never rewritten (re-running on an already-renamed tree used to corrupt those lines).
#
# Usage: tools/rename_component.sh   (run from anywhere inside the repo)

set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

SELF="tools/rename_component.sh"
CHECKER="tools/check_no_legacy_name.sh"

# Files that keep the legacy name on purpose and are never rewritten.
SKIP_FILES=(
    "$SELF"
    "$CHECKER"
    "classes/local/legacy_adoption.php"
    "tests/local/legacy_adoption_test.php"
)

is_skipped() {
    local f="$1" s
    for s in "${SKIP_FILES[@]}"; do
        [[ "$f" == "$s" ]] && return 0
    done
    return 1
}

# Rule 6 (DOM id / data-region hyphen form) is code-only: it must not touch
# prose in docs/README/CLAUDE.md, where "datcursoheatmap-0.1.0.zip" and
# "datcursoheatmap-qa" are historical proper nouns, not DOM ids.
is_code_scope() {
    case "$1" in
        amd/*|templates/*|classes/*|view.php|tests/*|tools/*) return 0 ;;
        *) return 1 ;;
    esac
}

count_hits() {
    # $1=pattern (fixed string via -F), $2=file
    grep -F -c -- "$1" "$2" 2>/dev/null || true
}

declare -A totals=([1]=0 [2]=0 [3]=0 [4]=0 [5]=0 [6]=0 [7]=0)

mapfile -t files < <(git ls-files)

for f in "${files[@]}"; do
    is_skipped "$f" && continue
    [[ -f "$f" ]] || continue

    h1=$(count_hits 'local_datcursoheatmap' "$f")
    h2=$(count_hits 'local/datcursoheatmap' "$f")
    h3=$(count_hits 'local-datcursoheatmap' "$f")
    h4=$(count_hits "['datcursoheatmap:" "$f")
    h5=$(count_hits "'local', 'datcursoheatmap'" "$f")
    h7=$(count_hits 'x_datcursoheatmap_mapping_note' "$f")

    # Rule 1: FQ namespace / @package / component string.
    perl -pi -e 'next if /formerly local_datcursoheatmap/; s/local_datcursoheatmap/local_datacurso_heatmap/g' -- "$f"
    # Rule 2: local/ capability names and URLs.
    perl -pi -e 'next if /formerly local_datcursoheatmap/; s{local/datcursoheatmap}{local/datacurso_heatmap}g' -- "$f"
    # Rule 3: CSS class / id hyphen prefix.
    perl -pi -e 'next if /formerly local_datcursoheatmap/; s/local-datcursoheatmap/local-datacurso-heatmap/g' -- "$f"
    # Rule 4: lang capability string keys, e.g. $string['datcursoheatmap:track'].
    perl -pi -e "next if /formerly local_datcursoheatmap/; s/\['datcursoheatmap:/['datacurso_heatmap:/g" -- "$f"
    # Rule 5: xmldb/upgrade savepoint 'local', 'datcursoheatmap' tuples.
    perl -pi -e "next if /formerly local_datcursoheatmap/; s/'local', 'datcursoheatmap'/'local', 'datacurso_heatmap'/g" -- "$f"

    h6=0
    if is_code_scope "$f"; then
        h6=$(grep -c -P '(?<![_/-])datcursoheatmap-(?!qa\b)(?!0\.)' "$f" 2>/dev/null || true)
        # Rule 6: bare DOM id / data-region hyphen form (code-only). Never
        # touches "datcursoheatmap-qa" or "datcursoheatmap-0.x...zip", which
        # are historical proper nouns and only ever appear in docs anyway.
        perl -pi -e 'next if /formerly local_datcursoheatmap/; s/(?<![_\/-])datcursoheatmap-(?!qa\b)(?!0\.)/datacurso-heatmap-/g' -- "$f"
    fi

    # Rule 7: source-map mapping-note key (gen_amd_build.cjs/gen_map.cjs + .map files).
    perl -pi -e 'next if /formerly local_datcursoheatmap/; s/x_datcursoheatmap_mapping_note/x_datacurso_heatmap_mapping_note/g' -- "$f"

    totals[1]=$(( totals[1] + h1 ))
    totals[2]=$(( totals[2] + h2 ))
    totals[3]=$(( totals[3] + h3 ))
    totals[4]=$(( totals[4] + h4 ))
    totals[5]=$(( totals[5] + h5 ))
    totals[6]=$(( totals[6] + h6 ))
    totals[7]=$(( totals[7] + h7 ))
done

# git mv the lang files -- only if the legacy filename still exists, so a
# second run is a no-op.
moved=0
if [[ -f lang/en/local_datcursoheatmap.php ]]; then
    git mv lang/en/local_datcursoheatmap.php lang/en/local_datacurso_heatmap.php
    moved=$(( moved + 1 ))
fi
if [[ -f lang/es/local_datcursoheatmap.php ]]; then
    git mv lang/es/local_datcursoheatmap.php lang/es/local_datacurso_heatmap.php
    moved=$(( moved + 1 ))
fi

echo "rename_component.sh: done."
echo "  rule 1 (local_datcursoheatmap):        ${totals[1]}"
echo "  rule 2 (local/datcursoheatmap):         ${totals[2]}"
echo "  rule 3 (local-datcursoheatmap):         ${totals[3]}"
echo "  rule 4 (['datcursoheatmap:):            ${totals[4]}"
echo "  rule 5 ('local', 'datcursoheatmap'):    ${totals[5]}"
echo "  rule 6 (bare datcursoheatmap-, code):   ${totals[6]}"
echo "  rule 7 (x_datcursoheatmap_mapping_note):${totals[7]}"
echo "  lang files git mv'd:                   ${moved}"

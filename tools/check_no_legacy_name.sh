#!/usr/bin/env bash
#
# Legacy-name gate: fails if any tracked file contains "datcurso" outside the
# allowlist defined in sdd/component-rename/spec + design:
#   - classes/local/legacy_adoption.php and its test (they talk to existing
#     local_datcursoheatmap installs on purpose)
#   - tools/rename_component.sh and this file (their own literal regex/map
#     source necessarily spells out the legacy string)
#   - the `datcursoheatmap-qa` repo name
#   - historical ZIP filenames (datcursoheatmap-<version>[-suffix].zip)
#   - the "History: formerly local_datcursoheatmap" note that the docs batch
#     adds to README.md/CLAUDE.md
#
# Usage: tools/check_no_legacy_name.sh   (exit 0 = clean, exit 1 = residue,
# with each offending file:line printed to stdout).

set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

ALLOWLIST_FILES=(
    "classes/local/legacy_adoption.php"
    "tests/local/legacy_adoption_test.php"
    "tools/rename_component.sh"
    "tools/check_no_legacy_name.sh"
)

# Content that stays legitimate wherever it appears.
ALLOWLIST_LINE_RE='datcursoheatmap-qa|datcursoheatmap-[0-9]+\.[0-9]+\.[0-9]+(-[a-zA-Z0-9]+)?\.zip|formerly local_datcursoheatmap'

is_allowlisted_file() {
    local f="$1" af
    for af in "${ALLOWLIST_FILES[@]}"; do
        [[ "$f" == "$af" ]] && return 0
    done
    return 1
}

fail=0
hits=0

while IFS=: read -r file lineno content; do
    [[ -z "$file" ]] && continue
    if is_allowlisted_file "$file"; then
        continue
    fi
    if [[ "$content" =~ $ALLOWLIST_LINE_RE ]]; then
        continue
    fi
    echo "${file}:${lineno}:${content}"
    fail=1
    hits=$(( hits + 1 ))
done < <(git grep -n -i "datcurso" -- . || true)

if [[ $fail -ne 0 ]]; then
    echo "check_no_legacy_name.sh: ${hits} legacy-name residue line(s) found (see above)." >&2
    exit 1
fi

echo "check_no_legacy_name.sh: clean."
exit 0

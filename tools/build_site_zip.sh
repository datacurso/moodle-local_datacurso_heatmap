#!/usr/bin/env bash
#
# Builds an installation ZIP for our own and client sites, WITH the Spanish language pack.
#
# Release archives (git archive, the Moodle Marketplace package) leave lang/es/ out on purpose
# (.gitattributes: only lang/en ships there; translations go through AMOS). A site installed from
# such a package shows the whole plugin in English even when the site is in Spanish. This script
# takes the same release archive of a git reference and adds lang/es/ from that same reference.
#
# Usage: tools/build_site_zip.sh <git-ref> <output.zip>
#   e.g. tools/build_site_zip.sh origin/dev /tmp/local_datacurso_heatmap.zip
#
# The ZIP has the plugin under datacurso_heatmap/, as Moodle's plugin installer expects.

set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "Usage: $0 <git-ref> <output.zip>" >&2
    exit 2
fi

ref="$1"
out="$(realpath -m "$2")"
cd "$(git rev-parse --show-toplevel)"
git rev-parse --verify --quiet "$ref^{commit}" >/dev/null || { echo "Unknown git reference: $ref" >&2; exit 2; }

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

# The release archive (export-ignore rules applied), then the Spanish pack from the same reference.
git archive --format=tar --prefix=datacurso_heatmap/ "$ref" | tar -x -C "$work"
# git archive applies export-ignore even to an explicit path, so the files are read with git show.
git ls-tree -r --name-only "$ref" -- lang/es | while IFS= read -r file; do
    mkdir -p "$work/datacurso_heatmap/$(dirname "$file")"
    git show "$ref:$file" > "$work/datacurso_heatmap/$file"
done

for lang in en es; do
    [ -f "$work/datacurso_heatmap/lang/$lang/local_datacurso_heatmap.php" ] \
        || { echo "Missing lang/$lang in the package" >&2; exit 1; }
done

rm -f "$out"
(cd "$work" && zip -qr "$out" datacurso_heatmap)
echo "$out"

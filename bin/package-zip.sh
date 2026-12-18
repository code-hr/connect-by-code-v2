#!/bin/sh
# The plugin ZIP of connect.code.hr (uploads/cbc-license/connect-by-code.zip: every update and every
# customer download; the old V1 package is retired). Packs a commit (default HEAD) with git archive:
# .gitattributes export-ignore keeps tests, docs, bin and git files out; untracked files never go in.
#
#   bin/package-zip.sh                         HEAD → the local site's package
#   bin/package-zip.sh "$(git stash create)"   the working tree's tracked changes (development build)
#   CBC_ZIP_DEST=/path/file.zip bin/package-zip.sh
set -eu

root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
ref=${1:-HEAD}
ref=${ref:-HEAD}
site=${CBC_SITE_ROOT:-"$root/../../../../../../connect-by-code/app/public"}
dest=${CBC_ZIP_DEST:-"$site/wp-content/uploads/cbc-license/connect-by-code.zip"}
tmp=$(mktemp "${TMPDIR:-/tmp}/connect-by-code.XXXXXX")

cleanup() {
	rm -f "$tmp"
}
trap cleanup EXIT

mkdir -p "$(dirname "$dest")"

git -C "$root" archive --worktree-attributes --format=zip --prefix=connect-by-code/ --output="$tmp" "$ref"
chmod 644 "$tmp"
mv "$tmp" "$dest"
trap - EXIT

echo "Zip: $dest"

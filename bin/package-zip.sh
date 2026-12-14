#!/bin/sh
# V2 plugin ZIP for the site's update channel 2 (uploads/cbc-license/v2/, never the V1 package one
# folder up). Packs a commit (default HEAD) with git archive: .gitattributes export-ignore keeps
# tests, docs, bin and git files out; untracked files never go in.
#
#   bin/package-zip.sh                         HEAD → the local site's v2 folder
#   bin/package-zip.sh "$(git stash create)"   the working tree's tracked changes (development build)
#   CBC_ZIP_DEST=/path/file.zip bin/package-zip.sh
set -eu

root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
ref=${1:-HEAD}
ref=${ref:-HEAD}
site=${CBC_SITE_ROOT:-"$root/../../../../../../connect-by-code/app/public"}
dest=${CBC_ZIP_DEST:-"$site/wp-content/uploads/cbc-license/v2/connect-by-code.zip"}
tmp=$(mktemp "${TMPDIR:-/tmp}/connect-by-code.XXXXXX")

cleanup() {
	rm -f "$tmp"
}
trap cleanup EXIT

case "$dest" in
	*/cbc-license/connect-by-code.zip)
		echo "Zip: odbijeno, $dest je V1 paket." >&2
		exit 1
		;;
esac

mkdir -p "$(dirname "$dest")"

git -C "$root" archive --worktree-attributes --format=zip --prefix=connect-by-code/ --output="$tmp" "$ref"
chmod 644 "$tmp"
mv "$tmp" "$dest"
trap - EXIT

echo "Zip: $dest"

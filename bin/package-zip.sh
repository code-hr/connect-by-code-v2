#!/bin/sh
set -eu

root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
dest="$root/../../../../../../connect-by-code/app/public/wp-content/uploads/cbc-license/connect-by-code.zip"
tmp=$(mktemp "${TMPDIR:-/tmp}/connect-by-code.XXXXXX.zip")

cleanup() {
	rm -f "$tmp"
}
trap cleanup EXIT

mkdir -p "$(dirname "$dest")"

git -C "$root" archive --worktree-attributes --format=zip --prefix=connect-by-code/ --output="$tmp" HEAD
mv "$tmp" "$dest"
trap - EXIT

echo "Zip: $dest"

#!/usr/bin/env bash
# Test only: makes DIR/php, a chosen PHP CLI binary (another version, or one built without the sodium
# extension: cbc-release/test-env/php-nosodium) in place of the PHP in PATH, for WP-CLI and every php the
# test runs. -n: Local WP's php.ini and its shared extensions are not loaded into a foreign build.
#   bash tests/lib/php-bin.sh DIR BINARY && PATH="DIR:$PATH" bash tests/manual/korak-…sh
set -eu
dir="$1"
bin="$2"
[ -x "$bin" ] || { echo "php-bin: $bin is not executable" >&2; exit 1; }
mkdir -p "$dir"
cat > "$dir/php" <<SHIM
#!/bin/bash
exec "$bin" -n -d memory_limit=256M -d date.timezone=UTC -d error_reporting=-1 -d log_errors=1 -d display_errors=0 "\$@"
SHIM
chmod +x "$dir/php"
"$dir/php" -v | head -1

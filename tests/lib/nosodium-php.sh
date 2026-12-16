#!/usr/bin/env bash
# Test only: makes DIR/php, the PHP in PATH with every sodium_* function disabled and WordPress's sodium_compat
# in pure PHP (tests/nosodium-prepend.php), the closest to a host without the sodium extension that needs no
# other PHP build. Use: bash tests/lib/nosodium-php.sh DIR && PATH="DIR:$PATH" bash tests/manual/korak-…sh
set -eu
dir="$1"
real="$(command -v php)"
plugin="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
list="$("$real" -r 'echo implode(",", get_extension_funcs("sodium") ?: array());')"
[ -n "$list" ] || { echo "nosodium-php: $real nema ekstenziju sodium (nije potrebna aproksimacija)" >&2; exit 1; }
mkdir -p "$dir"
# php -r never runs auto_prepend_file: the code then runs as a script, so it gets the same sodium_compat.
cat > "$dir/php" <<SHIM
#!/bin/bash
flags=(-d disable_functions=$list -d auto_prepend_file="$plugin/tests/nosodium-prepend.php")
if [ "\${1:-}" = -r ]; then
	code="\$2"
	shift 2
	exec "$real" "\${flags[@]}" <(printf '<?php %s' "\$code") "\$@"
fi
exec "$real" "\${flags[@]}" "\$@"
SHIM
chmod +x "$dir/php"

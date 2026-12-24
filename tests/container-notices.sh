#!/usr/bin/env bash
# Verify the exact repository notice, not a shortened or reconstructed copy.
# Requires only already-built, disposable local images. No credentials or services.
set -euo pipefail
if (($# == 0)); then
    echo "Usage: $0 <local-image> [<local-image> ...]" >&2
    exit 2
fi
root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
source_notice="$root/docs/Phurl-2.4.2-LICENSE.txt"
notice="/usr/share/doc/phurl-ng/Phurl-2.4.2-LICENSE.txt"
test -s "$source_notice"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
opts=(--rm --pull never --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true --user 65534:65534)
for image in "$@"; do
    docker image inspect "$image" >/dev/null
    docker run "${opts[@]}" --entrypoint cat "$image" "$notice" > "$tmp/container-notice"
    cmp "$source_notice" "$tmp/container-notice"
    docker run "${opts[@]}" --entrypoint sh "$image" -ec '
        test -r "$1"
        test ! -w "$1"
        test "$(stat -c "%a:%u:%g" "$1")" = "444:0:0"
        if test -d /var/www/html; then
            test -z "$(find /var/www/html -name Phurl-2.4.2-LICENSE.txt -print)"
        fi
    ' sh "$notice"
    printf 'Historical notice matches verbatim, is read-only and outside document root: %s\n' "$image"
done

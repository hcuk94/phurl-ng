#!/usr/bin/env bash
# Verify both exact repository notices, not shortened or reconstructed copies.
# Requires only already-built, disposable local images. No credentials or services.
set -euo pipefail
if (($# == 0)); then
    echo "Usage: $0 <local-image> [<local-image> ...]" >&2
    exit 2
fi
root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
opts=(--rm --pull never --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true --user 65534:65534)
for image in "$@"; do
    docker image inspect "$image" >/dev/null
    for name in LICENSE Phurl-2.4.2-LICENSE.txt; do
        case "$name" in
            LICENSE) source_notice="$root/LICENSE" ;;
            Phurl-2.4.2-LICENSE.txt) source_notice="$root/docs/$name" ;;
        esac
        notice="/usr/share/doc/phurl-ng/$name"
        test -s "$source_notice"
        docker run "${opts[@]}" --entrypoint cat "$image" "$notice" > "$tmp/container-notice"
        cmp "$source_notice" "$tmp/container-notice"
        docker run "${opts[@]}" --entrypoint sh "$image" -ec '
            test -r "$1"
            test ! -w "$1"
            test "$(stat -c "%a:%u:%g" "$1")" = "444:0:0"
            if test -d /var/www/html; then
                test ! -e "/var/www/html/$2"
                test ! -L "/var/www/html/$2"
                if test "$2" = Phurl-2.4.2-LICENSE.txt; then
                    test -z "$(find /var/www/html -name "$2" -print)"
                fi
            fi
        ' sh "$notice" "$name"
        printf 'Project notice %s matches verbatim, is read-only and outside document root: %s\n' "$name" "$image"
    done
done

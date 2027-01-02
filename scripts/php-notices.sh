#!/bin/sh
# Preserve the exact source notices from the pinned official PHP source archive.
set -eu
[ "$#" -eq 3 ] || exit 2
mode=$1
input=$2
out=$3
[ ! -e "$out" ] && [ ! -L "$out" ] || exit 2
script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
manifest=$script_dir/php-notice-sha256sums
archive_hash=f9b561a9990affaf48d0bec376a6b8c15c3324db0eac178b2a90a31bd285db47
version=8.4.29
notice_root=/usr/share/doc/phurl-ng/compiled-php
stage=$(mktemp -d "${out}.stage.XXXXXXXX")
trap 'rm -rf -- "$stage"' EXIT HUP INT TERM
verify_archive() {
    test -f "$1"
    actual=$(sha256sum "$1")
    test "${actual%% *}" = "$archive_hash"
}
write_sources() {
    cat <<'TXT'
PHP 8.4.29 source: https://www.php.net/distributions/php-8.4.29.tar.xz
SHA256: f9b561a9990affaf48d0bec376a6b8c15c3324db0eac178b2a90a31bd285db47
The upstream PHP source archive is retained in the app image at /usr/src/php.tar.xz.
The official PHP Dockerfile base contains this archive; Phurl-ng also builds pdo_mysql from it.
Verbatim licence, notice and patent files are retained from this exact archive.
TXT
}
case "$mode" in
    collect)
        verify_archive "$input"
        test "$(php -r 'echo PHP_VERSION;')" = "$version"
        ;;
    export)
        docker image inspect "$input" >/dev/null
        # The exact already-qualified image only; no network, writes or elevated privileges.
        docker run --rm --pull never --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true --user 65534:65534 --entrypoint cat "$input" /usr/src/php.tar.xz > "$stage/php-8.4.29.tar.xz"
        verify_archive "$stage/php-8.4.29.tar.xz"
        ;;
    *) exit 2 ;;
esac
while read -r hash path; do
    test -n "$hash" && test -n "$path"
    case "$path" in /*|*..*|*[!A-Za-z0-9._/-]*) exit 2 ;; esac
    mkdir -p "$stage/$(dirname -- "$path")"
    case "$mode" in
        collect)
            tar -xJOf "$input" "php-$version/$path" > "$stage/$path"
            ;;
        export)
            docker run --rm --pull never --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true --user 65534:65534 --entrypoint cat "$input" "$notice_root/$path" > "$stage/$path"
            docker run --rm --pull never --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true --user 65534:65534 --entrypoint sh "$input" -ec '
                test -f "$1" && test ! -L "$1" && test ! -w "$1"
                test "$(stat -c "%a:%u:%g" "$1")" = "444:0:0"
                test ! -e /var/www/html/compiled-php
            ' sh "$notice_root/$path"
            ;;
    esac
    test -s "$stage/$path"
    chmod 0444 "$stage/$path"
done < "$manifest"
(cd "$stage"; sha256sum -c "$manifest")
write_sources > "$stage/SOURCES.txt"
if [ "$mode" = export ]; then
    docker run --rm --pull never --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true --user 65534:65534 --entrypoint cat "$input" "$notice_root/SOURCES.txt" > "$stage/.actual-sources"
    cmp "$stage/.actual-sources" "$stage/SOURCES.txt"
    rm -- "$stage/.actual-sources"
    docker run --rm --pull never --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true --user 65534:65534 --entrypoint cat "$input" "$notice_root/NOTICE-SHA256SUMS" > "$stage/.actual-checksums"
    cmp "$stage/.actual-checksums" "$manifest"
    rm -- "$stage/.actual-checksums"
fi
cp -- "$manifest" "$stage/NOTICE-SHA256SUMS"
chmod 0444 "$stage/SOURCES.txt" "$stage/NOTICE-SHA256SUMS"
find "$stage" -type d -exec chmod 0755 '{}' +
if [ "$mode" = export ]; then chmod 0444 "$stage/php-8.4.29.tar.xz"; fi
mv -- "$stage" "$out"
trap - EXIT HUP INT TERM
echo "Exact PHP source notices verified: $mode"

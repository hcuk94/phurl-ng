#!/usr/bin/env bash
# Export and verify the exact compiled notices from the already-built database image.
set -euo pipefail
[[ $# -eq 2 ]]
image=$1
out=$2
[[ ! -e "$out" && ! -L "$out" ]]
docker image inspect "$image" >/dev/null
opts=(--rm --pull never --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true --user 65534:65534)
stage=$(mktemp -d "${out}.stage.XXXXXXXX")
trap 'rm -rf -- "$stage"' EXIT
mkdir "$stage/gosu" "$stage/moby-sys-user" "$stage/golang-x-sys" "$stage/go"
files=(gosu/LICENSE moby-sys-user/LICENSE golang-x-sys/LICENSE golang-x-sys/PATENTS go/LICENSE go/PATENTS SOURCES.txt SHA256SUMS)
for file in "${files[@]}"; do
    notice="/usr/share/doc/phurl-ng/compiled-gosu/$file"
    docker run "${opts[@]}" --entrypoint cat "$image" "$notice" > "$stage/$file"
    docker run "${opts[@]}" --entrypoint sh "$image" -ec '
        test -f "$1"
        test ! -L "$1"
        test ! -w "$1"
        test "$(stat -c "%a:%u:%g" "$1")" = "444:0:0"
    ' sh "$notice"
done
(
    cd "$stage"
    # Check only the expected paths, with independently pinned hashes.
    cat > expected <<'SUMS'
cfc7749b96f63bd31c3c42b5c471bf756814053e847c10f3eb003417bc523d30  gosu/LICENSE
cfc7749b96f63bd31c3c42b5c471bf756814053e847c10f3eb003417bc523d30  moby-sys-user/LICENSE
2d36597f7117c38b006835ae7f537487207d8ec407aa9d9980794b2030cbc067  golang-x-sys/LICENSE
96f408bfae65bf137fc2525d3ecb030271c50c1e90799f87abf8846d8dd505cc  golang-x-sys/PATENTS
911f8f5782931320f5b8d1160a76365b83aea6447ee6c04fa6d5591467db9dad  go/LICENSE
96f408bfae65bf137fc2525d3ecb030271c50c1e90799f87abf8846d8dd505cc  go/PATENTS
e394815db8f0183168182e927851b367104050b65686ed034a64c4e2193cc62d  SOURCES.txt
SUMS
    cmp expected SHA256SUMS
    sha256sum -c expected
    rm -- expected
)
chmod 0444 "$stage/"{gosu/LICENSE,moby-sys-user/LICENSE,golang-x-sys/LICENSE,golang-x-sys/PATENTS,go/LICENSE,go/PATENTS,SOURCES.txt,SHA256SUMS}
mv -- "$stage" "$out"
trap - EXIT
echo "Compiled gosu and Go notices verified from exact database image: $image"

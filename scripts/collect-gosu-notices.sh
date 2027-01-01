#!/bin/sh
# Collect notices from the exact builder module cache and toolchain.
# Inputs: output of go version -m, module cache root, GOROOT, new destination.
set -eu
[ "$#" -eq 4 ] || exit 2
metadata=$1
cache=$2
goroot=$3
out=$4
[ ! -e "$out" ] && [ ! -L "$out" ] || exit 2
test -s "$metadata"
# Refuse an unexpected Go version, linked module version, or module replacement.
awk '
  NR==1 { if ($NF!="go1.27.5") bad=1 }
  $1=="path" { if ($2!="github.com/tianon/gosu") bad=1; paths++ }
  $1=="mod" { if ($2!="github.com/tianon/gosu" || $3!="v0.0.0-20261025094355-29b939aa5bd4") bad=1; mods++ }
  $1=="dep" { deps++; if ($2=="github.com/moby/sys/user" && $3=="v0.4.1") moby++; else if ($2=="golang.org/x/sys" && $3=="v0.1.0") sys++; else bad=1 }
  $1=="=>" { bad=1 }
  END { if (bad || paths!=1 || mods!=1 || deps!=2 || moby!=1 || sys!=1) exit 1 }
' "$metadata"
stage=$(mktemp -d "${out}.stage.XXXXXXXX")
trap 'rm -rf -- "$stage"' EXIT HUP INT TERM
mkdir "$stage/gosu" "$stage/moby-sys-user" "$stage/golang-x-sys" "$stage/go"
copy_verified() {
    src=$1
    dest=$2
    expected=$3
    test -f "$src"
    test -s "$src"
    actual=$(sha256sum "$src")
    [ "${actual%% *}" = "$expected" ]
    cp -- "$src" "$stage/$dest"
    chmod 0444 "$stage/$dest"
}
gosu="$cache/github.com/tianon/gosu@v0.0.0-20261025094355-29b939aa5bd4"
moby="$cache/github.com/moby/sys/user@v0.4.1"
xsys="$cache/golang.org/x/sys@v0.1.0"
apache=cfc7749b96f63bd31c3c42b5c471bf756814053e847c10f3eb003417bc523d30
patents=96f408bfae65bf137fc2525d3ecb030271c50c1e90799f87abf8846d8dd505cc
copy_verified "$gosu/LICENSE" gosu/LICENSE "$apache"
copy_verified "$moby/LICENSE" moby-sys-user/LICENSE "$apache"
copy_verified "$xsys/LICENSE" golang-x-sys/LICENSE 2d36597f7117c38b006835ae7f537487207d8ec407aa9d9980794b2030cbc067
copy_verified "$xsys/PATENTS" golang-x-sys/PATENTS "$patents"
copy_verified "$goroot/LICENSE" go/LICENSE 911f8f5782931320f5b8d1160a76365b83aea6447ee6c04fa6d5591467db9dad
copy_verified "$goroot/PATENTS" go/PATENTS "$patents"
cat > "$stage/SOURCES.txt" <<'TXT'
gosu: github.com/tianon/gosu, commit 29b939aa5bd4dc588af765b8248f6e39150d2565, LICENSE
moby/sys/user: github.com/moby/sys, commit 85a71bbe1faa36c552a960e6a5f3d0cfb632fbbe, LICENSE (v0.4.1)
golang.org/x/sys: github.com/golang/sys, commit 95e765b1cc43ac521bd4fd501e00774e34401449, LICENSE and PATENTS (v0.1.0)
Go runtime: github.com/golang/go, commit f5502b774a978526436e7e00b1ddcdd37467d183, LICENSE and PATENTS (go1.27.5)
TXT
(cd "$stage"; sha256sum gosu/LICENSE moby-sys-user/LICENSE golang-x-sys/LICENSE golang-x-sys/PATENTS go/LICENSE go/PATENTS SOURCES.txt > SHA256SUMS; sha256sum -c SHA256SUMS)
chmod 0444 "$stage/SOURCES.txt" "$stage/SHA256SUMS"
chmod 0755 "$stage" "$stage/gosu" "$stage/moby-sys-user" "$stage/golang-x-sys" "$stage/go"
mv -- "$stage" "$out"
trap - EXIT HUP INT TERM

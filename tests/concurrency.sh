#!/usr/bin/env bash
set -euo pipefail
# Run only against a disposable, loopback-bound CI instance. No redirect is followed.
if [[ "${GITHUB_ACTIONS:-}" != true || "${PHURL_CONCURRENCY_TEST:-}" != 1 ]]; then
    echo 'Run only in an explicitly enabled disposable GitHub Actions instance.' >&2
    exit 1
fi
base=${BASE_URL:-http://localhost:18080}
if [[ "$base" != http://localhost:18080 && "$base" != http://127.0.0.1:18080 ]]; then
    echo 'Concurrency smoke requires an isolated loopback HTTP instance.' >&2
    exit 1
fi
umask 077
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
run_id="race-$(openssl rand -hex 6)"
parallel=8
cookie="$tmp/cookie"

# Get a synthetic account's API credential from the normal UI.
get_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
http() { curl --noproxy '*' --connect-timeout 5 --max-time 15 -sS "$@"; }
assert_status() {
    if [[ "$1" != "$2" ]]; then echo "Expected HTTP $2, got $1" >&2; exit 1; fi
}
http -f -c "$cookie" "$base/admin/login.php" > "$tmp/login"
csrf=$(get_csrf "$tmp/login")
test -n "$csrf"
assert_status "$(http -o "$tmp/login-result" -w '%{http_code}' -b "$cookie" -c "$cookie" --data-urlencode "csrf=$csrf" -d 'form=login&uname=testadmin&password=ci-strong-test-password-only' "$base/admin/login.php")" 302
http -f -b "$cookie" "$base/admin/account.php" > "$tmp/account"
# Refuse to rotate credentials unless we see the known synthetic account.
grep -q 'admin@example.invalid' "$tmp/account"
http -f -b "$cookie" "$base/admin/" > "$tmp/admin"
csrf=$(get_csrf "$tmp/admin")
assert_status "$(http -o "$tmp/token-result" -w '%{http_code}' -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=rotate_token' "$base/admin/api.php")" 200
token=$(sed -n 's/.*id="new-api-key">\([a-f0-9]\{64\}\)<.*/\1/p' "$tmp/token-result")
test "${#token}" = 64

create() {
    local name=$1 destination=$2
    shift 2
    http -o "$tmp/$name.json" -w '%{http_code}' \
        -H "Authorization: Bearer $token" --data-urlencode "url=$destination" \
        -d response=json "$@" "$base/api/create.php" > "$tmp/$name.status"
}
wait_batch() {
    local pid
    for pid in "$@"; do wait "$pid"; done
}

# Distinct links allocated concurrently must have independent short keys.
pids=()
for i in $(seq 1 "$parallel"); do
    create "distinct-$i" "https://example.invalid/$run_id/distinct/$i" -d mode=long &
    pids+=("$!")
done
wait_batch "${pids[@]}"
node - "$tmp" "$parallel" <<'JS'
const fs = require('node:fs');
const [dir, count] = process.argv.slice(2);
const paths = new Set();
for (let i = 1; i <= Number(count); i++) {
    if (fs.readFileSync(dir + '/distinct-' + i + '.status', 'utf8') !== '200') throw Error('Distinct allocation failed: ' + i);
    const result = JSON.parse(fs.readFileSync(dir + '/distinct-' + i + '.json', 'utf8'));
    if (result.code !== '200') throw Error('Unexpected creation response');
    const path = new URL(result.url).pathname;
    if (!/^\/[A-Za-z0-9_-]+$/.test(path) || paths.has(path)) throw Error('Duplicate/invalid short identifier');
    paths.add(path);
}
console.log(paths.size + ' distinct short identifiers assigned concurrently.');
JS

# Exactly one request can win the same custom alias; validate the winner's immutable destination.
pids=()
for i in $(seq 1 "$parallel"); do
    create "alias-$i" "https://example.invalid/$run_id/contender/$i" -d "mode=custom&a=$run_id" &
    pids+=("$!")
done
wait_batch "${pids[@]}"
winner=''
for i in $(seq 1 "$parallel"); do
    result=$(cat "$tmp/alias-$i.status")
    case "$result" in
        200) test -z "$winner"; winner=$i ;;
        409) ;;
        *) echo "Unexpected alias allocation status $result" >&2; head -c 200 "$tmp/alias-$i.json" >&2; echo >&2; exit 1 ;;
    esac
done
test -n "$winner"
expected="https://example.invalid/$run_id/contender/$winner"
echo 'One alias winner, all other contenders rejected.'

read_clicks() {
    http -f -H "Authorization: Bearer $token" "$base/api/stats.php?alias=$run_id" |
        node -e 'let s="";process.stdin.on("data",x=>s+=x).on("end",()=>{const r=JSON.parse(s); if(r.code!=="200" || !Number.isSafeInteger(r.clicks))process.exit(1); console.log(r.clicks);});'
}
assert_status "$(read_clicks)" 0
assert_status "$(http -I -o /dev/null -D "$tmp/head.headers" -w '%{http_code}' "$base/$run_id")" 302
test "$(sed -n 's/^[Ll]ocation: //p' "$tmp/head.headers" | tr -d '\r')" = "$expected"
assert_status "$(read_clicks)" 0

# Parallel GETs should all redirect to the winning destination, never follow it,
# and atomically count the visits (HEAD above must not increase the total).
pids=()
for i in $(seq 1 "$parallel"); do
    http -o /dev/null -D "$tmp/visit-$i.headers" -w '%{http_code}' "$base/$run_id" > "$tmp/visit-$i.status" &
    pids+=("$!")
done
wait_batch "${pids[@]}"
for i in $(seq 1 "$parallel"); do
    assert_status "$(cat "$tmp/visit-$i.status")" 302
    test "$(sed -n 's/^[Ll]ocation: //p' "$tmp/visit-$i.headers" | tr -d '\r')" = "$expected"
done
assert_status "$(read_clicks)" "$parallel"
echo "$parallel concurrent redirects recorded without lost increments; HEAD unchanged."

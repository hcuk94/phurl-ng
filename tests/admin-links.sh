#!/usr/bin/env bash
set -euo pipefail
base=${BASE_URL:-http://localhost:8080}
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
get_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
status() { curl -sS -o "$tmp/body" -w '%{http_code}' "$@"; }
equal() { if [[ "$1" != "$2" ]]; then echo "Expected status $2 got $1"; exit 1; fi; }
login() {
    local cookie=$1 user=$2 pass=$3 token
    curl -fsS -c "$cookie" "$base/admin/login.php" > "$tmp/login"
    token=$(get_csrf "$tmp/login")
    equal "$(status -b "$cookie" -c "$cookie" --data-urlencode "csrf=$token" --data-urlencode "uname=$user" --data-urlencode "password=$pass" -d 'form=login' "$base/admin/login.php")" 302
    curl -fsS -b "$cookie" "$base/admin/" > "$tmp/list"
}
admin="$tmp/admin"
login "$admin" testadmin ci-strong-test-password-only
csrf=$(get_csrf "$tmp/list")
curl -fsS -b "$admin" "$base/admin/site.php" > "$tmp/version"
grep -q "Phurl-ng version $(cat VERSION)" "$tmp/version"
grep -q 'Check GitHub for updates' "$tmp/version"
equal "$(status -b "$admin" -d 'form=check_updates' "$base/admin/site.php")" 403
for i in $(seq -w 1 26); do
    equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" --data-urlencode "url=https://example.org/admin-search-fixture/$i" -d "response=json&a=page-target-$i" "$base/api/create.php")" 200
done
curl -fsS -b "$admin" "$base/admin/?search_url=admin-search-fixture" > "$tmp/page1"
grep -q '26 URL(s) found. Page 1 of 2.' "$tmp/page1"
grep -q 'Next' "$tmp/page1"
grep -q 'page-target-26' "$tmp/page1"
! grep -q 'page-target-01' "$tmp/page1"
curl -fsS -b "$admin" "$base/admin/?search_url=admin-search-fixture&page=2" > "$tmp/page2"
grep -q 'Page 2 of 2' "$tmp/page2"
grep -q 'page-target-01' "$tmp/page2"
grep -q 'Prev' "$tmp/page2"
curl -fsS -b "$admin" "$base/admin/?search_alias=page-target-01" > "$tmp/match"
grep -q '1 URL(s) found.' "$tmp/match"
grep -q 'https://example.org/admin-search-fixture/01' "$tmp/match"
id=$(node -e 'const d=require("fs").readFileSync(process.argv[1],"utf8");const m=d.match(/delete=(\d+)/);if(!m)process.exit(1);console.log(m[1]);' "$tmp/match")
code=$(node -e 'const d=require("fs").readFileSync(process.argv[1],"utf8");const m=d.match(/<tbody>\s*<tr>\s*<td>\d+<\/td>\s*<td>([A-Za-z0-9_-]+)<\/td>/);if(!m)process.exit(1);console.log(m[1]);' "$tmp/match")
curl -fsS -b "$admin" "$base/admin/?search_alias=$code" > "$tmp/bycode"
grep -q '1 URL(s) found.' "$tmp/bycode"
curl -fsS -b "$admin" "$base/admin/?search_url=%25" > "$tmp/literal"
! grep -q 'admin-search-fixture' "$tmp/literal"
equal "$(status -b "$admin" "$base/admin/?delete=$id")" 200
grep -q 'Delete shortened URL?' "$tmp/body"
equal "$(status "$base/page-target-01")" 302
equal "$(status -b "$admin" -d "form=delete_url&id=$id&confirm=1" "$base/admin/")" 403
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=delete_url&id=$id" "$base/admin/")" 400
# Register a second synthetic user to test ownership isolation through the real entry point.
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'form=user_sett&data=10' "$base/admin/site.php")" 200
other="$tmp/other"
curl -fsS -c "$other" "$base/admin/login.php" > "$tmp/register"
othercsrf=$(get_csrf "$tmp/register")
equal "$(status -b "$other" --data-urlencode "csrf=$othercsrf" -d 'form=register&uname=testnormal&email=other@example.invalid&fname=Test&lname=Normal&password=ci-normal-password-only' "$base/admin/login.php")" 200
grep -Fq 'If your registration details were available, your account has been created. Try signing in or use password recovery if needed.' "$tmp/body"
login "$other" testnormal ci-normal-password-only
othercsrf=$(get_csrf "$tmp/list")
equal "$(status -b "$other" "$base/admin/?list=all&search_alias=page-target-01")" 200
grep -q '0 URL(s) found.' "$tmp/body"
equal "$(status -b "$other" "$base/admin/?list=all&delete=$id")" 404
equal "$(status -b "$other" --data-urlencode "csrf=$othercsrf" -d "form=delete_url&id=$id&confirm=1" "$base/admin/?list=all")" 404
# An expired protected link stays unavailable publicly but its owner can adjust expiry by ID.
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'form=url_password&alias=page-target-01&password=ci-expired-link-password' "$base/update_url.php")" 303
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'form=expire_date&alias=page-target-01&expire_date=2001-01-01T00:00' "$base/update_url.php")" 303
equal "$(status "$base/page-target-01")" 404
equal "$(status "$base/page-target-01-")" 404
equal "$(status -b "$admin" "$base/admin/?search_alias=page-target-01")" 200
grep -q 'Edit expiry' "$tmp/body"
equal "$(status -b "$admin" "$base/admin/?edit_expiry=$id")" 200
grep -q '2001-01-01T00:00:00' "$tmp/body"
grep -q 'Manage link:' "$tmp/body"
grep -q 'Set or replace link password' "$tmp/body"
equal "$(status -b "$other" --data-urlencode "csrf=$othercsrf" -d "form=edit_password&id=$id&password=ci-other-link-password" "$base/admin/")" 404
equal "$(status -b "$admin" -d "form=edit_password&id=$id&password=ci-updated-link-password" "$base/admin/")" 403
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=edit_password&id=$id&password=short" "$base/admin/")" 400
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=edit_password&id=$id&password=ci-updated-link-password" "$base/admin/")" 303
equal "$(status "$base/page-target-01")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=remove_password&id=$id" "$base/admin/")" 400
equal "$(status -b "$admin" "$base/admin/?edit_expiry=$id")" 200
grep -q '2001-01-01T00:00:00' "$tmp/body"
grep -q 'Confirm removing the link password' "$tmp/body"
equal "$(status -b "$other" "$base/admin/?edit_expiry=$id")" 404
equal "$(status -b "$other" --data-urlencode "csrf=$othercsrf" -d "form=edit_expiry&id=$id&expire_date=" "$base/admin/")" 404
equal "$(status -b "$admin" -d "form=edit_expiry&id=$id&expire_date=" "$base/admin/")" 403
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=edit_expiry&id=$id&expire_date=2026-02-30T05:30" "$base/admin/")" 400
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=edit_expiry&id=$id&expire_date=" "$base/admin/")" 303
equal "$(status "$base/page-target-01")" 302
curl -sS -o /dev/null -D "$tmp/reactivated-headers" "$base/page-target-01"
grep -qi '^Location: /password.php?alias=page-target-01' "$tmp/reactivated-headers"
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'urlPass=ci-expired-link-password' "$base/password.php?alias=page-target-01")" 200
grep -q 'incorrect password' "$tmp/body"
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'urlPass=ci-updated-link-password' "$base/password.php?alias=page-target-01")" 302
equal "$(status -b "$admin" "$base/page-target-01-")" 200
equal "$(status "$base/page-target-01-")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'form=url_unprotect&alias=page-target-01&confirm=yes' "$base/update_url.php")" 303
json_url() { node -e 'console.log(JSON.parse(require("fs").readFileSync(process.argv[1])).url)' "$tmp/body"; }
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'url=https://example.org/unique-duplicate&response=json' "$base/api/create.php")" 200
owner_url=$(json_url)
equal "$(status -b "$other" --data-urlencode "csrf=$othercsrf" -d 'url=https://example.org/unique-duplicate&response=json' "$base/api/create.php")" 200
other_url=$(json_url)
test "$owner_url" != "$other_url"
equal "$(status -b "$other" --data-urlencode "csrf=$othercsrf" -d 'url=https://example.org/unique-duplicate&response=json' "$base/api/create.php")" 200
test "$other_url" = "$(json_url)"
equal "$(status -b "$other" --data-urlencode "csrf=$othercsrf" -d 'url=https://example.net/other-fixture&response=json&a=other-owned' "$base/api/create.php")" 200
curl -fsS -b "$admin" "$base/admin/?list=all&search_alias=other-owned" > "$tmp/othermatch"
otherid=$(node -e 'const d=require("fs").readFileSync(process.argv[1],"utf8");const m=d.match(/delete=(\d+)/);if(!m)process.exit(1);console.log(m[1]);' "$tmp/othermatch")
grep -q 'testnormal' "$tmp/othermatch"
equal "$(status -b "$admin" "$base/admin/?list=all&edit_expiry=$otherid")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=edit_password&id=$otherid&password=ci-admin-link-password" "$base/admin/?list=all")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=delete_url&id=$otherid&confirm=1" "$base/admin/?list=all")" 303
equal "$(status "$base/other-owned")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=delete_url&id=$id&confirm=1" "$base/admin/")" 303
equal "$(status "$base/page-target-01")" 404
equal "$(status -b "$admin" "$base/admin/?edit_expiry=$id")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=edit_expiry&id=$id&expire_date=" "$base/admin/")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=edit_password&id=$id&password=ci-deleted-link-password" "$base/admin/")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "form=remove_password&id=$id&confirm=yes" "$base/admin/")" 404
equal "$(status "$base/$code")" 404
equal "$(status "$base/page-target-01-")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'url=https://example.net&response=json&a=page-target-01' "$base/api/create.php")" 409
curl -fsS -b "$admin" "$base/admin/?search_alias=page-target-01" > "$tmp/deleted"
grep -q '0 URL(s) found.' "$tmp/deleted"
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'form=user_sett&data=01' "$base/admin/site.php")" 200
curl -fsS -c "$tmp/anon1" "$base/" > "$tmp/anonform"
anoncsrf=$(get_csrf "$tmp/anonform")
equal "$(status -b "$tmp/anon1" --data-urlencode "csrf=$anoncsrf" -d 'url=https://example.org/anon-fixture&response=json' "$base/api/create.php")" 200
anonfirst=$(json_url)
curl -fsS -c "$tmp/anon2" "$base/" > "$tmp/anonform"
anoncsrf=$(get_csrf "$tmp/anonform")
equal "$(status -b "$tmp/anon2" --data-urlencode "csrf=$anoncsrf" -d 'url=https://example.org/anon-fixture&response=json' "$base/api/create.php")" 200
test "$anonfirst" != "$(json_url)"
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'form=user_sett&data=00' "$base/admin/site.php")" 200
echo '2.4.2 regression restoration: search, pagination, scoped confirmed delete and non-reusable identifiers passed.'

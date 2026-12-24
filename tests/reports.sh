#!/usr/bin/env bash
set -euo pipefail
base=${BASE_URL:-http://localhost:8080}
[[ "$base" = http://localhost:8080 || "$base" = http://localhost:18080 ]]
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
get_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
status() { curl -sS -D "$tmp/headers" -o "$tmp/body" -w '%{http_code}' "$@"; }
equal() { if [[ "$1" != "$2" ]]; then echo "Expected status $2 got $1"; exit 1; fi; }
login() {
  local cookie=$1 user=$2 pass=$3 token
  curl -fsS -c "$cookie" "$base/admin/login.php" > "$tmp/login"
  token=$(get_csrf "$tmp/login")
  equal "$(status -b "$cookie" -c "$cookie" --data-urlencode "csrf=$token" -d "form=login&uname=$user&password=$pass" "$base/admin/login.php")" 302
  curl -fsS -b "$cookie" "$base/admin/" > "$tmp/list"
}
admin="$tmp/admin"; owner="$tmp/owner"; guest="$tmp/guest"
login "$admin" testadmin ci-strong-test-password-only
csrf=$(get_csrf "$tmp/list")
login "$owner" testnormal ci-normal-password-only
owner_csrf=$(get_csrf "$tmp/list")
alias=report-fixture
dest=https://example.invalid/report-fixture
equal "$(status -b "$owner" --data-urlencode "csrf=$owner_csrf" --data-urlencode "url=$dest" -d "response=json&mode=custom&a=$alias" "$base/api/create.php")" 200
equal "$(status "$base/$alias")" 302
curl -fsS -c "$guest" "$base/report.php" > "$tmp/form"
guest_csrf=$(get_csrf "$tmp/form")
equal "$(status -b "$guest" -d "alias=$alias&category=phishing" "$base/report.php")" 403
equal "$(status -b "$guest" --data-urlencode "csrf=$guest_csrf" -d "alias=$alias&category=bogus" "$base/report.php")" 400
equal "$(status -b "$guest" --data-urlencode "csrf=$guest_csrf" --data-urlencode "details=$(printf '%0501d' 0)" -d "alias=$alias&category=phishing" "$base/report.php")" 400
equal "$(status -b "$guest" --data-urlencode "csrf=$guest_csrf" --data-urlencode 'details=fixture <script>report</script>' -d "alias=$alias&category=phishing" "$base/report.php")" 303
grep -qi '^Location: /report.php?submitted=1' "$tmp/headers"
cp "$tmp/body" "$tmp/known"
equal "$(status -b "$guest" --data-urlencode "csrf=$guest_csrf" -d 'alias=absent-fixture&category=phishing' "$base/report.php")" 303
grep -qi '^Location: /report.php?submitted=1' "$tmp/headers"
cmp "$tmp/known" "$tmp/body"
curl -fsS -b "$guest" "$base/report.php?submitted=1" > "$tmp/confirm"
grep -q 'Thank you. If this report matched a link' "$tmp/confirm"
! grep -Fq "$dest" "$tmp/confirm"
equal "$(status "$base/$alias")" 302
equal "$(status "$base/admin/reports.php")" 302
equal "$(status -b "$owner" "$base/admin/reports.php")" 302
equal "$(status -b "$admin" "$base/admin/reports.php")" 200
grep -q '1 report(s)' "$tmp/body"
grep -q 'fixture &lt;script&gt;report&lt;/script&gt;' "$tmp/body"
! grep -Fq "$dest" "$tmp/body"
id=$(sed -n 's/.*name="id" value="\([0-9]*\)".*/\1/p' "$tmp/body" | head -1)
test -n "$id"
equal "$(status -b "$owner" --data-urlencode "csrf=$owner_csrf" -d "id=$id&action=review&confirm=yes&reason=owner" "$base/admin/reports.php")" 302
equal "$(status -b "$admin" -d "id=$id&action=review&confirm=yes&reason=no csrf" "$base/admin/reports.php")" 403
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$id&action=review&reason=no confirmation" "$base/admin/reports.php")" 400
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$id&action=resolve&confirm=yes&reason=too soon" "$base/admin/reports.php")" 409
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$id&action=review&confirm=yes&reason=checked" "$base/admin/reports.php")" 303
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$id&action=review&confirm=yes&reason=duplicate" "$base/admin/reports.php")" 409
equal "$(status -b "$admin" "$base/admin/reports.php?status=reviewed")" 200
grep -q 'Reviewed UTC' "$tmp/body"
grep -q 'checked' "$tmp/body"
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$id&action=resolve&confirm=yes&reason=closed" "$base/admin/reports.php")" 303
equal "$(status -b "$admin" "$base/admin/reports.php?status=resolved")" 200
grep -q 'Reviewed UTC' "$tmp/body"
grep -q 'Resolved UTC' "$tmp/body"
grep -q 'checked' "$tmp/body"
grep -q 'closed' "$tmp/body"
equal "$(status "$base/$alias")" 302
# Source cap includes unknown aliases and cannot be bypassed using forged forwarding headers.
for n in 1 2 3; do
  equal "$(status -b "$guest" -H "X-Forwarded-For: 192.0.2.$n" --data-urlencode "csrf=$guest_csrf" -d "alias=absent-fixture&category=other" "$base/report.php")" 303
done
equal "$(status -b "$guest" -H 'X-Forwarded-For: 192.0.2.4' --data-urlencode "csrf=$guest_csrf" -d "alias=$alias&category=other" "$base/report.php")" 429
grep -qi '^Retry-After: 900' "$tmp/headers"
# Consume remaining global allowance with synthetic requests (source remains capped).
# A separate fixture asserts the global counter saturates exactly and does not grow.
for n in $(seq 1 100); do
  equal "$(status -b "$guest" --data-urlencode "csrf=$guest_csrf" -d 'alias=absent-fixture&category=other' "$base/report.php")" 429
done
echo 'Public report neutral submission, source throttle, admin-only reviewed/resolved audit, and no automatic takedown passed.'

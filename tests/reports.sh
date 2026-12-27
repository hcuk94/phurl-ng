#!/usr/bin/env bash
set -euo pipefail
base=${BASE_URL:-http://localhost:8080}
[[ "$base" = http://localhost:8080 || "$base" = http://localhost:18080 || "$base" = http://127.0.0.1:18080 ]]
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
# Avoid crossing the fixed quota boundary during the HTTP fixture.
remaining=$((900-$(date +%s)%900)); if (( remaining < 45 )); then sleep "$((remaining+1))"; fi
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
# Use distinct real sessions so Apache requests are not serialized by PHP's
# session file lock. Two earlier admissions leave exactly three source slots.
for n in $(seq 1 8); do
  curl -fsS -c "$tmp/guest-$n" "$base/report.php" > "$tmp/form-$n"
done
pids=()
for n in $(seq 1 8); do
  token=$(get_csrf "$tmp/form-$n")
  curl -sS -b "$tmp/guest-$n" -H "X-Forwarded-For: 192.0.2.$n" \
    --data-urlencode "csrf=$token" -d "alias=absent-fixture&category=other" \
    -D "$tmp/headers-$n" -o "$tmp/body-$n" -w '%{http_code}' "$base/report.php" > "$tmp/code-$n" &
  pids+=("$!")
done
for pid in "${pids[@]}"; do wait "$pid"; done
test "$(cat "$tmp"/code-* | grep -o '303' | wc -l)" = 3
test "$(cat "$tmp"/code-* | grep -o '429' | wc -l)" = 5
equal "$(status -b "$guest" -H 'X-Forwarded-For: 192.0.2.4' --data-urlencode "csrf=$guest_csrf" -d "alias=$alias&category=other" "$base/report.php")" 429
retry=$(sed -n 's/^[Rr]etry-[Aa]fter: \([0-9]*\).*/\1/p' "$tmp/headers" | head -1)
test "$retry" -ge 1 && test "$retry" -le 900
# A source that is already capped cannot consume any further global slots.
# The following DB-backed fixture verifies count=5, normalized sources,
# and distinct source contention up to the exact instance cap.
for n in $(seq 1 15); do
  equal "$(status -b "$guest" --data-urlencode "csrf=$guest_csrf" -d 'alias=absent-fixture&category=other' "$base/report.php")" 429
done
echo 'Public report neutral submission, source throttle, admin-only reviewed/resolved audit, and no automatic takedown passed.'

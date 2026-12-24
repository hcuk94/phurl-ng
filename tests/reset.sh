#!/usr/bin/env bash
set -euo pipefail
base=http://localhost:8080
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cookie="$tmp/cookie"
get_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
curl -fsS -c "$cookie" "$base/password_reset.php" > "$tmp/reset"
csrf=$(get_csrf "$tmp/reset")
test -n "$csrf"
curl -fsS -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=passreset1&email=admin@example.invalid' "$base/password_reset.php" > "$tmp/requested"
grep -q 'If the account is eligible' "$tmp/requested"
token=$(sed -n 's|.*password_reset.php?rs=\([a-f0-9]\{64\}\).*|\1|p' "${PHURL_TEST_MAIL_CAPTURE}")
test "${#token}" = 64
curl -fsS -b "$cookie" "$base/password_reset.php?rs=$token" > "$tmp/link"
csrf=$(get_csrf "$tmp/link")
curl -fsS -b "$cookie" --data-urlencode "csrf=$csrf" --data-urlencode "rs=$token" -d 'form=passreset2&newPassword1=ci-new-password-123&newPassword2=ci-new-password-123' "$base/password_reset.php" > "$tmp/done"
grep -q 'Password reset. You can log in' "$tmp/done"
curl -fsS -b "$cookie" --data-urlencode "csrf=$csrf" --data-urlencode "rs=$token" -d 'form=passreset2&newPassword1=ci-another-password-123&newPassword2=ci-another-password-123' "$base/password_reset.php" > "$tmp/replay"
grep -q 'Invalid or expired reset request' "$tmp/replay"
curl -fsS -c "$cookie" "$base/admin/login.php" > "$tmp/login"
csrf=$(get_csrf "$tmp/login")
status=$(curl -s -o "$tmp/body" -w '%{http_code}' -b "$cookie" -c "$cookie" --data-urlencode "csrf=$csrf" -d 'form=login&uname=testadmin&password=ci-new-password-123' "$base/admin/login.php")
test "$status" = 302
echo "Password reset mail capture, ownership, one-time token and new-password login passed."
# An outstanding reset must not remain valid after an authenticated password change.
curl -fsS -b "$cookie" "$base/password_reset.php" > "$tmp/form"
csrf=$(get_csrf "$tmp/form")
curl -fsS -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=passreset1&email=admin@example.invalid' "$base/password_reset.php" > "$tmp/requested2"
next_token=$(sed -n 's|.*password_reset.php?rs=\([a-f0-9]\{64\}\).*|\1|p' "${PHURL_TEST_MAIL_CAPTURE}" | tail -1)
test "${#next_token}" = 64
test "$next_token" != "$token"
curl -fsS -b "$cookie" "$base/admin/account.php" > "$tmp/account"
csrf=$(get_csrf "$tmp/account")
status=$(curl -s -o "$tmp/body" -w '%{http_code}' -b "$cookie" -c "$cookie" --data-urlencode "csrf=$csrf" -d 'form=passwordChange&curPassword=ci-new-password-123&newPassword1=ci-final-password-123&newPassword2=ci-final-password-123' "$base/admin/account.php")
test "$status" = 303
curl -fsS -c "$cookie" "$base/password_reset.php?rs=$next_token" > "$tmp/link"
csrf=$(get_csrf "$tmp/link")
curl -fsS -b "$cookie" --data-urlencode "csrf=$csrf" --data-urlencode "rs=$next_token" -d 'form=passreset2&newPassword1=ci-another-password-123&newPassword2=ci-another-password-123' "$base/password_reset.php" > "$tmp/replay2"
grep -q 'Invalid or expired reset request' "$tmp/replay2"
curl -fsS -c "$cookie" "$base/admin/login.php" > "$tmp/login"
csrf=$(get_csrf "$tmp/login")
status=$(curl -s -o "$tmp/body" -w '%{http_code}' -b "$cookie" -c "$cookie" --data-urlencode "csrf=$csrf" -d 'form=login&uname=testadmin&password=ci-final-password-123' "$base/admin/login.php")
test "$status" = 302
echo "Authenticated password change invalidates outstanding reset tokens."

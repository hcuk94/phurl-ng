#!/usr/bin/env bash
# Exercise the real registration endpoint only within the isolated auth CI stack.
set -euo pipefail
[[ "${PHURL_AUTH_TEST_ISOLATED:-}" == 1 && "${COMPOSE_PROJECT_NAME:-}" == phurlauthci ]] || { echo "Refusing non-fixture environment."; exit 1; }
base=http://127.0.0.1:18080
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
notice='If your registration details were available, your account has been created. Try signing in or use password recovery if needed.'
fixture() {
    docker compose exec -T -e PHURL_AUTH_TEST_ISOLATED=1 -e "PHURL_REGISTRATION_TEST_PHASE=$1" app php < tests/registration-fixture.php
}
prepare() {
    curl --max-time 20 --connect-timeout 5 -fsS -c "$1.cookie" "$base/admin/login.php" > "$1.form"
    sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1.form" | head -1 > "$1.csrf"
    [[ $(wc -c < "$1.csrf") -eq 65 ]]
}
register() {
    local prefix=$1 name=$2 email=$3 password=$4 token
    token=$(cat "$prefix.csrf")
    curl --max-time 30 --connect-timeout 5 -sS -b "$prefix.cookie" \
        --data-urlencode "csrf=$token" -d form=register \
        --data-urlencode "uname=$name" --data-urlencode "email=$email" \
        -d 'fname=Synthetic&lname=Registration' --data-urlencode "password=$password" \
        -o "$prefix.body" -w '%{http_code}' "$base/admin/login.php" > "$prefix.status"
}
assert_status() {
    [[ $(cat "$1.status") == "$2" ]] || { echo "Unexpected status for synthetic registration fixture: $(cat "$1.status")"; return 1; }
}
assert_notice() {
    assert_status "$1" 200
    grep -Fq "<p id=\"registration-notice\" class=\"setting-notice setting-success\" role=\"status\">$notice</p>" "$1.body"
    if grep -Fq 'id="error"' "$1.body"; then echo 'Accepted registration incorrectly styled as error'; return 1; fi
    # No submitted email/password or field-specific response.
    if grep -Fqi 'already taken' "$1.body" || grep -Fqi 'already in our database' "$1.body" || grep -Fq 'ci-registration-password-only' "$1.body"; then
        echo 'Unexpected registration disclosure.'; return 1
    fi
}
prepare "$tmp/disabled"
if grep -q 'name="form" value="register"' "$tmp/disabled.form"; then exit 1; fi
register "$tmp/disabled" registrationdisabled disabled@example.invalid ci-registration-password-only
assert_status "$tmp/disabled" 200
if grep -Fq "$notice" "$tmp/disabled.body"; then exit 1; fi
grep -Fq 'id="error"' "$tmp/disabled.body"
if grep -Fq 'id="registration-notice"' "$tmp/disabled.body"; then exit 1; fi
fixture enable
prepare "$tmp/one"
grep -q 'name="form" value="register"' "$tmp/one.form"
# CSRF rejection precedes the registration rate limit and insert.
test "$(curl -sS -b "$tmp/one.cookie" -d 'form=register&uname=csrfblocked&email=csrf@example.invalid&fname=Synthetic&lname=Registration&password=ci-registration-password-only' \
    -o "$tmp/csrf.body" -w '%{http_code}' "$base/admin/login.php")" = 403

register "$tmp/one" registrationfixture registration@example.invalid ci-registration-password-only
assert_notice "$tmp/one"
# Compare identical form responses in the same guest session. The new-account
# log-in state must not change merely because a registration POST completed.
cp "$tmp/one.body" "$tmp/new.body"
for pair in 'authfixture|new-email@example.invalid' 'new-username|authfixture@example.invalid' 'authfixture|authfixture@example.invalid' 'AUTHFIXTURE|case@example.invalid'; do
    IFS='|' read -r name email <<< "$pair"
    register "$tmp/one" "$name" "$email" ci-registration-password-only
    assert_notice "$tmp/one"
    cmp "$tmp/new.body" "$tmp/one.body"
done

prepare "$tmp/race-a"
prepare "$tmp/race-b"
register "$tmp/race-a" registrationrace race-a@example.invalid ci-registration-race-a & a=$!
register "$tmp/race-b" registrationrace race-b@example.invalid ci-registration-race-b & b=$!
wait "$a"
wait "$b"
assert_notice "$tmp/race-a"
assert_notice "$tmp/race-b"

register "$tmp/one" invalidemail invalid ci-registration-password-only
assert_status "$tmp/one" 200
grep -Fq 'Please enter a valid email.' "$tmp/one.body"
grep -Fq 'id="error"' "$tmp/one.body"
if grep -Fq 'id="registration-notice"' "$tmp/one.body"; then exit 1; fi
register "$tmp/one" registrationfixture registration@example.invalid ci-registration-password-only
assert_notice "$tmp/one"
register "$tmp/one" registrationlimited limited@example.invalid ci-registration-password-only
assert_status "$tmp/one" 429

# Presentation-only recovery feedback: malformed email cannot trigger mail,
# and an empty confirmation request cannot mutate any account.
reset_status=$(curl -sS -b "$tmp/one.cookie" --data-urlencode "csrf=$(cat "$tmp/one.csrf")" -d 'form=passreset1&email=invalid' -o "$tmp/reset-ack.body" -w '%{http_code}' "$base/password_reset.php")
[[ $reset_status == 200 ]]
grep -Fq '<p id="reset-notice" class="setting-notice setting-success" role="status">If the account is eligible, a reset link will be sent.</p>' "$tmp/reset-ack.body"
if grep -Fq 'id="error"' "$tmp/reset-ack.body"; then exit 1; fi
reset_status=$(curl -sS -b "$tmp/one.cookie" --data-urlencode "csrf=$(cat "$tmp/one.csrf")" -d 'form=passreset2&rs=' -o "$tmp/reset-error.body" -w '%{http_code}' "$base/password_reset.php")
[[ $reset_status == 200 ]]
grep -Fq '<p id="error" role="alert">Invalid or expired reset request.</p>' "$tmp/reset-error.body"
if grep -Fq 'id="reset-notice"' "$tmp/reset-error.body"; then exit 1; fi
fixture verify
# The genuine new account still works with its chosen credentials.
prepare "$tmp/login"
test "$(curl -sS -b "$tmp/login.cookie" --data-urlencode "csrf=$(cat "$tmp/login.csrf")" -d 'form=login&uname=registrationfixture&password=ci-registration-password-only' \
    -o "$tmp/loggedin.body" -w '%{http_code}' "$base/admin/login.php")" = 302
echo "Registration privacy, default-disabled, CSRF, unique constraints, rate limit and genuine sign-in passed."

#!/usr/bin/env bash
set -euo pipefail
# This script recreates only the explicitly opted-in disposable CI application container.
test "${GITHUB_ACTIONS:-}" = true
test "${PHURL_REPUTATION_TEST:-}" = 1
[[ "${GITHUB_RUN_ID:-}" =~ ^[1-9][0-9]*$ && "${GITHUB_RUN_ATTEMPT:-}" =~ ^[1-9][0-9]*$ ]]
test "${COMPOSE_PROJECT_NAME:-}" = "phurl-php-$GITHUB_RUN_ID-$GITHUB_RUN_ATTEMPT"
for service in app web db; do
  fixture_id=$(docker compose ps -q "$service")
  test -n "$fixture_id"
  test "$(docker inspect -f '{{ index .Config.Labels "com.docker.compose.project" }}' "$fixture_id")" = "$COMPOSE_PROJECT_NAME"
  test "$(docker inspect -f '{{ index .Config.Labels "com.docker.compose.service" }}' "$fixture_id")" = "$service"
done
test "$(docker port "$(docker compose ps -q web)" 8080/tcp)" = 127.0.0.1:18080
test -z "$(docker port "$(docker compose ps -q app)")"
test -z "$(docker port "$(docker compose ps -q db)")"
base=${BASE_URL:-}
test "$base" = http://localhost:18080
umask 077
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cookie="$tmp/cookie"
get_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
request() { curl --noproxy '*' --connect-timeout 5 --max-time 15 -sS -o "$tmp/body" -w '%{http_code}' "$@"; }
equal() { if [[ "$1" != "$2" ]]; then echo "Expected HTTP $2, got $1"; exit 1; fi; }
login() {
  rm -f "$cookie"
  curl --noproxy '*' -fsS -c "$cookie" "$base/admin/login.php" > "$tmp/login"
  csrf=$(get_csrf "$tmp/login")
  test -n "$csrf"
  equal "$(request -b "$cookie" -c "$cookie" --data-urlencode "csrf=$csrf" -d 'form=login&uname=testadmin&password=ci-strong-test-password-only' "$base/admin/login.php")" 302
  curl --noproxy '*' -fsS -b "$cookie" "$base/admin/account.php" > "$tmp/account"
  grep -Fq 'admin@example.invalid' "$tmp/account"
  curl --noproxy '*' -fsS -b "$cookie" "$base/admin/" > "$tmp/admin"
  csrf=$(get_csrf "$tmp/admin")
  test -n "$csrf"
}
# A recreated FPM container obtains a new address; internal nginx uses the
# Docker DNS resolver with a bounded 10-second cache. Wait only for a
# temporary upstream 502; never retry link creation or an ambiguous write.
wait_for_app() {
  local status
  for attempt in {1..15}; do
    status=$(curl --noproxy '*' --connect-timeout 3 --max-time 5 -s -o /dev/null -w '%{http_code}' "$base/")
    [[ "$status" == 200 ]] && return 0
    [[ "$status" == 502 ]] || return 1
    sleep 1
  done
  return 1
}
create() {
  request -H "Authorization: Bearer $key" --data-urlencode "url=$1" -d "response=json&a=$2" "$base/api/create.php"
}
login
equal "$(request -b "$cookie" --data-urlencode "csrf=$csrf" -d form=rotate_token "$base/admin/api.php")" 200
key=$(sed -n 's/.*id="new-api-key">\([a-f0-9]\{64\}\)<.*/\1/p' "$tmp/body")
test "${#key}" = 64
equal "$(create https://blocked.example.invalid/fixture-private-value reputation-old)" 200
equal "$(create https://blocked.example.invalid/fixture-protected-value reputation-protected)" 200
equal "$(create https://notblocked.example.invalid/fixture reputation-allowed)" 200
equal "$(request -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=url_password&alias=reputation-protected&password=ci-link-test-password' "$base/update_url.php")" 303
equal "$(request -I "$base/reputation-old")" 302
equal "$(request "$base/reputation-protected")" 302

PHURL_REPUTATION_DENY_HOSTS=blocked.example.invalid docker compose up -d --no-build --pull never --no-deps --force-recreate --wait app
wait_for_app
equal "$(create https://blocked.example.invalid/fixture-private-value reputation-new)" 403
grep -Fq '"error":["12"]' "$tmp/body"
! grep -q 'fixture-private-value' "$tmp/body"
equal "$(create https://child.blocked.example.invalid/fixture reputation-child)" 403
grep -Fq '"error":["12"]' "$tmp/body"
equal "$(create https://notblocked.example.invalid/new reputation-good)" 200
equal "$(request -I "$base/reputation-old")" 404
equal "$(request "$base/reputation-old")" 404
! grep -q 'fixture-private-value' "$tmp/body"
equal "$(request "$base/reputation-protected")" 404
equal "$(request "$base/password.php?alias=reputation-protected")" 404
equal "$(request -d 'urlPass=ci-link-test-password' "$base/password.php?alias=reputation-protected")" 404
equal "$(request "$base/reputation-old-")" 404
equal "$(request -H "Authorization: Bearer $key" "$base/api/stats.php?alias=reputation-old")" 404
equal "$(request -I "$base/reputation-allowed")" 302
# Blocked destinations remain manageable by their owner, but are not public
# links or statistics pages. Reauthenticate after recreating the fixture.
login
equal "$(request -b "$cookie" "$base/admin/?search_alias=reputation-protected")" 200
grep -q 'Unavailable under site safety policy' "$tmp/body"
grep -q 'fixture-protected-value' "$tmp/body"
! grep -q 'href="/reputation-protected' "$tmp/body"
id=$(sed -n 's/.*edit_expiry=\([0-9]*\)".*/\1/p' "$tmp/body" | head -1)
test -n "$id"
equal "$(request -b "$cookie" "$base/admin/?edit_expiry=$id")" 200
grep -q 'Unavailable under site safety policy' "$tmp/body"
grep -q 'Set or replace link password' "$tmp/body"
! grep -q 'href="https://blocked.example.invalid' "$tmp/body"
equal "$(request -b "$cookie" --data-urlencode "csrf=$csrf" -d "form=edit_password&id=$id&password=ci-blocked-updated-password" "$base/admin/")" 303
equal "$(request -b "$cookie" --data-urlencode "csrf=$csrf" -d "form=edit_expiry&id=$id&expire_date=2040-01-01T00:00" "$base/admin/")" 303
equal "$(request -b "$cookie" "$base/admin/?edit_expiry=$id")" 200
grep -q '2040-01-01T00:00:00' "$tmp/body"
grep -q 'Confirm removing the link password' "$tmp/body"
equal "$(request -b "$cookie" --data-urlencode "csrf=$csrf" -d "form=remove_password&id=$id&confirm=yes" "$base/admin/")" 303
equal "$(request -b "$cookie" "$base/admin/?edit_expiry=$id")" 200
! grep -q 'Confirm removing the link password' "$tmp/body"
grep -q 'Unavailable under site safety policy' "$tmp/body"
equal "$(request "$base/reputation-protected")" 404
equal "$(request "$base/reputation-protected-")" 404
equal "$(request "$base/password.php?alias=reputation-protected")" 404
equal "$(request -H "Authorization: Bearer $key" "$base/api/stats.php?alias=reputation-protected")" 404
echo 'Blocked owner management: password and expiry updated but public resolution remains blocked.'
# Preserve the separate, default-disabled narrow mailto policy; never follow a redirect.
equal "$(create mailto:test@blocked.example.invalid reputation-mailto-disabled)" 400
PHURL_ALLOW_MAILTO=1 PHURL_REPUTATION_DENY_HOSTS=blocked.example.invalid docker compose up -d --no-build --pull never --no-deps --force-recreate --wait app
wait_for_app
equal "$(create mailto:test@blocked.example.invalid reputation-mailto)" 200
equal "$(request -I "$base/reputation-mailto")" 302
grep -qi '^Location: mailto:test@blocked.example.invalid' "$tmp/body"
equal "$(create 'mailto:test@blocked.example.invalid?subject=unexpected' reputation-mailto-headers)" 400
PHURL_ALLOW_MAILTO=0 PHURL_REPUTATION_DENY_HOSTS=blocked.example.invalid docker compose up -d --no-build --pull never --no-deps --force-recreate --wait app
wait_for_app
equal "$(request -I "$base/reputation-mailto")" 404
login
equal "$(request -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://blocked.example.invalid/fixture-private-value&response=html' "$base/api/create.php")" 403
grep -Fq 'Destination unavailable under the site safety policy.' "$tmp/body"
! grep -q 'fixture-private-value' "$tmp/body"

PHURL_REPUTATION_DENY_HOSTS=invalid/host docker compose up -d --no-build --pull never --no-deps --force-recreate --wait app
wait_for_app
equal "$(request -I "$base/reputation-allowed")" 404
equal "$(create https://allowed.invalid/fixture reputation-malformed)" 503
grep -Fq '"error":["13"]' "$tmp/body"

PHURL_REPUTATION_DENY_HOSTS= docker compose up -d --no-build --pull never --no-deps --force-recreate --wait app
wait_for_app
equal "$(request -I "$base/reputation-protected")" 302
grep -qi '^Location: https://blocked.example.invalid/fixture-protected-value' "$tmp/body"
equal "$(request -I "$base/reputation-old")" 302
equal "$(request -H "Authorization: Bearer $key" "$base/api/stats.php?alias=reputation-old")" 200
grep -Fq '"clicks":0' "$tmp/body"
echo 'Local reputation HTTP fixtures passed.'

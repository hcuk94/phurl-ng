#!/usr/bin/env bash
set -euo pipefail
base=${BASE_URL:-http://localhost:8080}
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cookie="$tmp/cookie"
# Reverse proxies must never leak the backend's host, HTTP scheme or port.
curl -sS -D "$tmp/admin-redirect" -o /dev/null -H 'Host: short.example' -H 'X-Forwarded-Proto: https' "$base/admin"
grep -qiE '^HTTP/[^ ]+ 30[18]' "$tmp/admin-redirect"
grep -qiE '^Location: /admin/
?$' "$tmp/admin-redirect"
# The rendered asset URLs are content-addressed, and stale fingerprints never serve new bytes.
curl -fsS -D "$tmp/security-headers" "$base/" > "$tmp/asset-home"
grep -qiE "^Content-Security-Policy: .*style-src 'self'; style-src-attr 'none'" "$tmp/security-headers"
! grep -qiE "^Content-Security-Policy: .*unsafe-inline" "$tmp/security-headers"
grep -qiE '^X-Frame-Options: DENY' "$tmp/security-headers"
grep -qiE '^Permissions-Policy: .*camera=\(\).*geolocation=\(\)' "$tmp/security-headers"
curl -fsS -D "$tmp/security-txt-headers" "$base/.well-known/security.txt" > "$tmp/security-txt"
grep -qiE '^Content-Type: text/plain' "$tmp/security-txt-headers"
cmp -s .well-known/security.txt "$tmp/security-txt"
test "$(curl -sS -o /dev/null -w '%{http_code}' "$base/.well-known/other.txt")" = 404
test "$(curl -sS -o /dev/null -w '%{http_code}' "$base/.well-known/")" = 404
grep -q 'id="shorten-sign-in-link"' "$tmp/asset-home"
! grep -q 'id="surlform"' "$tmp/asset-home"
! grep -q 'id="bookmarklets"' "$tmp/asset-home"
for pair in 'style css' 'phurl js'; do
  read -r stem ext <<< "$pair"
  path=$(grep -oE "/includes/themes/default/$stem\\.[a-f0-9]{64}\\.$ext" "$tmp/asset-home" | head -1)
  test -n "$path"
  curl -fsS -D "$tmp/asset-headers" "$base$path" > "$tmp/asset"
  grep -qi '^Cache-Control: .*immutable' "$tmp/asset-headers"
  grep -qi '^X-Content-Type-Options: nosniff' "$tmp/asset-headers"
  hash=$(sha256sum "$tmp/asset" | cut -d' ' -f1)
  [[ "$path" == *".$hash.$ext" ]]
  stale="/includes/themes/default/$stem.$(printf '%064d' 0).$ext"
  test "$(curl -sS -o /dev/null -w '%{http_code}' "$base$stale")" = 404
  test "$(curl -sS -o /dev/null -w '%{http_code}' -X POST "$base$path")" = 405
done
test "$(curl -sS -o /dev/null -w '%{http_code}' "$base/includes/theme-assets.php")" = 404
test "$(curl -sS -o /dev/null -w '%{http_code}' "$base/includes/UrlPolicy.php")" = 404
for private_path in scripts/migrate.php scripts/schema/runner.php scripts/schema/migrations/0001-baseline-phurl-ng.php scripts/schema/migrations/0002-link-moderation-events.php scripts/schema/migrations/0003-abuse-report-queue.php scripts/report-retention.php; do
  test "$(curl -sS -o /dev/null -w '%{http_code}' "$base/$private_path")" = 404
done
get_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
status() { curl --silent --show-error -o "$tmp/body" -w '%{http_code}' "$@"; }
equal() { if [[ "$1" != "$2" ]]; then echo "Expected status $2, got $1"; exit 1; fi; }
curl -fsS -c "$cookie" "$base/admin/login.php" > "$tmp/login"
grep -q 'User Login' "$tmp/login"
csrf=$(get_csrf "$tmp/login")
test -n "$csrf"
equal "$(status -b "$cookie" -c "$cookie" -d "form=login&uname=testadmin&password=ci-strong-test-password-only" "$base/admin/login.php")" 403
equal "$(status -b "$cookie" -c "$cookie" --data-urlencode "csrf=$csrf" -d "form=login&uname=testadmin&password=ci-strong-test-password-only" "$base/admin/login.php")" 302
curl -fsS -b "$cookie" "$base/admin/" > "$tmp/admin"
grep -q 'Listing urls created by testadmin' "$tmp/admin"
csrf=$(get_csrf "$tmp/admin")

# Only the disposable loopback fixture exercises rejected profile updates.
# Successful edits and identity persistence are covered by the browser suite.
case "$base" in
  http://localhost:*|https://localhost:*|http://127.0.0.1:*|https://127.0.0.1:*)
    curl -fsS -b "$cookie" "$base/admin/account.php" > "$tmp/profile-before"
    grep -q 'Username: testadmin' "$tmp/profile-before"
    grep -q 'admin@example.invalid' "$tmp/profile-before"
    profile_csrf=$(get_csrf "$tmp/profile-before")
    test -n "$profile_csrf"
    grep -E 'id="profile-(first|last)"' "$tmp/profile-before" > "$tmp/profile-fields-before"
    equal "$(status "$base/admin/account.php")" 302
    equal "$(status -b "$cookie" -d 'form=profileChange&fname=Rejected&lname=Fixture' "$base/admin/account.php")" 403
    equal "$(status -b "$cookie" --data-urlencode "csrf=$profile_csrf" -d 'form=profileChange&fname=Rejected&lname=Fixture&profilePassword=incorrect-fixture-password' "$base/admin/account.php")" 200
    grep -q 'Your password was incorrect.' "$tmp/body"
    curl -fsS -b "$cookie" "$base/admin/account.php" > "$tmp/profile-after"
    grep -q 'Username: testadmin' "$tmp/profile-after"
    grep -q 'admin@example.invalid' "$tmp/profile-after"
    grep -E 'id="profile-(first|last)"' "$tmp/profile-after" > "$tmp/profile-fields-after"
    cmp -s "$tmp/profile-fields-before" "$tmp/profile-fields-after"
    echo 'Profile form rejects unauthenticated access, missing CSRF and incorrect password; names and account identity remain unchanged.'
    ;;
esac

# Fresh databases select Phurl-ng. A theme change is admin-only, CSRF-protected,
# and round-trips via a discovered identifier, not an arbitrary filesystem path.
grep -q 'data-theme="phurl-ng"' "$tmp/admin"
curl -fsS -b "$cookie" "$base/admin/site.php" > "$tmp/themes"
grep -q 'id="country-attribution-status" role="status">Country attribution is off. Aggregate click counts remain available.' "$tmp/themes"
grep -q 'Local MMDB databases are supplied and updated by the operator.' "$tmp/themes"
grep -q 'Phurl performs no remote country lookup' "$tmp/themes"
if grep -q 'Regional database updates are disabled' "$tmp/themes"; then exit 1; fi
for pair in 'classic-v2|Phurl Classic v2' 'default|Phurl Classic v3' 'phurl-ng|Phurl-ng'; do
    IFS='|' read -r theme title <<< "$pair"
    grep -q "$title</option>" "$tmp/themes"
    equal "$(status -b "$cookie" -d "form=theme_path&data=$theme" "$base/admin/site.php")" 403
    equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "form=theme_path&data=$theme" "$base/admin/site.php")" 200
    grep -q "data-theme=\"$theme\"" "$tmp/body"
    curl -fsS "$base/" > "$tmp/theme-public"
    grep -q "data-theme=\"$theme\"" "$tmp/theme-public"
    grep -q 'id="shorten-sign-in-link"' "$tmp/theme-public"
    asset=$(grep -oE "/includes/themes/$theme/style\\.[a-f0-9]{64}\\.css" "$tmp/theme-public" | head -1)
    test -n "$asset"
    curl -fsS -D "$tmp/theme-css-headers" "$base$asset" > "$tmp/theme-css"
    grep -qi '^Cache-Control: .*immutable' "$tmp/theme-css-headers"
    hash=$(sha256sum "$tmp/theme-css" | cut -d' ' -f1)
    [[ "$asset" == *".$hash.css" ]]
    equal "$(status "$base/includes/themes/$theme/theme.json")" 404
    equal "$(status "$base/includes/themes/$theme/header.php")" 404
done
for invalid in '../default' 'includes/themes/default/' 'uninstalled' '/tmp'; do
    equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" --data-urlencode "data=$invalid" -d 'form=theme_path' "$base/admin/site.php")" 200
    grep -q 'Select an available theme' "$tmp/body"
    grep -q 'data-theme="phurl-ng"' "$tmp/body"
done
equal "$(status -d 'form=theme_path&data=default' "$base/admin/site.php")" 302
equal "$(status "$base/includes/themes/phurl-ng/style.css")" 404
equal "$(status "$base/includes/themes/unknown/style.$(printf '%064d' 0).css")" 404
equal "$(status "$base/includes/theme-registry.php")" 404
equal "$(status "$base/includes/themes/default/forms/shorten-actions.php")" 404
echo "Theme selection and immutable CSS: all three themes, invalid and unauthorised changes passed."
if [[ ${PHURL_TEST_RELEASE_CACHE:-} == 1 ]]; then
    # Fresh failed metadata is intentionally reused; no remote request is needed.
    for i in {1..4}; do
        equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=check_updates' "$base/admin/site.php")" 200
        grep -q 'Unable to check GitHub' "$tmp/body"
        grep -q 'Update available: 99.0.0' "$tmp/body"
        grep -q 'release-available' "$tmp/body"
    done
    equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=check_updates&automatic=1&release_json=1' "$base/admin/site.php")" 200
    node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if (!r.available || r.state!=="available" || !r.message.includes("Unable to check GitHub") || r.due) process.exit(1);' "$tmp/body"
    equal "$(status -b "$cookie" -d 'form=check_updates&release_json=1' "$base/admin/site.php")" 403
    equal "$(status -d 'form=check_updates&release_json=1' "$base/admin/site.php")" 302
    curl -fsS "$base/" > "$tmp/guest"
    ! grep -q 'Update available: 99.0.0' "$tmp/guest"
fi
# API credentials are displayed once, hashed at rest, and revocable independently of link ownership.
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "form=rotate_token" "$base/admin/api.php")" 200
key=$(sed -n 's/.*id="new-api-key">\([a-f0-9]\{64\}\)<.*/\1/p' "$tmp/body")
test "${#key}" = 64
# An isolated account starts with no API usage. Competing requests must not
# overrun its allowance or fail with database lock errors, including on Apache.
# Avoid testing across the defined UTC-hour boundary.
remaining=$((3600-$(date +%s)%3600))
if (( remaining < 15 )); then sleep "$((remaining+1))"; fi
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=api_limit&data=4' "$base/admin/site.php")" 200
grep -q 'class="setting-notice setting-success" role="status">Settings updated successfully' "$tmp/body"
! grep -q 'id="error"' "$tmp/body"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=api_limit&data=4' "$base/admin/site.php")" 200
grep -q 'class="setting-notice setting-info" role="status">No changes were made' "$tmp/body"
! grep -q 'id="error"' "$tmp/body"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=api_limit&data=0' "$base/admin/site.php")" 200
grep -q 'id="error"' "$tmp/body"
grep -q 'Invalid API limit' "$tmp/body"
! grep -q 'id="setting-notice"' "$tmp/body"
rate_pids=()
for i in $(seq 1 8); do
    curl -sS -D "$tmp/rate-parallel-$i.headers" -o "$tmp/rate-parallel-$i.body" -w '%{http_code}\n' -H "Authorization: Bearer $key" "$base/api/stats.php?alias=rate-limit-fixture" > "$tmp/rate-parallel-$i.status" &
    rate_pids+=("$!")
done
for pid in "${rate_pids[@]}"; do wait "$pid"; done
# A missing synthetic alias is a 404 after a successful quota charge.
cat "$tmp"/rate-parallel-*.status > "$tmp/rate-parallel"
echo "Concurrent quota response status counts:"
sort "$tmp/rate-parallel" | uniq -c
equal "$(grep -c '^404$' "$tmp/rate-parallel")" 4
equal "$(grep -c '^429$' "$tmp/rate-parallel")" 4
for i in $(seq 1 8); do
    if grep -q '^429$' "$tmp/rate-parallel-$i.status"; then
        grep -qi '^Retry-After: [1-9][0-9]*' "$tmp/rate-parallel-$i.headers"
    fi
done
# Listing uses the same exhausted account quota as stats, including concurrent requests.
equal "$(curl -sS -D "$tmp/list-quota-headers" -o "$tmp/body" -w '%{http_code}' -H "Authorization: Bearer $key" "$base/api/links.php")" 429
grep -qi '^Retry-After: [1-9][0-9]*' "$tmp/list-quota-headers"
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if(r.code!=="429"||r.error?.[0]!=="11")process.exit(1)' "$tmp/body"
echo "Concurrent API quota boundary: four accepted, four denied; inventory shares quota."
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=api_limit&data=250' "$base/admin/site.php")" 200
for self in 'https://short.example/a' 'http://WWW.short.example:8080/a'; do
    equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" --data-urlencode "url=$self" -d 'response=json' "$base/api/create.php")" 400
    node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if(r.error?.[0]!=="04")process.exit(1)' "$tmp/body"
done

equal "$(status -H "Authorization: Bearer $key" -d "url=https://example.net&response=json&a=api-test" "$base/api/create.php")" 200
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=api-test")" 200
curl -fsS -D "$tmp/api-headers" -o "$tmp/api-json" -H "Authorization: Bearer $key" "$base/api/stats.php?alias=api-test"
grep -qi "^Content-Type: application/json" "$tmp/api-headers"
grep -qi "^X-Content-Type-Options: nosniff" "$tmp/api-headers"
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if (r.code!=="200" || !r.url.endsWith("/api-test") || "api" in r.data || "password" in r.data || "ip" in r.data) process.exit(1);' "$tmp/api-json"
equal "$(status -H "Authorization: Bearer $key" -d "url=example.org&response=browser-json&a=scheme-test" "$base/api/create.php")" 200
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if(r.destination!=="https://example.org" || !r.url.endsWith("/scheme-test"))process.exit(1)' "$tmp/body"
curl -sS -I "$base/scheme-test" > "$tmp/redirect-headers"
grep -i "Location: https://example.org" "$tmp/redirect-headers"
if grep -qiE '^Set-Cookie:.*PHPSESSID=' "$tmp/redirect-headers"; then
    echo 'Ordinary redirect unexpectedly set a session cookie.'
    exit 1
fi
echo 'Ordinary redirect did not set a session cookie.'
# Unconfigured installations never trust a visitor-controlled country header.
equal "$(status -H 'X-Phurl-Country: GB' -H 'X-Forwarded-For: 127.0.0.1' "$base/scheme-test")" 302
curl -fsS "$base/includes/dynstats.php?alias=scheme-test" > "$tmp/default-country.json"
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1]));if(r.clicks!==1 || r.countries.length!==0 || !r.regions[0].country.startsWith("Unknown")) process.exit(1)' "$tmp/default-country.json"
curl -fsS "$base/scheme-test-" > "$tmp/default-country.html"
grep -q 'id="stats-total"' "$tmp/default-country.html"
! grep -q 'id="stats-geography"' "$tmp/default-country.html"
! grep -q 'Optional offline country datasets' "$tmp/default-country.html"
# Test both the default denial and the explicit compatibility setting, never
# follow a mailto redirect or invoke a real mail client.
if [[ "${PHURL_ALLOW_MAILTO:-0}" == 1 ]]; then
    equal "$(status -H "Authorization: Bearer $key" --data-urlencode 'url=mailto:contact+tag@example.invalid' -d 'response=json&a=mail-scheme-test' "$base/api/create.php")" 200
    curl -sS -I "$base/mail-scheme-test" | grep -qi '^Location: mailto:contact+tag@example.invalid'
    curl -fsS "$base/mail-scheme-test-" > "$tmp/mail-stats"
    grep -q 'href="mailto:contact+tag@example.invalid"' "$tmp/mail-stats"
    # Optional mailto remains gated by the same atomic protection settings.
    equal "$(status -H "Authorization: Bearer $key" --data-urlencode 'url=mailto:contact+tag@example.invalid' --data-urlencode 'expire_date=2099-06-01T12:30:45' --data-urlencode 'password=ci-mailto-password-only' -d 'response=json&mode=custom&a=mail-protection-test' "$base/api/create.php")" 200
    ! grep -q 'ci-mailto-password-only' "$tmp/body"
    curl -sS -I "$base/mail-protection-test" | grep -qi '^Location: /password.php?alias=mail-protection-test'
    equal "$(status "$base/mail-protection-test-")" 404
    equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=mail-protection-test")" 200
    ! grep -q 'ci-mailto-password-only' "$tmp/body"
else
    equal "$(status -H "Authorization: Bearer $key" --data-urlencode 'url=mailto:contact+tag@example.invalid' -d 'response=json&a=mail-scheme-test' "$base/api/create.php")" 400
    equal "$(status -H "Authorization: Bearer $key" --data-urlencode 'url=mailto:contact+tag@example.invalid' --data-urlencode 'password=ci-mailto-password-only' -d 'response=json&a=mail-protection-test' "$base/api/create.php")" 400
    equal "$(status "$base/mail-protection-test")" 404
fi
for bad in 'mailto:one@example.invalid?bcc=other@example.invalid' 'mailto:one%0d%0a@example.invalid' 'ftp://example.invalid' 'javascript:alert(1)'; do
    equal "$(status -H "Authorization: Bearer $key" --data-urlencode "url=$bad" -d 'response=json' "$base/api/create.php")" 400
done
equal "$(status -b "$cookie" "$base/admin/api.php")" 200
! grep -q "$key" "$tmp/body"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "form=rotate_token" "$base/admin/api.php")" 200
second=$(sed -n 's/.*id="new-api-key">\([a-f0-9]\{64\}\)<.*/\1/p' "$tmp/body")
test "${#second}" = 64
test "$key" != "$second"
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=api-test")" 401
equal "$(status -H "Authorization: Bearer $second" "$base/api/stats.php?alias=api-test")" 200
# The admin's existing account limit applies to both endpoints, including token rotation.
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=api_limit&data=1' "$base/admin/site.php")" 200
# A fixed UTC-hour window can reset; an authorized probe consumes its one slot.
limit_window=$(($(date +%s)/3600))
status -H "Authorization: Bearer $second" "$base/api/stats.php?alias=api-test" > /dev/null
if [[ "$limit_window" != "$(($(date +%s)/3600))" ]]; then
    status -H "Authorization: Bearer $second" "$base/api/stats.php?alias=api-test" > /dev/null
fi
equal "$(curl -sS -D "$tmp/limit-headers" -o "$tmp/body" -w '%{http_code}' -H "Authorization: Bearer $second" "$base/api/stats.php?alias=api-test")" 429
grep -qi '^Retry-After: [1-9][0-9]*' "$tmp/limit-headers"
grep -q '"11"' "$tmp/body"
equal "$(curl -sS -D "$tmp/limit-headers" -o "$tmp/body" -w '%{http_code}' -H "Authorization: Bearer $second" -d 'url=https://example.org/rate-fixture&response=json' "$base/api/create.php")" 429
grep -qi '^Retry-After: [1-9][0-9]*' "$tmp/limit-headers"
grep -q '"11"' "$tmp/body"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=api_limit&data=250' "$base/admin/site.php")" 200
equal "$(status -H "Authorization: Bearer $second" "$base/api/stats.php?alias=api-test")" 200
equal "$(status -b "$cookie" -d "url=https://example.org&response=json&a=test-one" "$base/api/create.php")" 403
curl -fsS -b "$cookie" "$base/" > "$tmp/native-form"
grep -q 'id="surlform" method="post" action="/api/create.php"' "$tmp/native-form"
grep -q 'id="alias-long" type="radio" name="mode" data-mode="long" value="default" checked' "$tmp/native-form"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.org/native-form&response=html&mode=custom&a=native-form-test' "$base/api/create.php")" 200
grep -q 'id="server-short-link"' "$tmp/body"
grep -q '/native-form-test' "$tmp/body"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=javascript:alert(1)&response=html&mode=default' "$base/api/create.php")" 400
grep -q 'Unable to shorten URL' "$tmp/body"
# Restore the visible shortcode modes and same-owner eligible duplicate reuse.
get_short() { node -e 'const j=JSON.parse(require("fs").readFileSync(process.argv[1]));console.log(j.url)' "$tmp/body"; }
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.org/unique-duplicate&response=json' "$base/api/create.php")" 200
first_url=$(get_short)
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.org/unique-duplicate&response=json' "$base/api/create.php")" 200
test "$first_url" = "$(get_short)"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.org/unique-duplicate&response=json&mode=short' "$base/api/create.php")" 200
short_url=$(get_short)
test "$(printf '%s' "${short_url##*/}" | wc -c)" -eq 1
test "$short_url" != "$first_url"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.org/unique-duplicate&response=json&mode=long' "$base/api/create.php")" 200
long_url=$(get_short)
test "$long_url" != "$first_url"
test "$(printf '%s' "${long_url##*/}" | wc -c)" -eq 5
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.org&response=json&mode=custom' "$base/api/create.php")" 400
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.org/unique-duplicate&response=json&mode=custom&a=mode-custom' "$base/api/create.php")" 200
grep -q 'mode-custom' "$tmp/body"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.org&response=json&mode=short&a=bad-mode' "$base/api/create.php")" 400
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "url=https://example.org&response=json&a=test-one" "$base/api/create.php")" 200
grep -q 'test-one' "$tmp/body"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "url=https://example.org&response=json&a=test-one" "$base/api/create.php")" 409
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "url=javascript:alert(1)&response=json" "$base/api/create.php")" 400
equal "$(status "$base/test-one")" 302
curl -fsS -b "$cookie" "$base/test-one-" > "$tmp/stats-page"
grep -q 'href="https://example.org" rel="noreferrer noopener"' "$tmp/stats-page"
grep -q 'type="datetime-local"' "$tmp/stats-page"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=expire_date&alias=test-one&expire_date=2099-02-30T12:30' "$base/update_url.php")" 400
code=$(curl -sS -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=expire_date&alias=test-one&expire_date=2099-06-01T12:30' -D "$tmp/updated" -o /dev/null -w '%{http_code}' "$base/update_url.php")
equal "$code" 303
grep -qi '^Location: /test-one-' "$tmp/updated"
curl -fsS -b "$cookie" "$base/test-one-" > "$tmp/expiry-page"
grep -q 'value="2099-06-01T12:30:00"' "$tmp/expiry-page"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=expire_date&alias=test-one&expire_date=' "$base/update_url.php")" 303
curl -sS -I "$base/test-one" | grep -i 'Location: https://example.org'
# Creation applies expiry/password before publishing the link. Test synthetic settings only.
equal "$(status -H "Authorization: Bearer $second" -d 'url=https://example.invalid/atomic-fixture&response=json' "$base/api/create.php")" 200
atomic_plain=$(get_short)
equal "$(status -H "Authorization: Bearer $second" --data-urlencode 'expire_date=2099-06-01T12:30:45' -d 'url=https://example.invalid/atomic-fixture&response=json' "$base/api/create.php")" 200
atomic_expiring=$(get_short)
test "$atomic_expiring" != "$atomic_plain"
equal "$(status -H "Authorization: Bearer $second" --data-urlencode 'expire_date=2099-06-01 12:30:45' -d 'url=https://example.invalid/atomic-fixture&response=json' "$base/api/create.php")" 200
test "$atomic_expiring" = "$(get_short)"
equal "$(status -H "Authorization: Bearer $second" --data-urlencode 'expire_date=2099-06-02T12:30:45' -d 'url=https://example.invalid/atomic-fixture&response=json' "$base/api/create.php")" 200
test "$atomic_expiring" != "$(get_short)"
equal "$(status -H "Authorization: Bearer $second" -d 'url=https://example.invalid/atomic-fixture&response=json' "$base/api/create.php")" 200
test "$atomic_plain" = "$(get_short)"

# A protected create starts gated immediately; it never reuses an unprotected link.
equal "$(status -H "Authorization: Bearer $second" --data-urlencode 'expire_date=2099-06-01T12:30:45' --data-urlencode 'password=ci-atomic-password-only' -d 'url=https://example.invalid/atomic-fixture&response=json' "$base/api/create.php")" 200
atomic_protected=$(get_short)
atomic_code=$(basename "$atomic_protected")
test "$atomic_protected" != "$atomic_plain"
test "$atomic_protected" != "$atomic_expiring"
! grep -q 'ci-atomic-password-only' "$tmp/body"
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if (Object.keys(r).sort().join(",")!=="code,url") process.exit(1);' "$tmp/body"
curl -sS -I "$base/$atomic_code" | grep -qi "^Location: /password.php?alias=$atomic_code"
equal "$(status "$base/$atomic_code-")" 404
equal "$(status -H "Authorization: Bearer $second" "$base/api/stats.php?alias=$atomic_code")" 200
! grep -q 'ci-atomic-password-only' "$tmp/body"
curl -fsS -b "$cookie" "$base/$atomic_code-" > "$tmp/atomic-owner-stats"
grep -q 'value="2099-06-01T12:30:45"' "$tmp/atomic-owner-stats"
! grep -q 'ci-atomic-password-only' "$tmp/atomic-owner-stats"
curl -fsS -c "$tmp/atomic-guest" "$base/password.php?alias=$atomic_code" > "$tmp/atomic-protected"
atomic_csrf=$(get_csrf "$tmp/atomic-protected")
equal "$(status -b "$tmp/atomic-guest" --data-urlencode "csrf=$atomic_csrf" --data-urlencode 'urlPass=ci-atomic-password-only' "$base/password.php?alias=$atomic_code")" 302
equal "$(status -H "Authorization: Bearer $second" --data-urlencode 'expire_date=2099-06-01T12:30:45' --data-urlencode 'password=ci-atomic-password-only' -d 'url=https://example.invalid/atomic-fixture&response=json' "$base/api/create.php")" 200
test "$atomic_protected" != "$(get_short)"
# Errors leave the requested alias available and do not echo secrets.
for expiry in '2099-02-30T12:00' '2099-06-01T12:00Z' '2000-01-01T00:00'; do
    equal "$(status -H "Authorization: Bearer $second" --data-urlencode "expire_date=$expiry" -d 'url=https://example.invalid/atomic-fixture&a=atomic-rejected&response=json' "$base/api/create.php")" 400
    grep -q '"error":\["14"\]' "$tmp/body"
    equal "$(status "$base/atomic-rejected")" 404
done
equal "$(status -H "Authorization: Bearer $second" --data-urlencode 'password=too-short' -d 'url=https://example.invalid/atomic-fixture&a=atomic-rejected&response=json' "$base/api/create.php")" 400
grep -q '"error":\["15"\]' "$tmp/body"
! grep -q 'too-short' "$tmp/body"
equal "$(status "$base/atomic-rejected")" 404
equal "$(status -H "Authorization: Bearer $second" -d 'url=https://example.invalid/atomic-fixture&a=atomic-rejected&response=json' "$base/api/create.php")" 200
# Native form POST uses the very same handler, never echoing a submitted password.
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" --data-urlencode 'expire_date=2099-06-01T12:30' --data-urlencode 'password=ci-native-protected-only' -d 'url=https://example.invalid/native-atomic&a=native-atomic&mode=custom&response=html' "$base/api/create.php")" 200
grep -q 'id="server-short-link"' "$tmp/body"
! grep -q 'ci-native-protected-only' "$tmp/body"
curl -sS -I "$base/native-atomic" | grep -qi '^Location: /password.php?alias=native-atomic'
# A guest cannot set management-only fields even if anonymous creation is enabled.
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=user_sett&data=01' "$base/admin/site.php")" 200
curl -fsS -c "$tmp/atomic-anon" "$base/" > "$tmp/atomic-anon-form"
grep -q 'id="surlform"' "$tmp/atomic-anon-form"
grep -q 'id="bookmarklets"' "$tmp/atomic-anon-form"
! grep -q 'name="expire_date"' "$tmp/atomic-anon-form"
anon_settings_csrf=$(get_csrf "$tmp/atomic-anon-form")
equal "$(status -b "$tmp/atomic-anon" --data-urlencode "csrf=$anon_settings_csrf" --data-urlencode 'password=ci-not-anonymous-password' -d 'url=https://example.invalid/anonymous-atomic&a=anonymous-atomic&response=json' "$base/api/create.php")" 403
grep -q '"error":\["16"\]' "$tmp/body"
! grep -q 'ci-not-anonymous-password' "$tmp/body"
equal "$(status "$base/anonymous-atomic")" 404
equal "$(status -b "$tmp/atomic-anon" --data-urlencode "csrf=$anon_settings_csrf" -d 'url=https://example.invalid/anonymous-atomic&a=anonymous-atomic&response=json' "$base/api/create.php")" 200
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=user_sett&data=00' "$base/admin/site.php")" 200
# The dynamic statistics response preserves structured data for the native UI.
curl -fsS -D "$tmp/stats-headers" -o "$tmp/stats-json" "$base/includes/dynstats.php?alias=test-one"
grep -qi '^Content-Type: application/json' "$tmp/stats-headers"
node -e 'const x=JSON.parse(require("fs").readFileSync(process.argv[1]));if(!Number.isSafeInteger(x.clicks)||x.clicks<1||!x.regions.some(r=>r.country.includes("Unknown")&&r.clicks>=1))process.exit(1);' "$tmp/stats-json"
equal "$(status -b "$cookie" -d "form=url_password&alias=test-one&password=strong-url-password" "$base/update_url.php")" 403
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "form=url_password&alias=test-one&password=strong-url-password" "$base/update_url.php")" 303
equal "$(status "$base/test-one-")" 404
cp "$tmp/body" "$tmp/private-stats"
equal "$(status "$base/nonexistent-test-link-")" 404
cmp "$tmp/body" "$tmp/private-stats"
grep -q 'Statistics unavailable or private' "$tmp/body"
equal "$(status "$base/includes/dynstats.php?alias=test-one")" 404
equal "$(status "$base/test-one")" 302
curl -sS -I "$base/test-one" | grep -i 'Location: /password.php?alias=test-one'
curl -fsS -c "$tmp/guest" "$base/password.php?alias=test-one" > "$tmp/protected"
guest_csrf=$(get_csrf "$tmp/protected")
equal "$(status -b "$tmp/guest" --data-urlencode "csrf=$guest_csrf" -d "urlPass=wrong" "$base/password.php?alias=test-one")" 200
grep -q 'incorrect password' "$tmp/body"
equal "$(status -b "$tmp/guest" --data-urlencode "csrf=$guest_csrf" -d "urlPass=strong-url-password" "$base/password.php?alias=test-one")" 302
equal "$(status -b "$cookie" -d 'form=url_unprotect&alias=test-one&confirm=yes' "$base/update_url.php")" 403
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=url_unprotect&alias=test-one' "$base/update_url.php")" 400
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=url_unprotect&alias=test-one&confirm=yes' "$base/update_url.php")" 303
equal "$(status "$base/test-one-")" 200
curl -sS -I "$base/test-one" | grep -i 'Location: https://example.org'
equal "$(status -b "$cookie" "$base/admin/logout.php")" 403
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" "$base/admin/logout.php")" 303
equal "$(status -b "$cookie" "$base/admin/")" 302
curl -fsS -c "$tmp/anonymous-disabled" "$base/" > "$tmp/anonymous-form"
anonymous_csrf=$(get_csrf "$tmp/anonymous-form")
equal "$(status -b "$tmp/anonymous-disabled" --data-urlencode "csrf=$anonymous_csrf" -d 'url=https://example.org/anonymous-fixture&response=json' "$base/api/create.php")" 401
echo "Original login, shorten, redirect, protected link, and logout workflows passed."

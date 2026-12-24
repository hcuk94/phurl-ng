#!/usr/bin/env bash
set -euo pipefail
base=${BASE_URL:-http://localhost:8080}
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cookie="$tmp/cookie"
# The rendered asset URLs are content-addressed, and stale fingerprints never serve new bytes.
curl -fsS "$base/" > "$tmp/asset-home"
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
echo "Concurrent API quota boundary: four accepted, four denied."
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=api_limit&data=250' "$base/admin/site.php")" 200
equal "$(status -H "Authorization: Bearer $key" -d "url=https://example.net&response=json&a=api-test" "$base/api/create.php")" 200
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=api-test")" 200
curl -fsS -D "$tmp/api-headers" -o "$tmp/api-json" -H "Authorization: Bearer $key" "$base/api/stats.php?alias=api-test"
grep -qi "^Content-Type: application/json" "$tmp/api-headers"
grep -qi "^X-Content-Type-Options: nosniff" "$tmp/api-headers"
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if (r.code!=="200" || !r.url.endsWith("/api-test") || "api" in r.data || "password" in r.data || "ip" in r.data) process.exit(1);' "$tmp/api-json"
equal "$(status -H "Authorization: Bearer $key" -d "url=example.org&response=json&a=scheme-test" "$base/api/create.php")" 200
curl -sS -I "$base/scheme-test" | grep -i "Location: https://example.org"
# Unconfigured installations never trust a visitor-controlled country header.
equal "$(status -H 'X-Phurl-Country: GB' -H 'X-Forwarded-For: 127.0.0.1' "$base/scheme-test")" 302
curl -fsS "$base/includes/dynstats.php?alias=scheme-test" > "$tmp/default-country.json"
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1]));if(r.clicks!==1 || r.countries.length!==0 || !r.regions[0].country.startsWith("Unknown")) process.exit(1)' "$tmp/default-country.json"
# Test both the default denial and the explicit compatibility setting, never
# follow a mailto redirect or invoke a real mail client.
if [[ "${PHURL_ALLOW_MAILTO:-0}" == 1 ]]; then
    equal "$(status -H "Authorization: Bearer $key" --data-urlencode 'url=mailto:contact+tag@example.invalid' -d 'response=json&a=mail-scheme-test' "$base/api/create.php")" 200
    curl -sS -I "$base/mail-scheme-test" | grep -qi '^Location: mailto:contact+tag@example.invalid'
    curl -fsS "$base/mail-scheme-test-" > "$tmp/mail-stats"
    grep -q 'href="mailto:contact+tag@example.invalid"' "$tmp/mail-stats"
else
    equal "$(status -H "Authorization: Bearer $key" --data-urlencode 'url=mailto:contact+tag@example.invalid' -d 'response=json&a=mail-scheme-test' "$base/api/create.php")" 400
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

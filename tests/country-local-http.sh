#!/usr/bin/env bash
# Isolated native CI only; never run against a production database.
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${PHURL_DB_HOST:-} == 127.0.0.1 && ${PHURL_DB_NAME:-} == phurl3 && ${PHURL_DB_USER:-} == phurl && ${PHURL_DB_PASSWORD:-} == ci-test-only ]]
tmp=$(mktemp -d)
pid=
cleanup(){ if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi; rm -rf -- "$tmp"; }
trap cleanup EXIT
base64 -d tests/fixtures/geoip2-country-test.mmdb.b64 > "$tmp/test.mmdb"
echo "fc12d6470b35b70bd3e4534dd433d3e262a6c73f7682f85c344e832d4190f02b  $tmp/test.mmdb" | sha256sum -c -
php -r '
require "includes/config.php"; require "includes/functions.php"; db_connect();
$owner=db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE uname=? AND email=? AND type=?",["testadmin","admin@example.invalid","a"])->fetchColumn();
if(!$owner || db_query("SELECT COUNT(*) FROM ".DB_PREFIX."urls WHERE BINARY code=? OR BINARY alias=?",["country-local-ci","country-local-ci"])->fetchColumn()!=0) exit(1);
insert_url("https://example.invalid/country-local-ci","country-local-ci","",$owner);
'
PHURL_COUNTRY_SOURCE=local_mmdb PHURL_COUNTRY_DB="$tmp/test.mmdb" PHURL_COUNTRY_TRUSTED_PEERS=127.0.0.1 php -S 127.0.0.1:18082 scripts/router.php > "$tmp/server.log" 2>&1 &
pid=$!
base=http://127.0.0.1:18082
for i in {1..10}; do
  kill -0 "$pid"
  if curl --noproxy '*' -fsS "$base/" > /dev/null; then break; fi
  sleep 1
done
# The native HTTP suite runs reset.sh first; use its final synthetic password.
cookie="$tmp/cookie"
curl --noproxy '*' -fsS -c "$cookie" "$base/admin/login.php" > "$tmp/login"
csrf=$(sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$tmp/login" | head -1)
test -n "$csrf"
[[ $(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -b "$cookie" -c "$cookie" --data-urlencode "csrf=$csrf" -d 'form=login&uname=testadmin&password=ci-final-password-123' "$base/admin/login.php") == 302 ]]
curl --noproxy '*' -fsS -b "$cookie" "$base/admin/site.php" > "$tmp/country-admin.html"
grep -q 'id="country-attribution-status" role="status">Country attribution is configured and available. Some clicks may still have an unknown country.' "$tmp/country-admin.html"
grep -q 'Local MMDB databases are supplied and updated by the operator.' "$tmp/country-admin.html"
grep -q 'Phurl performs no remote country lookup' "$tmp/country-admin.html"
if grep -Fq "$tmp/test.mmdb" "$tmp/country-admin.html"; then exit 1; fi
if grep -q 'Regional lookup is currently disabled' "$tmp/country-admin.html"; then exit 1; fi
curl --noproxy '*' -fsS "$base/country-local-ci-" > "$tmp/enabled-empty.html"
grep -q 'id="stats-geography"' "$tmp/enabled-empty.html"
grep -q 'id="stats-world-map"' "$tmp/enabled-empty.html"
grep -q 'New clicks may include a coarse country estimate' "$tmp/enabled-empty.html"
get(){ curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' "$@" "$base/country-local-ci"; }
[[ $(get --interface 127.0.0.1 -H 'X-Forwarded-For: 81.2.69.160') == 302 ]]
[[ $(get --interface 127.0.0.1 -H 'X-Forwarded-For: 2001:218::') == 302 ]]
[[ $(get --interface 127.0.0.2 -H 'X-Forwarded-For: 81.2.69.160' -H 'X-Phurl-Country: GB') == 302 ]]
[[ $(get --interface 127.0.0.1 -H 'X-Forwarded-For: 81.2.69.160, invalid') == 302 ]]
[[ $(get --interface 127.0.0.1) == 302 ]]
[[ $(get --interface 127.0.0.1 -I -H 'X-Forwarded-For: 81.2.69.160') == 302 ]]
curl --noproxy '*' -fsS "$base/includes/dynstats.php?alias=country-local-ci" > "$tmp/stats.json"
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if(r.clicks!==5 || r.countryScope!=="listed" || JSON.stringify(r.countries)!==JSON.stringify([{code:"GB",clicks:1},{code:"JP",clicks:1}]) || !r.regions.some(x=>x.country.startsWith("Unknown")&&x.clicks===3))process.exit(1)' "$tmp/stats.json"
php -r '
require "includes/config.php";require "includes/functions.php";db_connect();
$columns=db_query("SHOW COLUMNS FROM ".DB_PREFIX."stats")->fetchAll(PDO::FETCH_COLUMN);
if($columns!==["alias","country","clicks"])exit(1);
if(db_query("SELECT ip FROM ".DB_PREFIX."urls WHERE BINARY code=?",["country-local-ci"])->fetchColumn()!=="")exit(1);
'
# Loss of the local database reports unavailable without exposing its path.
mv "$tmp/test.mmdb" "$tmp/missing.mmdb"
curl --noproxy '*' -fsS -b "$cookie" "$base/admin/site.php" > "$tmp/unavailable.html"
grep -q 'id="country-attribution-status" role="status">Country attribution is configured but unavailable. Aggregate click counts remain available.' "$tmp/unavailable.html"
if grep -Fq "$tmp/test.mmdb" "$tmp/unavailable.html"; then exit 1; fi
echo 'Application-local country estimates verified through real HTTP, no new visitor identity fields.'

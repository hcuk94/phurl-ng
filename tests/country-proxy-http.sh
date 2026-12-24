#!/usr/bin/env bash
# This intentionally inserts synthetic data only into the disposable native CI DB.
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${PHURL_DB_HOST:-} == 127.0.0.1 && ${PHURL_DB_NAME:-} == phurl3 && ${PHURL_DB_USER:-} == phurl && ${PHURL_DB_PASSWORD:-} == ci-test-only ]]
tmp=$(mktemp -d)
pid=
cleanup(){ if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi; rm -rf -- "$tmp"; }
trap cleanup EXIT
# The only link belongs to the known synthetic CI test account; refuse collisions.
php -r '
require "includes/config.php"; require "includes/functions.php"; db_connect();
$owner=db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE uname=? AND email=? AND type=?",["testadmin","admin@example.invalid","a"])->fetchColumn();
if(!$owner || db_query("SELECT COUNT(*) FROM ".DB_PREFIX."urls WHERE BINARY code=? OR BINARY alias=?",["country-proxy-ci","country-proxy-ci"])->fetchColumn()!=0) exit(1);
insert_url("https://example.invalid/country-proxy-ci","country-proxy-ci","",$owner);
'
PHURL_COUNTRY_SOURCE=offline_proxy PHURL_COUNTRY_TRUSTED_PEERS=127.0.0.1 php -S 127.0.0.1:18081 scripts/router.php > "$tmp/server.log" 2>&1 &
pid=$!
base=http://127.0.0.1:18081
for i in {1..10}; do
  kill -0 "$pid"
  if curl --noproxy '*' -fsS "$base/" > /dev/null; then break; fi
  sleep 1
done
get(){ curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' "$@" "$base/country-proxy-ci"; }
[[ $(get --interface 127.0.0.1 -H 'X-Phurl-Country: GB') == 302 ]]
[[ $(get --interface 127.0.0.1 -H 'X-Phurl-Country: FR') == 302 ]]
[[ $(get --interface 127.0.0.2 -H 'X-Phurl-Country: US' -H 'X-Forwarded-For: 127.0.0.1') == 302 ]]
[[ $(get --interface 127.0.0.1 -H 'X-Phurl-Country: GB,US') == 302 ]]
[[ $(get --interface 127.0.0.1) == 302 ]]
[[ $(get --interface 127.0.0.1 -H 'X-Phurl-Country: ZZ') == 302 ]]
[[ $(get --interface 127.0.0.1 -I -H 'X-Phurl-Country: DE') == 302 ]]
curl --noproxy '*' -fsS "$base/includes/dynstats.php?alias=country-proxy-ci" > "$tmp/stats.json"
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if(r.clicks!==6 || r.countryScope!=="listed" || JSON.stringify(r.countries)!==JSON.stringify([{code:"FR",clicks:1},{code:"GB",clicks:1}]) || !r.regions.some(x=>x.country.startsWith("Unknown")&&x.clicks===4))process.exit(1)' "$tmp/stats.json"
curl --noproxy '*' -fsS "$base/country-proxy-ci-" > "$tmp/map.html"
grep -q 'data-country="GB"' "$tmp/map.html"
grep -q 'IP geolocation by DB-IP' "$tmp/map.html"
# Aggregate table contains no new identity fields, and the URL IP column stays empty.
php -r '
require "includes/config.php";require "includes/functions.php";db_connect();
$columns=db_query("SHOW COLUMNS FROM ".DB_PREFIX."stats")->fetchAll(PDO::FETCH_COLUMN);
if($columns!==["alias","country","clicks"]) exit(1);
if(db_query("SELECT ip FROM ".DB_PREFIX."urls WHERE BINARY code=?",["country-proxy-ci"])->fetchColumn()!=="")exit(1);
'
echo 'Trusted offline peer accepted; spoofed/unknown country counts preserved, HEAD not counted, no visitor fields.'

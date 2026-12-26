#!/usr/bin/env bash
# Test only the disposable CI project, with synthetic addresses and a test MMDB.
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${GITHUB_RUN_ID:-} =~ ^[0-9]+$ && ${GITHUB_RUN_ATTEMPT:-} =~ ^[0-9]+$ ]]
[[ ${COMPOSE_PROJECT_NAME:-} == phurl-php-${GITHUB_RUN_ID}-${GITHUB_RUN_ATTEMPT} && ${PHURL_BIND_PORT:-} == 18080 ]]
tmp=$(mktemp -d)
cleanup() { rm -rf -- "$tmp"; }
trap cleanup EXIT
chmod 755 "$tmp"
base64 -d tests/fixtures/geoip2-country-test.mmdb.b64 > "$tmp/country.mmdb"
echo "fc12d6470b35b70bd3e4534dd433d3e262a6c73f7682f85c344e832d4190f02b  $tmp/country.mmdb" | sha256sum -c -
chmod 444 "$tmp/country.mmdb"
cat > "$tmp/override.yml" <<YAML
services:
  app:
    environment:
      PHURL_COUNTRY_SOURCE: local_mmdb
      PHURL_COUNTRY_DB: /opt/phurl/geo/country.mmdb
      PHURL_COUNTRY_TRUSTED_PEERS: 127.0.0.1
      PHURL_COUNTRY_CLIENT_HEADER: x-forwarded-for
    volumes:
      - $tmp:/opt/phurl/geo:ro
YAML
compose=(docker compose -f compose.yml -f "$tmp/override.yml")
"${compose[@]}" up -d --no-deps --no-build --force-recreate --wait app
"${compose[@]}" exec -T app php -r '
require "/var/www/html/includes/config.php"; require "/var/www/html/includes/functions.php"; db_connect();
$owner=db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE uname=? AND email=? AND type=?",["testadmin","admin@example.invalid","a"])->fetchColumn();
if(!$owner || db_query("SELECT COUNT(*) FROM ".DB_PREFIX."urls WHERE BINARY code=? OR BINARY alias=?",["country-fpm-ci","country-fpm-ci"])->fetchColumn()!=0) throw new RuntimeException("Synthetic owner or alias fixture invalid");
if(!phurl_country_attribution_enabled()) throw new RuntimeException("Mounted test database or packaged reader unavailable");
insert_url("https://example.invalid/country-fpm-ci","country-fpm-ci","",$owner); echo "Country fixture and packaged reader ready.\n";
'
for i in {1..20}; do
  if curl --noproxy '*' -fsS http://127.0.0.1:18080/ >/dev/null; then break; fi
  sleep 1
done
# A request originating from the web container's loopback is a configured
# trusted peer; the published host port remains untrusted. No remote HTTP
# requests are made; nc prints the redirect without following it.
trusted() {
  local method=$1 header=$2 response
  response=$({ printf '%s /country-fpm-ci HTTP/1.0\r\nHost: localhost\r\n%s\r\nConnection: close\r\n\r\n' "$method" "$header"; sleep 1; } |
    "${compose[@]}" exec -T web nc -w 5 127.0.0.1 8080) || { echo "Failed test transport for $method"; return 1; }
  printf "Trusted %s: %s\n" "$method" "${response%%$'\r\n'*}"
  [[ $response =~ ^HTTP/1\.[01]\ 302\  ]]
}
trusted GET 'X-Forwarded-For: 89.160.20.128, 81.2.69.160'
trusted GET 'X-Forwarded-For: 2001:218::'
status=$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -H 'X-Forwarded-For: 81.2.69.160' -H 'X-Phurl-Country: GB' http://127.0.0.1:18080/country-fpm-ci)
echo "Untrusted published port: $status"
[[ $status == 302 ]]
trusted GET 'X-Forwarded-For: 81.2.69.160, invalid'
trusted HEAD 'X-Forwarded-For: 81.2.69.160'
# An invalid replacement is fail-closed and still permits the redirect.
printf 'invalid country database' > "$tmp/corrupt"
chmod 444 "$tmp/corrupt"
mv "$tmp/corrupt" "$tmp/country.mmdb"
trusted GET 'X-Forwarded-For: 81.2.69.160'
curl --noproxy '*' -fsS 'http://127.0.0.1:18080/includes/dynstats.php?alias=country-fpm-ci' > "$tmp/stats.json"
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if(r.clicks!==5 || r.countryScope!=="listed" || JSON.stringify(r.countries)!==JSON.stringify([{code:"GB",clicks:1},{code:"JP",clicks:1}]) || !r.regions.some(x=>x.country.startsWith("Unknown")&&x.clicks===3)){console.error("Unexpected synthetic aggregate:",r);process.exit(1)}' "$tmp/stats.json"
"${compose[@]}" exec -T app php -r '
require "/var/www/html/includes/config.php";require "/var/www/html/includes/functions.php";db_connect();
if(db_query("SHOW COLUMNS FROM ".DB_PREFIX."stats")->fetchAll(PDO::FETCH_COLUMN)!==["alias","country","clicks"])exit(1);
if(db_query("SELECT ip FROM ".DB_PREFIX."urls WHERE BINARY code=?",["country-fpm-ci"])->fetchColumn()!=="")exit(1);
'
docker compose up -d --no-deps --no-build --force-recreate --wait app
echo 'Supported Nginx/PHP-FPM local country lookup, proxy trust, corrupt database and privacy verified.'

#!/usr/bin/env bash
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${GITHUB_RUN_ID:-} =~ ^[0-9]+$ && ${GITHUB_RUN_ATTEMPT:-} =~ ^[0-9]+$ ]]
[[ ${COMPOSE_PROJECT_NAME:-} == phurl-php-${GITHUB_RUN_ID}-${GITHUB_RUN_ATTEMPT} && ${PHURL_BIND_PORT:-} == 18080 ]]
for service in app web db; do
  id=$(docker compose ps -q "$service")
  [[ -n "$id" && $(docker inspect -f '{{ index .Config.Labels "com.docker.compose.project" }}' "$id") == "$COMPOSE_PROJECT_NAME" ]]
done
umask 077
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
base=http://localhost:18080
status(){ curl --noproxy '*' --max-time 15 --connect-timeout 5 -sS -D "$tmp/headers" -o "$tmp/body" -w '%{http_code}' "$@"; }
equal(){ [[ "$1" == "$2" ]] || { echo "Expected $2, got $1"; return 1; }; }
wait_app(){
  for i in {1..20}; do
    if [[ $(status "$base/") == 200 ]]; then return; fi
    sleep 1
  done
  return 1
}
token(){ sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$tmp/body" | head -1; }
cookie="$tmp/cookie"
equal "$(status -c "$cookie" "$base/admin/login.php")" 200
csrf=$(token)
equal "$(status -b "$cookie" -c "$cookie" --data-urlencode "csrf=$csrf" -d 'form=login&uname=testadmin&password=ci-strong-test-password-only' "$base/admin/login.php")" 302
equal "$(status -b "$cookie" "$base/admin/")" 200
csrf=$(token)
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=rotate_token' "$base/admin/api.php")" 200
key=$(sed -n 's/.*id="new-api-key">\([a-f0-9]\{64\}\)<.*/\1/p' "$tmp/body")
[[ ${#key} == 64 ]]
create(){ status -H "Authorization: Bearer $key" --data-urlencode "url=$1" -d "mode=custom&a=$2&response=json" "$base/api/create.php"; }
# Synthetic historical rows created directly, not through public creation.
docker compose exec -T app php -r '
require "/var/www/html/includes/config.php";require "/var/www/html/includes/functions.php";db_connect();
$owner=db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE uname=? AND email=? AND type=?",["testadmin","admin@example.invalid","a"])->fetchColumn();
if(!$owner || db_query("SELECT COUNT(*) FROM ".DB_PREFIX."urls WHERE BINARY code=?",["private-old-ci"])->fetchColumn()!=0) exit(1);
insert_url("https://192.168.1.1/private-fixture","private-old-ci","",$owner);
'
equal "$(create 'https://192.168.1.1/' private-new-ci)" 400
equal "$(create 'https://[::ffff:127.0.0.1]/' mapped-ci)" 400
equal "$(create 'https://[fd00::1]/' ipv6-private-ci)" 400
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" --data-urlencode 'url=https://10.0.0.1/' -d 'mode=custom&a=html-private-ci&response=html' "$base/api/create.php")" 400
equal "$(create 'https://8.8.8.8/' public-literal-ci)" 200
equal "$(status -I "$base/public-literal-ci")" 302
grep -qi '^Location: https://8.8.8.8/' "$tmp/headers"
for path in private-old-ci private-old-ci- 'password.php?alias=private-old-ci' 'includes/dynstats.php?alias=private-old-ci'; do
  equal "$(status "$base/$path")" 404
  ! grep -q 'private-fixture' "$tmp/body"
  ! grep -qi '^Location:' "$tmp/headers"
done
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=private-old-ci")" 404
PHURL_ALLOW_INTRANET_LITERALS=1 docker compose up -d --no-build --pull never --no-deps --force-recreate --wait app
wait_app
equal "$(create 'https://192.168.1.1/' private-new-ci)" 200
equal "$(create 'https://[fd00::1]/' ipv6-private-ci)" 200
equal "$(create 'https://224.0.0.1/' multicast-ci)" 400
equal "$(create 'https://[::]/' unspecified-ci)" 400
equal "$(status -I "$base/private-old-ci")" 302
grep -qi '^Location: https://192.168.1.1/private-fixture' "$tmp/headers"
equal "$(status -I "$base/ipv6-private-ci")" 302
grep -qi '^Location: https://\[fd00::1\]/' "$tmp/headers"
docker compose up -d --no-build --pull never --no-deps --force-recreate --wait app
wait_app
equal "$(status "$base/private-old-ci")" 404
equal "$(status "$base/private-new-ci")" 404
equal "$(status "$base/ipv6-private-ci")" 404
docker compose exec -T app php -r '
require "/var/www/html/includes/config.php"; require "/var/www/html/includes/functions.php";db_connect();
if(db_query("SELECT url FROM ".DB_PREFIX."urls WHERE code=?",["private-old-ci"])->fetchColumn()!=="https://192.168.1.1/private-fixture")exit(1);
'
echo 'Default private literals rejected, opted-in intranet links work, public links unchanged, stored links retained; no destination fetched.'

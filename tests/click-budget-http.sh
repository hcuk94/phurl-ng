#!/usr/bin/env bash
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${GITHUB_RUN_ID:-} =~ ^[0-9]+$ && ${GITHUB_RUN_ATTEMPT:-} =~ ^[0-9]+$ ]]
[[ ${COMPOSE_PROJECT_NAME:-} == phurl-php-${GITHUB_RUN_ID}-${GITHUB_RUN_ATTEMPT} && ${PHURL_BIND_PORT:-} == 18080 ]]
tmp=$(mktemp -d)
holder=''
cleanup(){ if [[ -n "$holder" ]]; then wait "$holder" || true; fi; rm -rf -- "$tmp"; }
trap cleanup EXIT
base=http://127.0.0.1:18080
fixture() {
    docker compose exec -T app php -r 'require "/var/www/html/includes/config.php";require "/var/www/html/includes/functions.php";db_connect(); '"$1"
}
fixture '
$owner=db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE uname=? AND email=? AND type=?",["testadmin","admin@example.invalid","a"])->fetchColumn();
if(!$owner || db_query("SELECT COUNT(*) FROM ".DB_PREFIX."urls WHERE BINARY code=? OR BINARY alias=?",["budget-ci","budget-ci"])->fetchColumn()!=0) exit(1);
insert_url("https://example.invalid/budget-ci","budget-ci","",$owner);'
wait_http(){
    for i in {1..20}; do
        if curl --noproxy "*" -fsS "$base/" >/dev/null; then return; fi
        sleep 1
    done
    return 1
}
count_clicks(){
    fixture 'echo (int)db_query("SELECT SUM(clicks) FROM ".DB_PREFIX."stats WHERE alias=?",["budget-ci"])->fetchColumn();'
}
visit(){
    curl --noproxy '*' --max-time 5 --connect-timeout 2 -sS -D "$1" -o /dev/null -w '%{http_code}' "$base/budget-ci"
}
# Two writes per second; separate clients, no follow, all redirects succeed.
PHURL_ANALYTICS_WRITES_PER_SECOND=2 docker compose up -d --no-deps --no-build --force-recreate --wait app
wait_http
start=$(date +%s)
pids=()
for n in {1..12}; do
    visit "$tmp/visit-$n.header" > "$tmp/visit-$n.status" &
    pids+=("$!")
done
for p in "${pids[@]}"; do wait "$p"; done
end=$(date +%s)
for n in {1..12}; do
    [[ $(cat "$tmp/visit-$n.status") == 302 ]]
    grep -qi '^Location: https://example.invalid/budget-ci' "$tmp/visit-$n.header"
done
count=$(count_clicks)
((count > 0 && count < 12 && count <= 2*(end-start+1)))
echo "All 12 requests redirected; $count increments across $((end-start+1)) second windows (limit 2/s)."
[[ $(curl --noproxy '*' -sS -I -o /dev/null -w '%{http_code}' "$base/budget-ci") == 302 ]]
[[ $(count_clicks) == "$count" ]]

# Restore the default budget and hold the specific aggregate row in a separate
# connection. A failed analytics write must not become a 503 or hang.
docker compose up -d --no-deps --no-build --force-recreate --wait app
wait_http
fixture '
global $pdo;
$pdo->beginTransaction();
db_query("SELECT clicks FROM ".DB_PREFIX."stats WHERE alias=? AND country=? FOR UPDATE",["budget-ci","Unknown"]);
echo "LOCK_READY\n"; fflush(STDOUT); sleep(4); $pdo->rollBack();
' > "$tmp/lock" &
holder=$!
for n in {1..100}; do
    grep -q LOCK_READY "$tmp/lock" && break
    kill -0 "$holder" 2>/dev/null || break
    sleep 0.02
done
grep -q LOCK_READY "$tmp/lock"
started=$(date +%s%N)
[[ $(visit "$tmp/locked.header") == 302 ]]
elapsed=$((($(date +%s%N)-started)/1000000))
grep -qi '^Location: https://example.invalid/budget-ci' "$tmp/locked.header"
(( elapsed < 2500 ))
wait "$holder"
holder=''
[[ $(count_clicks) == "$count" ]]
[[ $(visit "$tmp/unlocked.header") == 302 ]]
[[ $(count_clicks) == $((count+1)) ]]
echo "Row-lock contention dropped the analytics write in ${elapsed}ms; redirect remained available and the next count committed."

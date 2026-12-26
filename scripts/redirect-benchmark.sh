#!/usr/bin/env bash
# Optional benchmark on a freshly created, owned GitHub-hosted synthetic fixture.
set -euo pipefail
source "$(dirname -- "${BASH_SOURCE[0]}")/candidate-fixture.sh"
candidate_require_ci
[[ "${PHURL_BENCHMARK_FIXTURE:-}" == 1 && "${GITHUB_SHA:-}" =~ ^[0-9a-f]{40}$ ]]
: "${RUNNER_TEMP:?Isolated runner required}"
case "$(uname -m):$CANDIDATE_ARCH" in x86_64:amd64|aarch64:arm64) ;; *) exit 2;; esac
test "$(git rev-parse HEAD)" = "$GITHUB_SHA"
test ! -e secrets && test ! -L secrets && test ! -e .env && test ! -L .env
project="phurl-benchmark-$GITHUB_RUN_ID-$GITHUB_RUN_ATTEMPT-$CANDIDATE_ARCH"
candidate_project_is_empty "$project"
for kind in app web db; do
    if docker image inspect "$project-$kind:fixture" >/dev/null 2>&1; then
        echo "Refusing to overwrite a pre-existing fixture image" >&2
        exit 1
    fi
done
umask 077
export PHURL_CANDIDATE_OWNER="$(openssl rand -hex 16)"
alias_name="bench-$PHURL_CANDIDATE_OWNER"
code="${PHURL_CANDIDATE_OWNER:0:20}"
[[ "$alias_name" =~ ^bench-[0-9a-f]{32}$ ]]
scratch=$(mktemp -d "$RUNNER_TEMP/phurl-benchmark-stage.XXXXXXXX")
report="$RUNNER_TEMP/phurl-benchmark-report"
test ! -e "$report" && test ! -L "$report"
mkdir "$report"
override="$scratch/override.yml"
comp=(docker compose --env-file /dev/null -p "$project" -f compose.yml -f "$override")
created_secrets=0
started=0
cleanup() {
    local status=$?
    trap - EXIT
    set +e
    if ((started)); then
        if candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"; then
            "${comp[@]}" down -v --remove-orphans || status=1
        else
            status=1
        fi
    fi
    if ((created_secrets)); then candidate_cleanup_secrets || status=1; fi
    rm -f -- "$override" "$scratch/measurement.json" "$scratch/health-headers" || status=1
    rmdir -- "$scratch" || status=1
    exit "$status"
}
trap cleanup EXIT
cat > "$override" <<YAML
services:
  app:
    image: $project-app:fixture
    pull_policy: never
    labels:
      org.phurl.candidate.fixture: "$PHURL_CANDIDATE_OWNER"
  web:
    image: $project-web:fixture
    pull_policy: never
    labels:
      org.phurl.candidate.fixture: "$PHURL_CANDIDATE_OWNER"
  db:
    image: $project-db:fixture
    pull_policy: never
    labels:
      org.phurl.candidate.fixture: "$PHURL_CANDIDATE_OWNER"
volumes:
  db-data:
    labels:
      org.phurl.candidate.fixture: "$PHURL_CANDIDATE_OWNER"
networks:
  front:
    labels:
      org.phurl.candidate.fixture: "$PHURL_CANDIDATE_OWNER"
  back:
    labels:
      org.phurl.candidate.fixture: "$PHURL_CANDIDATE_OWNER"
YAML
export PHURL_ADMIN_USER=benchmarkadmin PHURL_ADMIN_EMAIL=benchmark@example.invalid
export PHURL_SITE_URL=https://benchmark-short.example.invalid PHURL_SITE_ALIASES=''
export PHURL_BIND_ADDRESS=127.0.0.1 PHURL_BIND_PORT=18280 PHURL_RELEASE_CHECK=0
export PHURL_ALLOW_MAILTO=0 PHURL_REPUTATION_DENY_HOSTS='' PHURL_COUNTRY_SOURCE='' PHURL_COUNTRY_DB='' PHURL_COUNTRY_TRUSTED_PEERS=''
export PHURL_ANALYTICS_WRITES_PER_SECOND=100
mkdir -m 700 secrets
created_secrets=1
openssl rand -hex 32 > secrets/database_password
openssl rand -hex 32 > secrets/database_root_password
chmod 444 secrets/database_password secrets/database_root_password
candidate_project_is_empty "$project"
"${comp[@]}" build
candidate_project_is_empty "$project"
started=1
"${comp[@]}" up -d --no-build --pull never --wait --wait-timeout 180
candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"
for kind in app web db; do
    container=$("${comp[@]}" ps -q "$kind")
    test -n "$container"
    test "$(docker inspect -f '{{.Image}}' "$container")" = "$(docker image inspect -f '{{.Id}}' "$project-$kind:fixture")"
    test "$(docker image inspect -f '{{.Os}}/{{.Architecture}}' "$project-$kind:fixture")" = "linux/$CANDIDATE_ARCH"
    if [[ "$kind" != web ]]; then test -z "$(docker port "$container")"; fi
done
test "$(docker port "$("${comp[@]}" ps -q web)" 8080/tcp)" = 127.0.0.1:18280
test "$(docker network inspect -f '{{.Internal}}' "${project}_back")" = true
"${comp[@]}" exec -T app php /opt/phurl/migrate.php --check
openssl rand -hex 24 | "${comp[@]}" exec -T app php /opt/phurl/create-admin.php
"${comp[@]}" exec -T app php -r '
  require "/var/www/html/includes/config.php";require "/var/www/html/includes/functions.php";
  db_connect();
  $owner=db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE uname=? AND email=?",["benchmarkadmin","benchmark@example.invalid"])->fetchColumn();
  if (!$owner) exit(1);
  insert_url("https://benchmark-target.example.invalid/synthetic",$argv[1],$argv[2],$owner);
' -- "$code" "$alias_name"
snapshot_clicks() {
    "${comp[@]}" exec -T app php -r '
      require "/var/www/html/includes/config.php";require "/var/www/html/includes/functions.php";
      db_connect();echo phurl_click_summary($argv[1])["clicks"],PHP_EOL;
    ' -- "$code"
}
test "$(snapshot_clicks)" = 0
# Verify fixture redirect with HEAD before any measurements. No follows,
# no proxy, no external target; a HEAD must not increment the click count.
code_http=$(curl --noproxy '*' --connect-timeout 2 --max-time 3 -sSI -o "$scratch/health-headers" -w '%{http_code}' "http://127.0.0.1:18280/$alias_name")
test "$code_http" = 302
tr -d '\r' < "$scratch/health-headers" | grep -Fxi 'Location: https://benchmark-target.example.invalid/synthetic'
test "$(snapshot_clicks)" = 0
candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"
test "$(docker port "$("${comp[@]}" ps -q web)" 8080/tcp)" = 127.0.0.1:18280
measurement_status=0
php scripts/redirect-benchmark.php "$alias_name" > "$scratch/measurement.json" || measurement_status=$?
clicks=$(snapshot_clicks)
[[ "$clicks" =~ ^[0-9]+$ ]]
# Analytics are best effort. Report the observed count instead of expecting
# equality under the existing bounded write budget.
test "$clicks" -le 210
jq --arg revision "$GITHUB_SHA" --arg version "$(cat VERSION)" \
    --arg run "$GITHUB_RUN_ID" --arg attempt "$GITHUB_RUN_ATTEMPT" \
    --arg recorded_utc "$(date -u +%FT%TZ)" --arg arch "$CANDIDATE_ARCH" \
    --arg kernel "$(uname -r)" --arg cpu_model "$(awk -F ': ' '/^model name[[:space:]]*:/ {print $2; exit}' /proc/cpuinfo)" \
    --argjson logical_cpus "$(nproc)" --argjson memory_kib "$(awk '/^MemTotal:/ {print $2; exit}' /proc/meminfo)" \
    --arg benchmark_php "$(php -r 'echo PHP_VERSION, " / libcurl ", curl_version()["version"];')" \
    --arg docker "$(docker version --format '{{.Server.Version}}')" \
    --arg php "$("${comp[@]}" exec -T app php -r 'echo PHP_VERSION;')" \
    --arg nginx "$("${comp[@]}" exec -T web nginx -v 2>&1)" \
    --arg mariadb "$("${comp[@]}" exec -T db mariadb --version)" \
    --arg app "$(docker image inspect -f '{{.Id}}' "$project-app:fixture")" \
    --arg web "$(docker image inspect -f '{{.Id}}' "$project-web:fixture")" \
    --arg db "$(docker image inspect -f '{{.Id}}' "$project-db:fixture")" \
    --argjson count "$clicks" \
    '. + {context:{revision:$revision,version:$version,workflow_run:$run,attempt:$attempt,recorded_utc:$recorded_utc,architecture:$arch,kernel:$kernel,cpu_model:$cpu_model,logical_cpus:$logical_cpus,memory_kib:$memory_kib,docker:$docker,benchmark_php:$benchmark_php,php:$php,nginx:$nginx,mariadb_client:$mariadb,image_ids:{app:$app,web:$web,db:$db},transport:"loopback HTTP; PHP cURL batches; new connection per GET; latency to headers",analytics_write_budget_per_second:100,country_lookup:false,external_release_check:false},observed_click_count:$count,click_count_note:"Includes warmup; analytics are best effort."}' \
    "$scratch/measurement.json" > "$report/redirect-benchmark.json"
cat "$report/redirect-benchmark.json"
exit "$measurement_status"

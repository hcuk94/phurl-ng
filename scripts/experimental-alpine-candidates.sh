#!/usr/bin/env bash
set -euo pipefail
source "$(dirname -- "${BASH_SOURCE[0]}")/candidate-fixture.sh"
candidate_require_ci
: "${RUNNER_TEMP:?Isolated runner required}" "${GITHUB_SHA:?Source revision required}" "${CANDIDATE_ARCH:?Architecture required}"
case "$(uname -m):$CANDIDATE_ARCH" in x86_64:amd64|aarch64:arm64) ;; *) exit 2 ;; esac
test "$(git rev-parse HEAD)" = "$GITHUB_SHA"
report="$RUNNER_TEMP/phurl-alpine-report"
mkdir -p "$report"
app=phurl-experimental-fpm:local
web=phurl-experimental-nginx:local
db=phurl-experimental-db:local
baseline=phurl-experimental-baseline:local
image_id(){ docker image inspect -f '{{.Id}}' "$1"; }
tag_for(){ case "$1" in app) echo "$app";; web) echo "$web";; db) echo "$db";; baseline) echo "$baseline";; *) exit 2;; esac; }
match_image(){ test "$(image_id "$(tag_for "$1")")" = "$(cat "$report/$1.image-id")"; }
case "${1:-}" in
 build)
  chmod -R go-rwx .
  test ! -e secrets
  php_base=$(sed -n 's/^ARG PHP_BASE=//p' docker/experimental-alpine/Dockerfile.fpm)
  alpine_base=$(sed -n 's/^ARG ALPINE_BASE=//p' docker/experimental-alpine/Dockerfile.nginx)
  [[ "$php_base" =~ ^php:[a-zA-Z0-9.-]+@sha256:[a-f0-9]{64}$ && "$alpine_base" =~ ^alpine:[0-9.]+@sha256:[a-f0-9]{64}$ ]]
  printf 'revision=%s\nplatform=linux/%s\nphp_base=%s\nalpine_base=%s\n' "$GITHUB_SHA" "$CANDIDATE_ARCH" "$php_base" "$alpine_base" > "$report/source.txt"
  printf 'Component\tArchitecture\tImage ID\tLocal bytes\tCompressed archive bytes\n' > "$report/sizes.tsv"
  common=(--pull --no-cache --load --platform "linux/$CANDIDATE_ARCH" --provenance=false --sbom=false --label "org.opencontainers.image.revision=$GITHUB_SHA")
  docker buildx build "${common[@]}" --file docker/experimental-alpine/Dockerfile.fpm --build-arg "PHP_BASE=$php_base" --tag "$app" .
  docker buildx build "${common[@]}" --file docker/experimental-alpine/Dockerfile.nginx --build-arg "ALPINE_BASE=$alpine_base" --tag "$web" .
  docker buildx build "${common[@]}" --file Dockerfile.apache-comparison --tag "$baseline" .
  docker buildx build "${common[@]}" --file Dockerfile.db --tag "$db" .
  for kind in app web baseline db; do
    tag=$(tag_for "$kind")
    test "$(docker image inspect -f '{{.Os}}/{{.Architecture}}' "$tag")" = "linux/$CANDIDATE_ARCH"
    id=$(image_id "$tag")
    printf '%s\n' "$id" > "$report/$kind.image-id"
    size=$(docker image inspect -f '{{.Size}}' "$tag")
    archive=$(docker image save "$tag" | gzip -n -6 | wc -c)
    printf '%s\t%s\t%s\t%s\t%s\n' "$kind" "$CANDIDATE_ARCH" "$id" "$size" "$archive" >> "$report/sizes.tsv"
    case "$kind" in app|web) pm=(apk --no-network info -v);; *) pm=(dpkg-query -W -f='${binary:Package}\t${Version}\n');; esac
    docker run --rm --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true --entrypoint "${pm[0]}" "$tag" "${pm[@]:1}" > "$report/$kind.packages.txt"
    test -s "$report/$kind.packages.txt"
  done
  docker run --rm --network none --read-only --cap-drop ALL --entrypoint php "$app" -r 'if (!extension_loaded("pdo_mysql") || !extension_loaded("curl") || !extension_loaded("openssl")) exit(1); echo PHP_VERSION, " libxml ", LIBXML_DOTTED_VERSION, PHP_EOL;' > "$report/runtime.txt"
  bash tests/container-notices.sh "$app" "$web" "$db" "$baseline"
  cat "$report/sizes.tsv" "$report/runtime.txt"
  ;;
 scan)
  tmp=$(mktemp -d "$RUNNER_TEMP/phurl-alpine-trivy.XXXXXXXX")
  trap 'rm -rf "$tmp"' EXIT
  test "$(trivy --version | head -n1)" = 'Version: 0.70.0'
  touch "$tmp/empty.ignore"
  printf '{}\n' > "$tmp/empty.yaml"
  trivy --config "$tmp/empty.yaml" --cache-dir "$tmp" image --download-db-only
  trivy --config "$tmp/empty.yaml" --cache-dir "$tmp" --version > "$report/trivy-version.txt"
  for kind in app web baseline db; do
    tag=$(tag_for "$kind")
    match_image "$kind"
    trivy --config "$tmp/empty.yaml" --cache-dir "$tmp" image --skip-db-update --image-src docker --scanners vuln --pkg-types os,library --severity HIGH,CRITICAL \
      --ignorefile "$tmp/empty.ignore" --ignore-unfixed=false --list-all-pkgs --format json --exit-code 0 --output "$report/$kind.trivy.json" "$tag"
    jq -e --arg tag "$tag" --arg id "$(cat "$report/$kind.image-id")" --arg arch "$CANDIDATE_ARCH" '
      .SchemaVersion == 2 and .ArtifactType == "container_image" and .ArtifactName == $tag and
      .Metadata.ImageID == $id and .Metadata.ImageConfig.os == "linux" and .Metadata.ImageConfig.architecture == $arch and
      any(.Results[]; .Class == "os-pkgs" and (.Packages | type == "array" and length > 0)) and
      all(.Results[] | .Vulnerabilities[]?; (.Severity == "HIGH" or .Severity == "CRITICAL") and
        (.VulnerabilityID | type == "string" and length > 0) and (.PkgName | type == "string" and length > 0))
    ' "$report/$kind.trivy.json" > /dev/null
    jq --arg kind "$kind" '[.Results[] | .Vulnerabilities[]?] | {kind: $kind, high: (map(select(.Severity=="HIGH")) | length), critical: (map(select(.Severity=="CRITICAL")) | length), fixable: (map(select((.FixedVersion // "") != "")) | length), critical_ids: (map(select(.Severity=="CRITICAL")|.VulnerabilityID)|unique)}' "$report/$kind.trivy.json" > "$report/$kind.findings.json"
    trivy --config "$tmp/empty.yaml" --cache-dir "$tmp" convert --format cyclonedx --output "$report/$kind.sbom.cdx.json" "$report/$kind.trivy.json"
    cat "$report/$kind.findings.json"
  done
  {
    echo '### Supported runtime footprint and Apache comparison (not release approval)'
    echo '| Component | Architecture | Image ID | Local bytes | Archive bytes |'
    echo '|---|---|---|---:|---:|'
    tail -n+2 "$report/sizes.tsv" | awk -F '\t' '{print "| "$1" | "$2" | "$3" | "$4" | "$5" |"}'
    echo
    echo '| Component | HIGH | CRITICAL | Fix reported |'
    echo '|---|---:|---:|---:|'
    for kind in app web baseline db; do jq -r '"| \(.kind) | \(.high) | \(.critical) | \(.fixable) |"' "$report/$kind.findings.json"; done
  } >> "$GITHUB_STEP_SUMMARY"
  ;;
 smoke)
  for kind in app web db; do match_image "$kind"; done
  project=$(candidate_project_name)
  candidate_project_is_empty "$project"
  test ! -e secrets && test ! -L secrets
  umask 077
  PHURL_CANDIDATE_OWNER=$(openssl rand -hex 16)
  export PHURL_CANDIDATE_OWNER
  [[ $PHURL_CANDIDATE_OWNER =~ ^[a-f0-9]{32}$ ]]
  override=$(mktemp "$RUNNER_TEMP/phurl-alpine-compose.XXXXXXXX")
  created_secrets=0
  started=0
  transition_override=''
  baseline_comp=()
  comp=(docker compose --project-name "$project" -f compose.yml -f "$override")
  cleanup() {
    local status=$?
    trap - EXIT
    set +e
    if ((started)); then
      if candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"; then
        "${comp[@]}" down -v --remove-orphans || status=1
        if ((${#baseline_comp[@]})); then
          if candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"; then
            "${baseline_comp[@]}" down -v --remove-orphans || status=1
          else status=1; fi
        fi
      else
        status=1
      fi
    fi
    rm -f -- "$override" || status=1
    if [[ -n "$transition_override" ]]; then rm -f -- "$transition_override" || status=1; fi
    if ((created_secrets)); then candidate_cleanup_secrets || status=1; fi
    exit "$status"
  }
  trap cleanup EXIT
  mkdir -m 700 secrets
  created_secrets=1
  cat > "$override" <<'YAML'
services:
  app:
    image: phurl-experimental-fpm:local
    pull_policy: never
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
  web:
    image: phurl-experimental-nginx:local
    pull_policy: never
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
  db:
    image: phurl-experimental-db:local
    pull_policy: never
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
volumes:
  db-data:
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
networks:
  front:
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
  back:
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
YAML
  export PHURL_ADMIN_USER=testadmin PHURL_ADMIN_EMAIL=admin@example.invalid
  export PHURL_SITE_URL=https://short.example PHURL_BIND_ADDRESS=127.0.0.1 PHURL_BIND_PORT=18080
  openssl rand -hex 32 > secrets/database_password
  openssl rand -hex 32 > secrets/database_root_password
  chmod 444 secrets/database_password secrets/database_root_password
  candidate_project_is_empty "$project"
  started=1
  "${comp[@]}" up -d --no-build --pull never --wait --wait-timeout 180
  for kind in app web db; do
    id=$("${comp[@]}" ps -q "$kind")
    test "$(docker inspect -f '{{.Image}}' "$id")" = "$(cat "$report/$kind.image-id")"
    if [[ $kind == app || $kind == web ]]; then
      test "$("${comp[@]}" exec -T "$kind" id -u)" != 0
      test "$(docker inspect -f '{{.HostConfig.ReadonlyRootfs}}' "$id")" = true
      docker inspect -f '{{json .HostConfig.CapDrop}}' "$id" | jq -e 'index("ALL") != null'
      docker inspect -f '{{json .HostConfig.SecurityOpt}}' "$id" | jq -e 'index("no-new-privileges:true") != null'
      "${comp[@]}" exec -T "$kind" sh -ec 'test ! -w /var/www/html; test -w /tmp'
    fi
    if [[ $kind == web ]]; then
      docker inspect -f '{{json .HostConfig.PortBindings}}' "$id" | jq -e '."8080/tcp" == [{"HostIp":"127.0.0.1","HostPort":"18080"}]'
    else test -z "$(docker port "$id")"; fi
  done
  "${comp[@]}" exec -T web sh -ec 'test -z "$(find /var/www/html -name "*.php")"; test ! -e /run/secrets/database_password; test ! -e /opt/phurl'
  "${comp[@]}" exec -T app sh -ec 'test -r /run/secrets/database_password; test ! -w /opt/phurl; test ! -e /run/secrets/database_root_password'
  "${comp[@]}" exec -T app php /opt/phurl/migrate.php --check
  printf '%s\n' ci-strong-test-password-only | "${comp[@]}" exec -T app php /opt/phurl/create-admin.php
  export BASE_URL=http://127.0.0.1:18080
  # Both runtimes must preserve the relative 308 and original query; the
  # internal nginx must never manufacture a backend hostname or port.
  headers=$(curl --noproxy '*' -sS -D - -o /dev/null -H 'Host: short.example' -H 'X-Forwarded-Proto: https' "$BASE_URL/admin?list=all&x=1")
  grep -qiE '^HTTP/[^ ]+ 308' <<< "$headers"
  grep -qiE '^Location: /admin/\?list=all&x=1' <<< "$headers"
  "${comp[@]}" exec -T -e PHURL_TEST_RELEASE_CACHE=1 app php < tests/release-cache-fixture.php
  PHURL_TEST_RELEASE_CACHE=1 bash tests/http.sh
  "${comp[@]}" exec -T -e PHURL_TEST_RELEASE_CACHE=1 app php < tests/release-cache-fixture.php
  "${comp[@]}" exec -T app php /opt/phurl/check-releases.php | grep -F 'Unable to check GitHub'
  bash tests/admin-links.sh
  bash tests/moderation.sh
  bash tests/reports.sh
  "${comp[@]}" exec -T app php < tests/report-counter-check.php
  "${comp[@]}" exec -T app php < tests/report-retention.php
  "${comp[@]}" exec -T app php < tests/admin-users-fixture.php
  bash tests/admin-users.sh
  PHURL_CONCURRENCY_TEST=1 bash tests/concurrency.sh
  for path in /phurl3db.sql /includes/config.php /includes/functions.php /includes/UrlPolicy.php /includes/country-attribution.php /includes/DestinationReputation.php /includes/stats-geography.php /includes/data/world-countries.json /includes/theme-asset.php /admin/unknown.php /api/unknown.php /go.php /VERSION /.git/config /opt/phurl/create-admin.php /opt/phurl/migrate.php /does-not-exist /includes/../includes/config.php /%2e%2e/includes/config.php '/includes//config.php' /admin/login.php/extra /api/create.php%2f; do
    actual=$(curl --path-as-is -s -o /dev/null -w '%{http_code}' "$BASE_URL$path")
    # nginx rejects traversal above the root in its parser with 400 before evaluating locations.
    expected=404
    [[ "$path" != '/%2e%2e/includes/config.php' ]] || expected=400
    if [[ "$actual" != "$expected" ]]; then echo "Private/invalid route unexpectedly returned $actual (expected $expected): $path"; exit 1; fi
  done
  # Real browser on x86_64, where hosted Chrome is available.
  if [[ $CANDIDATE_ARCH == amd64 ]]; then
    "${comp[@]}" exec -T app php -r 'require "/var/www/html/includes/config.php"; require "/var/www/html/includes/functions.php"; db_connect(); db_query("UPDATE ".DB_PREFIX."options SET value=? WHERE `option`=?", ["https://localhost:18443","site_url"]);'
    PHURL_BROWSER_FIXTURE_CONTAINER="$("${comp[@]}" ps -q app)" node tests/browser.mjs
  fi
  # Test local policy with the actual FPM/Nginx transport, not the Apache
  # fixture. Only the known synthetic owner and verified owned project may
  # be used; recreate the app with its exact image, never the web or DB.
  candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"
  "${comp[@]}" exec -T app php -r '
    require "/var/www/html/includes/config.php";require "/var/www/html/includes/functions.php";db_connect();
    $owner=db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE uname=? AND email=?",["testadmin","admin@example.invalid"])->fetchColumn();
    if(!$owner)exit(1);
    insert_url("https://blocked.example.invalid/fixture","alpine-reputation","",$owner);
    insert_url("https://allowed.example.invalid/fixture","alpine-allowed","",$owner);
  '
  test "$(curl --noproxy '*' -s -o /dev/null -w '%{http_code}' -I "$BASE_URL/alpine-reputation")" = 302
  web_before=$("${comp[@]}" ps -q web)
  db_before=$("${comp[@]}" ps -q db)
  PHURL_REPUTATION_DENY_HOSTS=blocked.example.invalid "${comp[@]}" up -d --no-build --pull never --no-deps --force-recreate --wait app
  test "$(docker inspect -f '{{.Image}}' "$("${comp[@]}" ps -q app)")" = "$(cat "$report/app.image-id")"
  test "$("${comp[@]}" ps -q web)" = "$web_before"
  test "$("${comp[@]}" ps -q db)" = "$db_before"
  # DNS re-resolution is bounded by nginx's 10s cache. Retry only a
  # temporary upstream 502 while the exact app is starting.
  actual=''
  for i in {1..15}; do
    actual=$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' "$BASE_URL/alpine-reputation")
    [[ "$actual" == 502 ]] || break
    sleep 1
  done
  test "$actual" = 404
  test "$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -I "$BASE_URL/alpine-allowed")" = 302
  test "$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' "$BASE_URL/alpine-reputation-")" = 404
  "${comp[@]}" exec -T app php -r '
    require "/var/www/html/includes/config.php";require "/var/www/html/includes/functions.php";
    if(phurl_click_summary("alpine-reputation")["clicks"]!==0)exit(1);
  '
  echo 'Exact FPM local reputation policy blocks without counting; web and DB untouched.'
  # Rehearse a controlled same-volume switch in both directions. The
  # project is a disposable CI fixture and the current app, web and DB
  # have already passed exact-image, ownership, network and behavior checks.
  # Never remove the DB volume during either transition.
  candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"
  transition_override=$(mktemp "$RUNNER_TEMP/phurl-baseline-compose.XXXXXXXX")
  cat > "$transition_override" <<'YAML'
services:
  app:
    image: phurl-experimental-baseline:local
    pull_policy: never
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
  db:
    image: phurl-experimental-db:local
    pull_policy: never
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
volumes:
  db-data:
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
networks:
  default:
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
YAML
  baseline_comp=(docker compose --project-name "$project" -f compose.apache-comparison.yml -f "$transition_override")
  export PHURL_REPUTATION_DENY_HOSTS=blocked.example.invalid
  volume_name() {
    docker inspect -f '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$1"
  }
  data_digest() {
    # Credentials remain inside the owned disposable DB and logical dump
    # bytes are piped directly into a digest (never printed or retained).
    "$@" exec -T db sh -eu -c '
      umask 077
      cfg=$(mktemp)
      trap "rm -f \"$cfg\"" EXIT
      printf "[client]\nuser=phurl\npassword=%s\n" "$(cat /run/secrets/database_password)" > "$cfg"
      mariadb-dump --defaults-extra-file="$cfg" --single-transaction --skip-lock-tables --skip-comments --order-by-primary phurl3
    ' | sha256sum | cut -d' ' -f1
  }
  verify_retained_behavior() {
    test "$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -I "$BASE_URL/alpine-allowed")" = 302
    test "$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -I "$BASE_URL/alpine-reputation")" = 404
    test "$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' "$BASE_URL/alpine-reputation-")" = 404
    headers=$(curl --noproxy '*' -sS -I "$BASE_URL/native-atomic")
    grep -qi '^Location: /password.php?alias=' <<< "$headers"
    test "$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' "$BASE_URL/native-atomic-")" = 404
    local stats_html
    stats_html=$(curl --noproxy '*' -fsS "$BASE_URL/alpine-allowed-")
    # The same default-off presentation must survive both runtime transitions.
    grep -q 'id="stats-total"' <<< "$stats_html"
    if grep -q 'id="stats-geography"' <<< "$stats_html"; then
      echo 'Unexpected empty geographic dashboard after runtime transition.' >&2
      return 1
    fi
  }
  exact_volume=$(volume_name "$("${comp[@]}" ps -q db)")
  test -n "$exact_volume"
  # Stop writers gracefully before comparing the complete logical state.
  "${comp[@]}" stop -t 30 web app
  before_rollback=$(data_digest "${comp[@]}")
  "${comp[@]}" stop -t 30 db
  candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"
  "${comp[@]}" rm -f web app db
  test "$(docker volume inspect -f '{{index .Labels "org.phurl.candidate.fixture"}}' "$exact_volume")" = "$PHURL_CANDIDATE_OWNER"
  "${baseline_comp[@]}" up -d --no-build --pull never --wait --wait-timeout 180
  test "$(docker inspect -f '{{.Image}}' "$("${baseline_comp[@]}" ps -q app)")" = "$(cat "$report/baseline.image-id")"
  test "$(docker inspect -f '{{.Image}}' "$("${baseline_comp[@]}" ps -q db)")" = "$(cat "$report/db.image-id")"
  test "$(volume_name "$("${baseline_comp[@]}" ps -q db)")" = "$exact_volume"
  test -z "$(docker ps -aq --filter "label=com.docker.compose.project=$project" --filter 'label=com.docker.compose.service=web')"
  test -z "$(docker port "$("${baseline_comp[@]}" ps -q db)")"
  test "$(data_digest "${baseline_comp[@]}")" = "$before_rollback"
  "${baseline_comp[@]}" exec -T app php /opt/phurl/migrate.php --check
  verify_retained_behavior
  echo 'Rollback rehearsal: exact Apache and DB image, same volume, complete DB digest and retained protections.'
  "${baseline_comp[@]}" stop -t 30 app
  before_forward=$(data_digest "${baseline_comp[@]}")
  "${baseline_comp[@]}" stop -t 30 db
  candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"
  "${baseline_comp[@]}" rm -f app db
  test "$(docker volume inspect -f '{{index .Labels "org.phurl.candidate.fixture"}}' "$exact_volume")" = "$PHURL_CANDIDATE_OWNER"
  "${comp[@]}" up -d --no-build --pull never --wait --wait-timeout 180
  for kind in app web db; do
    test "$(docker inspect -f '{{.Image}}' "$("${comp[@]}" ps -q "$kind")")" = "$(cat "$report/$kind.image-id")"
  done
  test "$(volume_name "$("${comp[@]}" ps -q db)")" = "$exact_volume"
  test -z "$(docker port "$("${comp[@]}" ps -q app)")"
  test -z "$(docker port "$("${comp[@]}" ps -q db)")"
  test "$(docker port "$("${comp[@]}" ps -q web)" 8080/tcp)" = 127.0.0.1:18080
  test "$(docker network inspect -f '{{.Internal}}' "${project}_back")" = true
  docker inspect -f '{{json .NetworkSettings.Networks}}' "$("${comp[@]}" ps -q web)" | jq -e --arg name "${project}_front" 'keys == [$name]'
  docker inspect -f '{{json .NetworkSettings.Networks}}' "$("${comp[@]}" ps -q db)" | jq -e --arg name "${project}_back" 'keys == [$name]'
  test "$(data_digest "${comp[@]}")" = "$before_forward"
  "${comp[@]}" exec -T app php /opt/phurl/migrate.php --check
  verify_retained_behavior
  echo 'Forward rehearsal: exact FPM/web/DB, same volume, isolated back network, complete DB digest and retained protections.'
  printf 'Native FPM/nginx HTTP, quota/concurrency, local reputation, route isolation, attribution, schema readiness, moderation and report lifecycle/retention, permissions, image identity and same-volume transition/reversal checks passed.\n' > "$report/smoke.txt"
  ;;
 gate)
  # Distinct scopes; independently report every candidate even if one blocks.
  # The Debian Apache baseline is comparison evidence only in this workflow.
  result=0
  for kind in app web db; do
    tag=$(tag_for "$kind")
    if ! match_image "$kind" || [[ "$(docker image inspect -f '{{.Os}}/{{.Architecture}}' "$tag")" != "linux/$CANDIDATE_ARCH" ]]; then
      echo "Candidate image changed or missing: $kind" >&2
      result=1
      continue
    fi
    if ! node scripts/security-gate.mjs trivy "$kind" "$report/$kind.trivy.json" .github/security-exceptions.json "$tag" "$(cat "$report/$kind.image-id")" "$CANDIDATE_ARCH"; then
      result=1
    fi
  done
  exit "$result"
  ;;
 *) exit 2;;
esac

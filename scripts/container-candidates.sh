#!/usr/bin/env bash
# Runs exclusively on a disposable CI runner. Reports never include runtime secrets.
set -euo pipefail
source "$(dirname -- "${BASH_SOURCE[0]}")/candidate-fixture.sh"
candidate_require_ci
: "${RUNNER_TEMP:?Run on an isolated CI runner}"
: "${GITHUB_SHA:?Missing source revision}"
: "${CANDIDATE_ARCH:?Specify amd64 or arm64}"
case "$CANDIDATE_ARCH" in amd64|arm64) ;; *) exit 2 ;; esac
report="$RUNNER_TEMP/phurl-candidate-report"
mkdir -p "$report"
app=phurl-candidate-app:local
db=phurl-candidate-db:local
image_id() { docker image inspect -f '{{.Id}}' "$1"; }
image_matches() { test "$(image_id "$1")" = "$(cat "$report/$2.image-id")"; }

case "${1:-}" in
  build)
    # The runner must be native; don't silently fall back to emulated test runs.
    case "$(uname -m):$CANDIDATE_ARCH" in x86_64:amd64|aarch64:arm64) ;; *) echo "Unexpected runner architecture"; exit 1 ;; esac
    test "$(git rev-parse HEAD)" = "$GITHUB_SHA"
    version=$(tr -d '\n\r' < VERSION)
    source_epoch=$(git show -s --format=%ct HEAD)
    printf 'revision=%s\nversion=%s\nplatform=linux/%s\nsource_epoch=%s\n' \
      "$GITHUB_SHA" "$version" "$CANDIDATE_ARCH" "$source_epoch" > "$report/source.txt"
    docker version > "$report/docker-version.txt"
    docker buildx version > "$report/buildx-version.txt"
    printf 'Image\tArchitecture\tImage ID\tLocal image bytes\tCompressed Docker archive bytes\n' > "$report/sizes.tsv"
    # Preserve the same checkout/file permissions used by the existing Compose smoke tests.
    chmod -R go-rwx .
    for kind in app db; do
      if [[ $kind == app ]]; then tag=$app; file=Dockerfile.apache-comparison; else tag=$db; file=Dockerfile.db; fi
      docker buildx build --pull --no-cache --load --platform "linux/$CANDIDATE_ARCH" \
        --provenance=false --sbom=false --build-arg "SOURCE_DATE_EPOCH=$source_epoch" \
        --label "org.opencontainers.image.revision=$GITHUB_SHA" \
        --label "org.opencontainers.image.version=$version" \
        --tag "$tag" --file "$file" .
      test "$(docker image inspect -f '{{.Os}}/{{.Architecture}}' "$tag")" = "linux/$CANDIDATE_ARCH"
      id=$(image_id "$tag")
      printf '%s\n' "$id" > "$report/$kind.image-id"
      local_bytes=$(docker image inspect -f '{{.Size}}' "$tag")
      # A consistent transport measurement, not a claim about registry-layer transfer sizes.
      compressed_bytes=$(docker image save "$tag" | gzip -n -6 | wc -c)
      printf '%s\t%s\t%s\t%s\t%s\n' "$kind" "$CANDIDATE_ARCH" "$id" "$local_bytes" "$compressed_bytes" >> "$report/sizes.tsv"
      docker run --rm --network none --read-only --cap-drop ALL --security-opt no-new-privileges:true \
        --entrypoint dpkg-query "$tag" -W -f='${binary:Package}\t${Version}\n' > "$report/$kind.packages.tsv"
      test -s "$report/$kind.packages.tsv"
    done
    # Verify the merged historical notice in both exact candidate images.
    bash tests/container-notices.sh "$app" "$db"
    cat "$report/sizes.tsv"
    {
      echo '### Candidate image sizes (bytes)'
      echo '| Image | Architecture | Image ID | Local image bytes | Compressed Docker archive bytes |'
      echo '|---|---|---|---:|---:|'
      tail -n +2 "$report/sizes.tsv" | awk -F '\t' '{print "| "$1" | "$2" | "$3" | "$4" | "$5" |"}'
    } >> "$GITHUB_STEP_SUMMARY"
    ;;
  scan)
    # Scan both loaded local images with the same downloaded vulnerability database.
    # No broad ignore policy and no approval of findings; #44 supplies the enforcement gate.
    scan_tmp=$(mktemp -d "$RUNNER_TEMP/phurl-trivy-cache.XXXXXXXX")
    trap 'rm -rf "$scan_tmp"' EXIT
    touch "$scan_tmp/empty.ignore"
    printf '{}\n' > "$scan_tmp/empty.yaml"
    trivy --config "$scan_tmp/empty.yaml" --cache-dir "$scan_tmp" image --download-db-only
    trivy --config "$scan_tmp/empty.yaml" --cache-dir "$scan_tmp" --version > "$report/trivy-version.txt"
    for kind in app db; do
      if [[ $kind == app ]]; then tag=$app; else tag=$db; fi
      image_matches "$tag" "$kind"
      trivy --config "$scan_tmp/empty.yaml" --cache-dir "$scan_tmp" image \
        --skip-db-update --image-src docker --scanners vuln --severity HIGH,CRITICAL \
        --ignorefile "$scan_tmp/empty.ignore" --ignore-unfixed=false --list-all-pkgs \
        --format json --exit-code 0 --output "$report/$kind.trivy.json" "$tag"
      node scripts/candidate-report.mjs "$report/$kind.trivy.json" "$tag" "$(cat "$report/$kind.image-id")" "$CANDIDATE_ARCH" \
        > "$report/$kind.findings.json"
      # Convert the complete package inventory in the exact scan to CycloneDX.
      trivy --config "$scan_tmp/empty.yaml" --cache-dir "$scan_tmp" convert \
        --format cyclonedx --output "$report/$kind.sbom.cdx.json" "$report/$kind.trivy.json"
      test -s "$report/$kind.sbom.cdx.json"
      cat "$report/$kind.findings.json"
    done
    {
      echo '### Vulnerability inventory (report-only; **not release approval**)'
      echo '| Image | HIGH | CRITICAL | Fix reported |'
      echo '|---|---:|---:|---:|'
      for kind in app db; do
        jq -r --arg kind "$kind" '"| \($kind) | \(.high) | \(.critical) | \(.fixable) |"' "$report/$kind.findings.json"
      done
    } >> "$GITHUB_STEP_SUMMARY"
    ;;
  smoke)
    image_matches "$app" app
    image_matches "$db" db
    # Use a run/attempt/platform-specific project. Never adopt existing resources.
    project=$(candidate_project_name)
    candidate_project_is_empty "$project"
    test ! -e secrets && test ! -L secrets
    umask 077
    PHURL_CANDIDATE_OWNER=$(openssl rand -hex 16)
    export PHURL_CANDIDATE_OWNER
    [[ $PHURL_CANDIDATE_OWNER =~ ^[a-f0-9]{32}$ ]]
    override=$(mktemp "$RUNNER_TEMP/phurl-candidate-compose.XXXXXXXX")
    created_secrets=0
    started=0
    comp=(docker compose --project-name "$project" -f compose.apache-comparison.yml -f "$override")
    cleanup() {
        local status=$?
        trap - EXIT
        set +e
        # Down is permitted only after a clean preflight and an attempted up.
        # Explicit ownership labels protect against unexpected later collisions.
        if ((started)); then
            if candidate_project_is_owned "$project" "$PHURL_CANDIDATE_OWNER"; then
                "${comp[@]}" down -v || status=1
            else
                status=1
            fi
        fi
        rm -f -- "$override" || status=1
        if ((created_secrets)); then candidate_cleanup_secrets || status=1; fi
        exit "$status"
    }
    trap cleanup EXIT
    mkdir -m 700 secrets
    created_secrets=1
    cat > "$override" <<'YAML'
services:
  app:
    image: phurl-candidate-app:local
    pull_policy: never
    labels:
      org.phurl.candidate.fixture: "${PHURL_CANDIDATE_OWNER:?Missing disposable fixture owner}"
  db:
    image: phurl-candidate-db:local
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
    export PHURL_ADMIN_USER=testadmin PHURL_ADMIN_EMAIL=admin@example.invalid
    export PHURL_SITE_URL=https://short.example PHURL_BIND_ADDRESS=127.0.0.1 PHURL_BIND_PORT=18080
    openssl rand -hex 32 > secrets/database_password
    openssl rand -hex 32 > secrets/database_root_password
    chmod 444 secrets/database_password secrets/database_root_password
    # Recheck immediately before the first potentially state-changing command.
    candidate_project_is_empty "$project"
    started=1
    "${comp[@]}" up -d --no-build --pull never --wait --wait-timeout 120
    app_id=$("${comp[@]}" ps -q app)
    db_id=$("${comp[@]}" ps -q db)
    test "$(docker inspect -f '{{.Image}}' "$app_id")" = "$(cat "$report/app.image-id")"
    test "$(docker inspect -f '{{.Image}}' "$db_id")" = "$(cat "$report/db.image-id")"
    test "$("${comp[@]}" exec -T app id -u)" != 0
    test "$(docker inspect -f '{{.HostConfig.ReadonlyRootfs}}' "$app_id")" = true
    docker inspect -f '{{json .HostConfig.CapDrop}}' "$app_id" | jq -e 'index("ALL") != null'
    docker inspect -f '{{json .HostConfig.SecurityOpt}}' "$app_id" | jq -e 'index("no-new-privileges:true") != null'
    docker inspect -f '{{json .HostConfig.PortBindings}}' "$app_id" | jq -e '."8080/tcp" == [{"HostIp":"127.0.0.1","HostPort":"18080"}]'
    test -z "$(docker port "$db_id")"
    "${comp[@]}" exec -T app php /opt/phurl/migrate.php --check
    printf '%s\n' ci-strong-test-password-only | "${comp[@]}" exec -T app php /opt/phurl/create-admin.php
    export BASE_URL=http://127.0.0.1:18080
    "${comp[@]}" exec -T -e PHURL_TEST_RELEASE_CACHE=1 app php < tests/release-cache-fixture.php
    PHURL_TEST_RELEASE_CACHE=1 bash tests/http.sh
    bash tests/admin-links.sh
    "${comp[@]}" exec -T app php < tests/admin-users-fixture.php
    bash tests/admin-users.sh
    test "$(curl -sS -o /dev/null -w '%{http_code}' "$BASE_URL/phurl3db.sql")" = 404
    test "$(curl -sS -o /dev/null -w '%{http_code}' "$BASE_URL/includes/config.php")" = 404
    printf '%s\n' 'Native Compose image identity, attribution, schema readiness, hardening and HTTP lifecycle checks passed.' > "$report/smoke.txt"
    ;;
  *) echo "Usage: $0 build|scan|smoke" >&2; exit 2 ;;
esac

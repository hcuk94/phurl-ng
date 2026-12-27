#!/usr/bin/env bash
set -euo pipefail
# Destructive cleanup is restricted to two disposable hosted CI projects.
# Never use this script for a production backup or restore.
[[ "${GITHUB_ACTIONS:-}" = true && "${PHURL_BACKUP_FIXTURE:-}" = 1 ]]
[[ "${GITHUB_RUN_ID:-}" =~ ^[0-9]+$ && "${GITHUB_RUN_ATTEMPT:-}" =~ ^[0-9]+$ ]]
[[ ! -e secrets ]]
umask 077
scratch=$(mktemp -d)
source_project="phurl-ci-backup-src-$GITHUB_RUN_ID-$GITHUB_RUN_ATTEMPT"
restore_project="phurl-ci-backup-dst-$GITHUB_RUN_ID-$GITHUB_RUN_ATTEMPT"
# Never attach to a preexisting project or volume, even on rerun.
for project in "$source_project" "$restore_project"; do
  test -z "$(docker ps -aq --filter "label=com.docker.compose.project=$project")"
  test -z "$(docker volume ls -q --filter "label=com.docker.compose.project=$project")"
  test -z "$(docker network ls -q --filter "label=com.docker.compose.project=$project")"
done
export PHURL_ADMIN_USER=backupadmin PHURL_ADMIN_EMAIL=backup-admin@example.invalid PHURL_SITE_URL=https://backup.example.invalid
export PHURL_BIND_ADDRESS=127.0.0.1
# The same freshly built app and DB image tags are reused by both projects.
case "${PHURL_BACKUP_RUNTIME:-alpine}" in
  apache) compose_file=compose.apache-comparison.yml; app_services=(app);;
  alpine) compose_file=compose.yml; app_services=(app web);;
  *) exit 2;;
esac
cat > "$scratch/images.yml" <<YAML
services:
  app:
    image: $source_project-app:fixture
  db:
    image: $source_project-db:fixture
YAML
if [[ "$compose_file" == compose.yml ]]; then
  cat >> "$scratch/images.yml" <<YAML
  web:
    image: $source_project-web:fixture
YAML
fi
compose() {
  local project=$1 port=$2
  shift 2
  PHURL_BIND_PORT="$port" docker compose -f "$compose_file" -f "$scratch/images.yml" -p "$project" "$@"
}
src() { compose "$source_project" 18180 "$@"; }
dst() { compose "$restore_project" 18181 "$@"; }
cleanup() {
  # Only the explicitly named synthetic CI projects created above.
  src down -v --remove-orphans >/dev/null 2>&1 || true
  dst down -v --remove-orphans >/dev/null 2>&1 || true
  rm -f secrets/database_password secrets/database_root_password
  rmdir secrets 2>/dev/null || true
  rm -rf "$scratch"
}
trap cleanup EXIT
mkdir -m 700 secrets
openssl rand -hex 32 > secrets/database_password
openssl rand -hex 32 > secrets/database_root_password
# Compose mounts these files for non-root app/DB users; parent directory is private.
chmod 444 secrets/database_password secrets/database_root_password
src build
src up -d --no-build --wait
# Verify the one-time admin bootstrap via the installed CLI.
printf '%s\n' 'ci-only-backup-admin-password' | src exec -T app php /opt/phurl/create-admin.php

# Client credentials are held in a temporary config inside the disposable DB,
# not command arguments or env. Dump bytes are redirected to a private file.
db_client() {
  local target=$1 operation=$2
  "$target" exec -T db sh -eu -c '
    umask 077
    cfg=$(mktemp)
    trap "rm -f \"$cfg\"" EXIT
    printf "[client]\nuser=phurl\npassword=%s\n" "$(cat /run/secrets/database_password)" > "$cfg"
    case "$1" in
      dump) mariadb-dump --defaults-extra-file="$cfg" --single-transaction --skip-lock-tables --skip-comments --order-by-primary phurl3 ;;
      restore) mariadb --defaults-extra-file="$cfg" phurl3 ;;
      query) mariadb --defaults-extra-file="$cfg" --batch --raw --skip-column-names phurl3 ;;
      *) exit 1 ;;
    esac' sh "$operation"
}
get_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
status() { curl -sS -D "$scratch/headers" -o "$scratch/body" -w '%{http_code}' "$@"; }
equal() { if [[ "$1" != "$2" ]]; then echo "Unexpected HTTP status: $1 (expected $2)"; exit 1; fi; }
login() {
  local base=$1 cookie=$2 token
  curl -fsS -c "$cookie" "$base/admin/login.php" > "$scratch/login"
  token=$(get_csrf "$scratch/login")
  test -n "$token"
  equal "$(status -b "$cookie" -c "$cookie" --data-urlencode "csrf=$token" -d 'form=login&uname=backupadmin&password=ci-only-backup-admin-password' "$base/admin/login.php")" 302
  curl -fsS -b "$cookie" "$base/admin/" > "$scratch/list"
  grep -q 'Listing urls created by backupadmin' "$scratch/list"
}
base=http://localhost:18180
cookie="$scratch/src-cookie"
login "$base" "$cookie"
csrf=$(get_csrf "$scratch/list")
for alias in backup-ordinary backup-protected backup-expired backup-deleted; do
  equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" --data-urlencode "url=https://example.invalid/$alias" -d "response=json&mode=custom&a=$alias" "$base/api/create.php")" 200
done
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=url_password&alias=backup-protected&password=ci-only-protected-password' "$base/update_url.php")" 303
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=expire_date&alias=backup-expired&expire_date=2000-01-01T00:00' "$base/update_url.php")" 303
curl -fsS -b "$cookie" "$base/admin/?search_alias=backup-deleted" > "$scratch/delete"
id=$(grep -oE 'delete=[0-9]+' "$scratch/delete" | head -1 | cut -d= -f2)
test -n "$id"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "form=delete_url&id=$id&confirm=1" "$base/admin/")" 303
equal "$(status "$base/backup-ordinary")" 302
grep -Fqi 'Location: https://example.invalid/backup-ordinary' "$scratch/headers"
equal "$(status "$base/backup-ordinary")" 302
equal "$(status "$base/backup-protected")" 302
grep -qi '^Location: /password.php?' "$scratch/headers"
equal "$(status "$base/backup-expired")" 404
equal "$(status "$base/backup-deleted")" 404
# API tokens, credentials, owner IDs, counters and tombstone rows are in the dump.
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=rotate_token' "$base/admin/api.php")" 200
key=$(sed -n 's/.*id="new-api-key">\([a-f0-9]\{64\}\)<.*/\1/p' "$scratch/body")
test "${#key}" = 64
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=backup-ordinary")" 200
clicks=$(node -e 'console.log(JSON.parse(require("fs").readFileSync(process.argv[1])).clicks)' "$scratch/body")
test "$clicks" = 2
# Optional versioned moderation/report fixtures are exercised when present.
# Fail on a broken route if files are present; only the pre-feature baseline skips.
moderation_fixture=0
report_fixture=0
if [[ -f admin/moderation.php ]]; then
  moderation_fixture=1
  equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.invalid/backup-quarantined&mode=custom&a=backup-quarantined&response=json' "$base/api/create.php")" 200
  equal "$(status -b "$cookie" "$base/admin/moderation.php?alias=backup-quarantined")" 200
  moderation_id=$(sed -n 's/.*name="id" value="\([0-9]*\)".*/\1/p' "$scratch/body" | head -1)
  test -n "$moderation_id"
  equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "id=$moderation_id&action=quarantine&confirm=yes&reason=backup-moderation-fixture" "$base/admin/moderation.php")" 303
  equal "$(status "$base/backup-quarantined")" 404
else
  echo 'Baseline has no moderation route; v2 fixture skipped.'
fi
if [[ -f report.php || -f admin/reports.php ]]; then
  test -f report.php
  test -f admin/reports.php
  test "$moderation_fixture" = 1
  report_fixture=1
  curl -fsS -c "$scratch/reporter" "$base/report.php" > "$scratch/report-form"
  report_csrf=$(get_csrf "$scratch/report-form")
  test -n "$report_csrf"
  equal "$(status -b "$scratch/reporter" --data-urlencode "csrf=$report_csrf" -d 'alias=backup-quarantined&category=other&details=backup-report-fixture' "$base/report.php")" 303
  equal "$(status -b "$cookie" "$base/admin/reports.php?status=pending")" 200
  grep -q 'backup-report-fixture' "$scratch/body"
  report_id=$(sed -n 's/.*name="id" value="\([0-9]*\)".*/\1/p' "$scratch/body" | head -1)
  test -n "$report_id"
  equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "id=$report_id&action=review&confirm=yes&reason=backup-review-fixture" "$base/admin/reports.php")" 303
  equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "id=$report_id&action=resolve&confirm=yes&reason=backup-resolve-fixture" "$base/admin/reports.php")" 303
  equal "$(status "$base/backup-quarantined")" 404
  if [[ -f scripts/report-retention.php ]]; then
    # A second, old synthetic resolved case is exported and explicitly pruned.
    # Keep the first current resolved report to verify its database audit after restore.
    printf "INSERT INTO phurl_abuse_reports (link_id,category,details,created_at,status,reviewed_by,reviewed_at,review_reason,resolved_by,resolved_at,resolve_reason) SELECT link_id,'other','backup-archive-fixture',UTC_TIMESTAMP()-INTERVAL 100 DAY,'resolved',reviewed_by,UTC_TIMESTAMP()-INTERVAL 100 DAY,'backup-archive-review',resolved_by,UTC_TIMESTAMP()-INTERVAL 91 DAY,'backup-archive-resolution' FROM phurl_abuse_reports WHERE report_id=%s;\n" "$report_id" | db_client src query
    src exec -T app mkdir -m 700 /tmp/report-retention-fixture
    src exec -T app php /opt/phurl/report-retention.php --archive 90 /tmp/report-retention-fixture/archive.json
    src exec -T app cat /tmp/report-retention-fixture/archive.json > "$scratch/report-archive.json"
    chmod 600 "$scratch/report-archive.json"
    node -e 'const a=JSON.parse(require("fs").readFileSync(process.argv[1])); if(a.rows.length!==1 || a.rows[0].details!=="backup-archive-fixture" || a.rows[0].review_reason!=="backup-archive-review" || a.rows[0].resolve_reason!=="backup-archive-resolution") process.exit(1)' "$scratch/report-archive.json"
    src exec -T app php /opt/phurl/report-retention.php --prune /tmp/report-retention-fixture/archive.json --confirm-verified-backup-and-archive
    test "$(printf "SELECT COUNT(*) FROM phurl_abuse_reports WHERE details='backup-archive-fixture';\n" | db_client src query)" = 0
    echo 'Resolved archive preserved full audit independently before pruning; remaining database will be restored.'
  fi
else
  echo 'Baseline has no public/admin abuse reporting routes; v3 fixture skipped.'
fi
# Check packaged migration tool when this script is run on a versioned candidate.
if [[ -f scripts/migrate.php ]]; then src exec -T app php /opt/phurl/migrate.php --check; fi
# Stop application writes before capturing the complete database.
src stop "${app_services[@]}"
db_client src dump > "$scratch/backup.sql"
test -s "$scratch/backup.sql"
grep -q 'backup-ordinary' "$scratch/backup.sql"
grep -q 'backup-deleted' "$scratch/backup.sql"
test "$(stat -c %a "$scratch/backup.sql")" = 600

# Fresh independent volume is initialized from the same DB image; the logical
# dump restores its tables into that disposable initialized Phurl database.
dst up -d --no-build --wait db
test "$(printf 'SELECT COUNT(*) FROM phurl_users;\n' | db_client dst query)" = 0
test "$(printf 'SELECT COUNT(*) FROM phurl_urls;\n' | db_client dst query)" = 0
test "$(docker inspect -f '{{.Image}}' "$(src ps -q db)")" = "$(docker inspect -f '{{.Image}}' "$(dst ps -q db)")"
test "$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$(src ps -q db)")" != "$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$(dst ps -q db)")"
db_client dst restore < "$scratch/backup.sql"
# Compare complete deterministic dumps before starting restored app traffic.
# Digest only; credentials and raw database records are never emitted.
db_client dst dump > "$scratch/restored.sql"
cmp -s "$scratch/backup.sql" "$scratch/restored.sql"
echo 'Complete source/restored schema and row dumps match.'
dst up -d --no-build --wait "${app_services[@]}"
test "$(docker inspect -f '{{.Image}}' "$(src ps -aq app)")" = "$(docker inspect -f '{{.Image}}' "$(dst ps -q app)")"
if [[ "$compose_file" == compose.yml ]]; then
  test "$(docker inspect -f '{{.Image}}' "$(src ps -aq web)")" = "$(docker inspect -f '{{.Image}}' "$(dst ps -q web)")"
  test -z "$(docker port "$(dst ps -q app)")"
  test -z "$(docker port "$(dst ps -q db)")"
  test "$(docker port "$(dst ps -q web)" 8080/tcp)" = 127.0.0.1:18181
fi
if [[ -f scripts/migrate.php ]]; then dst exec -T app php /opt/phurl/migrate.php --check; fi

base=http://localhost:18181
cookie="$scratch/dst-cookie"
login "$base" "$cookie"
csrf=$(get_csrf "$scratch/list")
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=backup-ordinary")" 200
test "$(node -e 'console.log(JSON.parse(require("fs").readFileSync(process.argv[1])).clicks)' "$scratch/body")" = "$clicks"
equal "$(status -I "$base/backup-ordinary")" 302
grep -Fqi 'Location: https://example.invalid/backup-ordinary' "$scratch/headers"
equal "$(status "$base/backup-protected")" 302
grep -qi '^Location: /password.php?' "$scratch/headers"
curl -fsS -c "$scratch/guest" "$base/password.php?alias=backup-protected" > "$scratch/protected"
guest_csrf=$(get_csrf "$scratch/protected")
equal "$(status -b "$scratch/guest" --data-urlencode "csrf=$guest_csrf" -d 'urlPass=ci-only-protected-password' "$base/password.php?alias=backup-protected")" 302
grep -Fqi 'Location: https://example.invalid/backup-protected' "$scratch/headers"
equal "$(status "$base/backup-expired")" 404
equal "$(status "$base/backup-deleted")" 404
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.invalid/reuse&response=json&mode=custom&a=backup-deleted' "$base/api/create.php")" 409
echo 'Fresh isolated restore: login, retained bearer token, click counts, redirects, password, expiry and reserved tombstone verified.'

# Verify public behavior and administrator audit history survived the restore.
if [[ "$moderation_fixture" = 1 ]]; then
  equal "$(status "$base/backup-quarantined")" 404
  ! grep -Fq 'https://example.invalid/backup-quarantined' "$scratch/body"
  ! grep -qi '^Location:' "$scratch/headers"
  equal "$(status "$base/backup-quarantined-")" 404
  equal "$(status -b "$cookie" "$base/admin/moderation.php?alias=backup-quarantined")" 200
  grep -q 'Quarantined' "$scratch/body"
  grep -q 'backup-moderation-fixture' "$scratch/body"
  echo 'Restored quarantine remains enforced; administrator moderation audit retained.'
fi
if [[ "$report_fixture" = 1 ]]; then
  equal "$(status "$base/admin/reports.php?status=resolved")" 302
  equal "$(status -b "$cookie" "$base/admin/reports.php?status=resolved")" 200
  grep -q 'backup-report-fixture' "$scratch/body"
  grep -q 'Reviewed UTC' "$scratch/body"
  grep -q 'backup-review-fixture' "$scratch/body"
  grep -q 'Resolved UTC' "$scratch/body"
  grep -q 'backup-resolve-fixture' "$scratch/body"
  equal "$(status -b "$cookie" "$base/admin/reports.php?status=pending")" 200
  grep -q '0 report(s)' "$scratch/body"
  echo 'Restored resolved report retains public submission, reviewer/resolver audit and queue status.'
fi

# A v2 runtime must refuse to start against mismatched moderation metadata.
# This mutation is only on the stopped synthetic source DB after independent
# restore and audit verification; never run against a retained installation.
if [[ "$moderation_fixture" = 1 ]]; then
  printf "UPDATE phurl_schema_migrations SET name='fixture-mismatch' WHERE version=2;\n" | db_client src query
  set +e
  PHURL_BIND_PORT=18180 timeout 25s docker compose -f compose.yml -f "$scratch/images.yml" -p "$source_project" run --rm --no-deps app > "$scratch/schema-refusal.log" 2>&1
  refusal=$?
  set -e
  test "$refusal" = 1
  grep -Fq 'Unsupported or inconsistent migration history' "$scratch/schema-refusal.log"
  printf "UPDATE phurl_schema_migrations SET name='link-moderation-events' WHERE version=2;\n" | db_client src query
  src run --rm --no-deps app php /opt/phurl/migrate.php --check
  echo 'Mismatched source schema refused normal app startup; explicit check works after restoring fixture stamp.'
fi

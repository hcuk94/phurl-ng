#!/usr/bin/env bash
set -euo pipefail
# Release-specific synthetic CI rehearsal, never against an operator database.
cd "$(git rev-parse --show-toplevel)"
source scripts/candidate-fixture.sh
candidate_require_ci
readonly expected_arch=${CANDIDATE_ARCH:?Set CANDIDATE_ARCH to the native CI matrix architecture}
case "$expected_arch" in
    amd64|arm64) ;;
    *) printf 'Unsupported candidate architecture: %s\n' "$expected_arch" >&2; exit 1 ;;
esac
readonly old_sha=2e4bd950aa79ec2caadc5f068408d29db2f64137
readonly new_sha=3085b1b4a9784ad08f812f095e9a54d7cab6254f
test "$(git rev-parse 'v0.1.0-dev.10^{commit}')" = "$old_sha"
test "$(git show "$old_sha:VERSION")" = 0.1.0-dev.10
test "$(git show "$new_sha:VERSION")" = 0.1.0-dev.11
git merge-base --is-ancestor "$old_sha" "$new_sha"
prefix="$(candidate_project_name)-upgrade"
retained_project="$prefix-retained"
rollback_project="$prefix-rollback"
for project in "$retained_project" "$rollback_project"; do
    candidate_project_is_empty "$project"
done

umask 077
scratch=$(mktemp -d)
owner=$(openssl rand -hex 16)
old="$scratch/old"
new="$scratch/new"
old_images="$scratch/old-images.yml"
new_images="$scratch/new-images.yml"
owner_overlay="$scratch/owner.yml"
export PHURL_ADMIN_USER=upgradeadmin PHURL_ADMIN_EMAIL=upgrade-admin@example.invalid
export PHURL_SITE_URL=https://upgrade.example.invalid PHURL_RELEASE_CHECK=0
export PHURL_BIND_ADDRESS=127.0.0.1
compose() {
    local checkout=$1 images=$2 project=$3 port=$4
    shift 4
    PHURL_BIND_PORT="$port" docker compose --project-directory "$checkout" -f "$checkout/compose.yml" -f "$images" -f "$owner_overlay" -p "$project" "$@"
}
before() { compose "$old" "$old_images" "$retained_project" 18182 "$@"; }
after() { compose "$new" "$new_images" "$retained_project" 18182 "$@"; }
rollback() { compose "$old" "$old_images" "$rollback_project" 18183 "$@"; }
cleanup() {
    local result=$?
    trap - EXIT
    if [[ -f "$owner_overlay" && -f "$old_images" ]]; then
        if candidate_project_is_owned "$retained_project" "$owner"; then
            before down -v --remove-orphans >/dev/null 2>&1 || result=1
        else
            result=1
        fi
        if candidate_project_is_owned "$rollback_project" "$owner"; then
            rollback down -v --remove-orphans >/dev/null 2>&1 || result=1
        else
            result=1
        fi
    fi
    rm -rf -- "$scratch"
    exit "$result"
}
trap cleanup EXIT
mkdir "$old" "$new"
git archive "$old_sha" | tar -xf - -C "$old"
git archive "$new_sha" | tar -xf - -C "$new"
for checkout in "$old" "$new"; do
    mkdir -m 700 "$checkout/secrets"
done
openssl rand -hex 32 > "$old/secrets/database_password"
openssl rand -hex 32 > "$old/secrets/database_root_password"
cp "$old/secrets/database_password" "$old/secrets/database_root_password" "$new/secrets/"
chmod 444 "$old"/secrets/* "$new"/secrets/*
cat > "$owner_overlay" <<YAML
services:
  app:
    labels: {org.phurl.candidate.fixture: "$owner"}
  web:
    labels: {org.phurl.candidate.fixture: "$owner"}
  db:
    labels: {org.phurl.candidate.fixture: "$owner"}
networks:
  front:
    labels: {org.phurl.candidate.fixture: "$owner"}
  back:
    labels: {org.phurl.candidate.fixture: "$owner"}
volumes:
  db-data:
    labels: {org.phurl.candidate.fixture: "$owner"}
YAML
cat > "$old_images" <<YAML
services:
  app:
    image: $prefix-old-app:fixture
  web:
    image: $prefix-old-web:fixture
  db:
    image: $prefix-old-db:fixture
YAML
cat > "$new_images" <<YAML
services:
  app:
    image: $prefix-new-app:fixture
  web:
    image: $prefix-new-web:fixture
  db:
    # Keep the existing database runtime as well as the volume during this
    # app upgrade. Schema changes are only through the explicit migration.
    image: $prefix-old-db:fixture
YAML
before build
after build app web
for image in "$prefix-old-app:fixture" "$prefix-old-web:fixture" "$prefix-old-db:fixture" \
    "$prefix-new-app:fixture" "$prefix-new-web:fixture"; do
    actual_arch=$(docker image inspect --format '{{.Architecture}}' "$image")
    if [[ "$actual_arch" != "$expected_arch" ]]; then
        printf 'Unexpected image architecture for %s: %s (expected %s)\n' "$image" "$actual_arch" "$expected_arch" >&2
        exit 1
    fi
done
printf 'Verified image architecture %s for all five images.\n' "$expected_arch"
image_id() { docker image inspect --format '{{.Id}}' "$1"; }
service_image() { docker inspect -f '{{.Image}}' "$("$1" ps -q "$2")"; }
db_volume() { docker inspect -f '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$("$1" ps -q db)"; }
old_app_id=$(image_id "$prefix-old-app:fixture")
old_web_id=$(image_id "$prefix-old-web:fixture")
old_db_id=$(image_id "$prefix-old-db:fixture")
new_app_id=$(image_id "$prefix-new-app:fixture")
new_web_id=$(image_id "$prefix-new-web:fixture")
test "$old_app_id" != "$new_app_id"
# The exact source revisions are known; rebuilding images with current package
# updates does not assert byte identity with previously distributed artifacts.
printf 'Previous source %s; built app %s; web %s; db %s\n' "$old_sha" "$old_app_id" "$old_web_id" "$old_db_id"
printf 'Candidate source %s; built app %s; web %s\n' "$new_sha" "$new_app_id" "$new_web_id"

db_client() {
    local target=$1 operation=$2
    shift 2
    "$target" exec -T db sh -eu -c '
        umask 077
        cfg=$(mktemp)
        trap "rm -f \"$cfg\"" EXIT
        printf "[client]\nuser=phurl\npassword=%s\n" "$(cat /run/secrets/database_password)" > "$cfg"
        op=$1; shift
        case "$op" in
          dump) mariadb-dump --defaults-extra-file="$cfg" --single-transaction --skip-lock-tables --skip-comments --order-by-primary phurl3 "$@" ;;
          restore) mariadb --defaults-extra-file="$cfg" phurl3 ;;
          query) mariadb --defaults-extra-file="$cfg" --batch --raw --skip-column-names phurl3 ;;
          *) exit 1 ;;
        esac' sh "$operation" "$@"
}
legacy_tables=(phurl_api phurl_auth_attempts phurl_options phurl_passReset
    phurl_session phurl_settings phurl_stats phurl_urls phurl_users)
schema_history() {
    printf 'SELECT version FROM phurl_schema_migrations ORDER BY version;\n' | db_client "$1" query
}
csrf_token() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
status() { curl -sS --max-time 15 -D "$scratch/headers" -o "$scratch/body" -w '%{http_code}' "$@"; }
equal() { if [[ "$1" != "$2" ]]; then echo "Unexpected status $1; expected $2" >&2; return 1; fi; }
login() {
    local token
    curl -fsS --max-time 15 -c "$cookie" "$base/admin/login.php" > "$scratch/login"
    token=$(csrf_token "$scratch/login")
    test -n "$token"
    equal "$(status -b "$cookie" -c "$cookie" --data-urlencode "csrf=$token" -d 'form=login&uname=upgradeadmin&password=ci-only-upgrade-admin-password' "$base/admin/login.php")" 302
    curl -fsS --max-time 15 -b "$cookie" "$base/admin/" > "$scratch/list"
    grep -q 'Listing urls created by upgradeadmin' "$scratch/list"
    csrf=$(csrf_token "$scratch/list")
    test -n "$csrf"
}
create_alias() {
    equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" --data-urlencode "url=https://example.invalid/$1" -d "response=json&mode=custom&a=$1" "$base/api/create.php")" 200
}
click_count() { node -e 'const c=JSON.parse(require("fs").readFileSync(process.argv[1])).clicks; if(!Number.isInteger(Number(c))) process.exit(1); console.log(c)' "$scratch/body"; }
expect_redirect() {
    equal "$(status -I "$base/$1")" 302
    grep -Fqi "Location: https://example.invalid/$1" "$scratch/headers"
}
verify_fixture() {
    login
    equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=upgrade-ordinary")" 200
    test "$(click_count)" = "$clicks"
    expect_redirect upgrade-ordinary
    equal "$(status "$base/upgrade-protected")" 302
    grep -qi '^Location: /password.php?' "$scratch/headers"
    curl -fsS --max-time 15 -c "$scratch/guest" "$base/password.php?alias=upgrade-protected" > "$scratch/protected"
    guest_csrf=$(csrf_token "$scratch/protected")
    test -n "$guest_csrf"
    equal "$(status -b "$scratch/guest" --data-urlencode "csrf=$guest_csrf" -d 'urlPass=ci-only-protected-password' "$base/password.php?alias=upgrade-protected")" 302
    grep -Fqi 'Location: https://example.invalid/upgrade-protected' "$scratch/headers"
    equal "$(status "$base/upgrade-expired")" 404
    equal "$(status "$base/upgrade-deleted")" 404
    equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'url=https://example.invalid/reuse&response=json&mode=custom&a=upgrade-deleted' "$base/api/create.php")" 409
}
assert_runtime() {
    local target=$1 app_id=$2 web_id=$3 port=$4 version=$5
    test "$(service_image "$target" app)" = "$app_id"
    test "$(service_image "$target" web)" = "$web_id"
    test "$(service_image "$target" db)" = "$old_db_id"
    test -z "$(docker port "$("$target" ps -q app)")"
    test -z "$(docker port "$("$target" ps -q db)")"
    test "$(docker port "$("$target" ps -q web)" 8080/tcp)" = "127.0.0.1:$port"
    test "$("$target" exec -T app cat /var/www/html/VERSION)" = "$version"
}

before up -d --no-build --wait
assert_runtime before "$old_app_id" "$old_web_id" 18182 0.1.0-dev.10
before exec -T app php /opt/phurl/migrate.php --check
test "$(schema_history before)" = 1
retained_volume=$(db_volume before)
test -n "$retained_volume"
printf '%s\n' 'ci-only-upgrade-admin-password' | before exec -T app php /opt/phurl/create-admin.php
base=http://localhost:18182
cookie="$scratch/before-cookie"
login
for alias in upgrade-ordinary upgrade-protected upgrade-expired upgrade-deleted; do create_alias "$alias"; done
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=url_password&alias=upgrade-protected&password=ci-only-protected-password' "$base/update_url.php")" 303
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=expire_date&alias=upgrade-expired&expire_date=2000-01-01T00:00' "$base/update_url.php")" 303
curl -fsS --max-time 15 -b "$cookie" "$base/admin/?search_alias=upgrade-deleted" > "$scratch/delete"
id=$(grep -oE 'delete=[0-9]+' "$scratch/delete" | head -1 | cut -d= -f2)
test -n "$id"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "form=delete_url&id=$id&confirm=1" "$base/admin/")" 303
equal "$(status "$base/upgrade-ordinary")" 302
equal "$(status "$base/upgrade-ordinary")" 302
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d 'form=rotate_token' "$base/admin/api.php")" 200
key=$(sed -n 's/.*id="new-api-key">\([a-f0-9]\{64\}\)<.*/\1/p' "$scratch/body")
test "${#key}" = 64
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=upgrade-ordinary")" 200
clicks=$(click_count)
test "$clicks" = 2
verify_fixture
echo 'Exact previous-source runtime: version 1 and retained link fixture verified.'

# Stop all application writes. Verify a complete independent restore before
# making any change to the retained volume.
before stop web app
db_client before dump > "$scratch/pre-upgrade.sql"
test -s "$scratch/pre-upgrade.sql"
test "$(stat -c %a "$scratch/pre-upgrade.sql")" = 600
db_client before dump "${legacy_tables[@]}" > "$scratch/legacy-before.sql"
rollback up -d --no-build --wait db
rollback_volume=$(db_volume rollback)
test -n "$rollback_volume"
test "$retained_volume" != "$rollback_volume"
test "$(service_image rollback db)" = "$old_db_id"
test "$(printf 'SELECT COUNT(*) FROM phurl_users;\n' | db_client rollback query)" = 0
db_client rollback restore < "$scratch/pre-upgrade.sql"
db_client rollback dump > "$scratch/restore-before.sql"
cmp -s "$scratch/pre-upgrade.sql" "$scratch/restore-before.sql"
test "$(schema_history rollback)" = 1
echo 'Pre-upgrade snapshot restored to an independent v1 volume; complete ordered schema and rows match.'

# Candidate CLI check and normal-start refusal must be read-only here. Do not
# rely on synthetic DROP TABLE operations to approximate an old schema.
set +e
after run --rm --no-deps app php /opt/phurl/migrate.php --check
pending=$?
timeout 30s docker compose --project-directory "$new" -f "$new/compose.yml" -f "$new_images" -f "$owner_overlay" -p "$retained_project" run --rm --no-deps app > "$scratch/refusal.log" 2>&1
refusal=$?
set -e
test "$pending" = 2
test "$refusal" = 1
grep -Fq 'Schema not current; see docs/schema-migrations.md' "$scratch/refusal.log"
test "$(schema_history before)" = 1
db_client before dump > "$scratch/preflight.sql"
cmp -s "$scratch/pre-upgrade.sql" "$scratch/preflight.sql"

# Controlled explicit upgrade, still using the original volume and DB runtime.
after run --rm --no-deps app php /opt/phurl/migrate.php --apply
after run --rm --no-deps app php /opt/phurl/migrate.php --check
test "$(schema_history before)" = "$(printf '1\n2\n3')"
db_client before dump "${legacy_tables[@]}" > "$scratch/legacy-after.sql"
cmp -s "$scratch/legacy-before.sql" "$scratch/legacy-after.sql"
db_client before dump > "$scratch/migrated.sql"
after run --rm --no-deps app php /opt/phurl/migrate.php --apply
db_client before dump > "$scratch/migrated-repeat.sql"
cmp -s "$scratch/migrated.sql" "$scratch/migrated-repeat.sql"
echo 'Candidate explicitly upgraded 1 to 3; all pre-existing application tables match and repeat apply is unchanged.'
after up -d --no-build --no-deps --wait app web
assert_runtime after "$new_app_id" "$new_web_id" 18182 0.1.0-dev.11
test "$(db_volume after)" = "$retained_volume"
cookie="$scratch/after-cookie"
verify_fixture
# Exercise newly introduced behavior only on the upgraded volume.
create_alias upgrade-quarantined
equal "$(status -b "$cookie" "$base/admin/moderation.php?alias=upgrade-quarantined")" 200
moderation_id=$(sed -n 's/.*name="id" value="\([0-9]*\)".*/\1/p' "$scratch/body" | head -1)
test -n "$moderation_id"
equal "$(status -b "$cookie" --data-urlencode "csrf=$csrf" -d "id=$moderation_id&action=quarantine&confirm=yes&reason=upgrade-moderation-fixture" "$base/admin/moderation.php")" 303
equal "$(status "$base/upgrade-quarantined")" 404
curl -fsS --max-time 15 -c "$scratch/reporter" "$base/report.php" > "$scratch/report"
report_csrf=$(csrf_token "$scratch/report")
test -n "$report_csrf"
equal "$(status -b "$scratch/reporter" --data-urlencode "csrf=$report_csrf" -d 'alias=upgrade-quarantined&category=other&details=upgrade-report-fixture' "$base/report.php")" 303
equal "$(status -b "$cookie" "$base/admin/reports.php?status=pending")" 200
grep -q 'upgrade-report-fixture' "$scratch/body"
echo 'Exact candidate runtime on the retained v3 volume: legacy behaviors, quarantine and report intake verified.'

# Rollback rehearsal: never put the old app on the migrated database. Stop
# candidate traffic, recheck the pre-upgrade restored snapshot, and start only
# the matching previous app/web images on the separate verified v1 copy.
after stop web app
db_client rollback dump > "$scratch/restore-final.sql"
cmp -s "$scratch/pre-upgrade.sql" "$scratch/restore-final.sql"
test "$(schema_history rollback)" = 1
rollback up -d --no-build --no-deps --wait app web
assert_runtime rollback "$old_app_id" "$old_web_id" 18183 0.1.0-dev.10
test "$(db_volume rollback)" = "$rollback_volume"
rollback exec -T app php /opt/phurl/migrate.php --check
base=http://localhost:18183
cookie="$scratch/rollback-cookie"
verify_fixture
echo 'Rollback verified: exact preceding source runtime, independent restored v1 data, retained login/link/token/counter behavior; no production operations.'

#!/usr/bin/env bash
set -euo pipefail
# This test creates and modifies database fixtures. Never run on an existing
# operator project. It requires the explicitly opted-in GitHub Actions runner.
source scripts/candidate-fixture.sh
candidate_require_ci
project=$(candidate_project_name)
candidate_project_is_empty "$project"
test ! -e secrets
umask 077
tmp=$(mktemp -d)
owner=$(openssl rand -hex 16)
cat > "$tmp/owner.yml" <<EOF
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
  maintenance_front:
    labels: {org.phurl.candidate.fixture: "$owner"}
volumes:
  db-data:
    labels: {org.phurl.candidate.fixture: "$owner"}
EOF
base_comp=(docker compose -p "$project" -f compose.yml -f "$tmp/owner.yml")
maint_comp=("${base_comp[@]}" -f compose.migration.yml)
secrets_owned=0
cleanup() {
    local status=$?
    trap - EXIT
    if candidate_project_is_owned "$project" "$owner"; then
        "${base_comp[@]}" down -v || status=1
    else
        status=1
    fi
    if [[ "$secrets_owned" = 1 ]]; then
        rm -f -- secrets/migration_database_password
        candidate_cleanup_secrets || status=1
    fi
    rm -rf -- "$tmp"
    exit "$status"
}
trap cleanup EXIT
mkdir -m 700 secrets
secrets_owned=1
openssl rand -hex 32 > secrets/database_password
openssl rand -hex 32 > secrets/database_root_password
openssl rand -hex 32 > secrets/migration_database_password
chmod 444 secrets/database_password secrets/database_root_password secrets/migration_database_password
export PHURL_MIGRATION_DB_USER=phurl_upgrade_fixture
export PHURL_MIGRATION_DB_PASSWORD_FILE="$PWD/secrets/migration_database_password"
export PHURL_MIGRATION_BIND_PORT=18081
export PHURL_BIND_ADDRESS=127.0.0.1
export PHURL_BIND_PORT=18080
root_sql() {
    "${base_comp[@]}" exec -T db sh -ec 'export MYSQL_PWD="$(cat /run/secrets/database_root_password)"; exec mariadb -uroot "$@"' -- "$@"
}
root_dump() {
    "${base_comp[@]}" exec -T db sh -ec 'export MYSQL_PWD="$(cat /run/secrets/database_root_password)"; exec mariadb-dump -uroot "$@"' -- "$@"
}
# Explicit separate credentials for the synthetic migration fixture only.
# These are narrowly scoped to the fixture database and additive v1/v2/v3 steps.
"${base_comp[@]}" up -d --build --wait
printf '%s\n' 'ci-strong-test-password-only' | "${base_comp[@]}" exec -T app php /opt/phurl/create-admin.php
"${base_comp[@]}" exec -T app php -r 'require "/var/www/html/includes/config.php"; require "/var/www/html/includes/functions.php"; db_connect(); db_query("INSERT INTO ".DB_PREFIX."users (uname,email,fname,lname,password,apiKey,type,suspended,salt) VALUES (?,?,?,?,?,?,?,?,?)",["plain-user","plain@example.invalid","Plain","Fixture",hashPassword("ci-inert-plain-user-only"),apiKeyGen(32),"n","0",""]);'
root_sql phurl3 <<'SQL'
INSERT INTO phurl_urls (url,code,alias,api,password,ip) VALUES ('https://synthetic.example.invalid/','testcode','testalias','','','');
INSERT INTO phurl_stats (alias,country,clicks) VALUES ('testcode','Unknown',3);
SQL
# Normal UI shows only the ordinary administrator's current schema status.
normal=http://localhost:18080
cookie="$tmp/normal-cookie"
normal_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
curl -fsS -c "$cookie" "$normal/admin/login.php" > "$tmp/normal-login"
csrf=$(normal_csrf "$tmp/normal-login")
test -n "$csrf"
test "$(curl -sS -b "$cookie" -c "$cookie" -o /dev/null -w '%{http_code}' --data-urlencode "csrf=$csrf" -d 'form=login&uname=testadmin&password=ci-strong-test-password-only' "$normal/admin/login.php")" = 302
curl -fsS -b "$cookie" "$normal/admin/site.php" > "$tmp/normal-admin"
grep -q 'Database schema version 3 is current' "$tmp/normal-admin"
test "$(curl -sS -o /dev/null -w '%{http_code}' "$normal/opt/phurl/migration-ui.php")" = 404

# Simulate a retained modern pre-versioned database with normal writers stopped.
"${base_comp[@]}" stop web app
root_sql phurl3 -e 'DROP TABLE phurl_abuse_reports,phurl_link_moderation,phurl_schema_migrations'
root_sql -N -B phurl3 -e "SELECT SHA2(CONCAT_WS('|',id,uname,email,password,apiKey,type,suspended),256) FROM phurl_users ORDER BY id" > "$tmp/users-before"
# Restore each source version to a newly created independent disposable
# database, and compare full deterministic dumps before approving the UI.
verify_backup() {
    local version=$1 database="phurl_migration_restore_$1"
    [[ "$version" =~ ^[0-3]$ ]]
    candidate_project_is_owned "$project" "$owner"
    root_dump --single-transaction --skip-comments phurl3 > "$tmp/before-$version.sql"
    root_sql -e "CREATE DATABASE $database"
    root_sql "$database" < "$tmp/before-$version.sql"
    root_dump --single-transaction --skip-comments "$database" > "$tmp/restored-$version.sql"
    cmp "$tmp/before-$version.sql" "$tmp/restored-$version.sql"
    test "$(root_sql -N -B "$database" -e "SELECT url FROM phurl_urls WHERE code='testcode'")" = 'https://synthetic.example.invalid/'
    test "$(root_sql -N -B "$database" -e "SELECT clicks FROM phurl_stats WHERE alias='testcode'")" = 3
    if [[ "$version" = 0 ]]; then
        test "$(root_sql -N -B "$database" -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$database' AND TABLE_NAME='phurl_schema_migrations'")" = 0
    else
        test "$(root_sql -N -B "$database" -e 'SELECT MAX(version) FROM phurl_schema_migrations')" = "$version"
    fi
    echo "Independent version $version backup and restore: exact schema and rows match."
}
verify_backup 0
# Normal FPM must refuse to start against this known pending schema (not migrate it).
"${base_comp[@]}" up -d --no-deps --no-build app
found=0
for i in {1..15}; do
    if "${base_comp[@]}" logs --no-color app | grep -q 'Schema not current; see docs/schema-migrations.md'; then
        found=1; break
    fi
    sleep 1
done
test "$found" = 1
"${base_comp[@]}" stop app
test "$(root_sql -N -B phurl3 -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='phurl3' AND TABLE_NAME='phurl_schema_migrations'")" = 0
# Do not print SQL credentials; the fixture password contains only random hex.
migration_password=$(cat secrets/migration_database_password)
root_sql <<SQL
CREATE USER 'phurl_upgrade_fixture'@'%' IDENTIFIED BY '$migration_password';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, TRIGGER ON phurl3.* TO 'phurl_upgrade_fixture'@'%';
SQL
unset migration_password
"${maint_comp[@]}" up -d --build --no-deps --wait app web
test "$(docker port "$("${maint_comp[@]}" ps -q web)" 8080/tcp)" = 127.0.0.1:18081
test -z "$(docker port "$("${maint_comp[@]}" ps -q app)")"
test -z "$(docker port "$("${maint_comp[@]}" ps -q db)")"
test "$(docker inspect -f '{{.HostConfig.ReadonlyRootfs}}' "$("${maint_comp[@]}" ps -q app)")" = true
test "$(docker inspect -f '{{.HostConfig.ReadonlyRootfs}}' "$("${maint_comp[@]}" ps -q web)")" = true
test "$("${maint_comp[@]}" exec -T app id -u)" != 0
# The normal frontend network is not joined by either maintenance service.
docker inspect -f '{{json .NetworkSettings.Networks}}' "$("${maint_comp[@]}" ps -q app)" | jq -e --arg project "$project" '(keys|sort) == ([$project+"_back",$project+"_maintenance_front"]|sort)' >/dev/null
docker inspect -f '{{json .NetworkSettings.Networks}}' "$("${maint_comp[@]}" ps -q web)" | jq -e --arg project "$project" 'keys == [$project+"_maintenance_front"]' >/dev/null
# Verify the FPM-level guard independently, without relying on Nginx.
"${maint_comp[@]}" exec -T app php <<'PHP'
<?php
function read_exact($stream, int $length): string {
    $data='';
    while (strlen($data)<$length) {
        $part=fread($stream,$length-strlen($data));
        if ($part===false || $part==='') throw new RuntimeException('Truncated FastCGI test response');
        $data.=$part;
    }
    return $data;
}
function record($socket,int $type,string $data): void {
    fwrite($socket,pack('CCnnCC',1,$type,1,strlen($data),0,0).$data);
}
$socket=fsockopen('127.0.0.1',9000,$errno,$error,3);
stream_set_timeout($socket,5);
record($socket,1,pack('nC',1,0).str_repeat("\0",5));
$params='';
foreach (['SCRIPT_FILENAME'=>'/var/www/html/index.php','SCRIPT_NAME'=>'/index.php','REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/index.php','SERVER_PROTOCOL'=>'HTTP/1.1','HTTP_HOST'=>'localhost','REDIRECT_STATUS'=>'200'] as $k=>$v) {
    $params.=chr(strlen($k)).chr(strlen($v)).$k.$v;
}
record($socket,4,$params);
record($socket,4,'');
record($socket,5,'');
$body='';
do {
    $head=unpack('Cversion/Ctype/nid/nlength/Cpadding/Creserved',read_exact($socket,8));
    $data=read_exact($socket,$head['length']);
    read_exact($socket,$head['padding']);
    if ($head['type']===6) $body.=$data;
} while ($head['type']!==3);
fclose($socket);
if (!str_contains($body,'Status: 503') || !str_contains($body,'Application unavailable during database maintenance.')) {
    throw new RuntimeException('Maintenance FPM did not block an ordinary script');
}
echo "Direct FastCGI normal-script denial passed.\n";
PHP
base=http://localhost:18081
cookie="$tmp/maintenance-cookie"
status() {
    # Respect the maintenance ingress's bounded request rate.
    sleep .4
    curl -sS -b "$cookie" -c "$cookie" -o "$tmp/body" -w '%{http_code}' "$@"
}
csrf_get() { sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' "$tmp/body" | head -1; }
check() { if [[ "$1" != "$2" ]]; then echo "Expected HTTP $2, got $1" >&2; exit 1; fi; }
check "$(status "$base/")" 200
grep -q 'Administrator sign-in' "$tmp/body"
! grep -q 'version 0 needs an upgrade' "$tmp/body"
csrf=$(csrf_get)
test -n "$csrf"
for path in /admin/ /api/create.php /testalias /report.php /admin/moderation.php /admin/reports.php /opt/phurl/migration-ui.php /includes/config.php; do
    check "$(status "$base$path")" 503
done
check "$(status -H 'Host: external.example.invalid' "$base/")" 421
check "$(status -H 'Origin: https://external.example.invalid' "$base/")" 403
check "$(status -d 'action=login&uname=testadmin&password=ci-strong-test-password-only' "$base/")" 403
check "$(status --data-urlencode "csrf=$csrf" -d 'action=apply&password=ci-strong-test-password-only&backup=yes&offline=yes&adopt=yes&current_version=0&target_version=3' "$base/")" 403
check "$(status --data-urlencode "csrf=$csrf" -d 'action=login&uname=plain-user&password=ci-inert-plain-user-only' "$base/")" 403
check "$(status "$base/")" 200
csrf=$(csrf_get)
check "$(status --data-urlencode "csrf=$csrf" -d 'action=login&uname=testadmin&password=ci-strong-test-password-only' "$base/")" 303
check "$(status "$base/")" 200
csrf=$(csrf_get)
grep -q 'version 0 needs an upgrade to 3' "$tmp/body"
grep -q 'Run pending migrations' "$tmp/body"
apply='action=apply&backup=yes&offline=yes&adopt=yes&current_version=0&target_version=3'
check "$(status -d "$apply&password=ci-strong-test-password-only" "$base/")" 403
check "$(status --data-urlencode "csrf=$csrf" -d 'action=apply&offline=yes&adopt=yes&current_version=0&target_version=3&password=ci-strong-test-password-only' "$base/")" 400
check "$(status --data-urlencode "csrf=$csrf" -d 'action=apply&backup=yes&offline=yes&current_version=0&target_version=3&password=ci-strong-test-password-only' "$base/")" 400
check "$(status --data-urlencode "csrf=$csrf" -d "$apply&password=incorrect-password" "$base/")" 403
# Stale target version must not authorize a migration.
check "$(status --data-urlencode "csrf=$csrf" -d 'action=apply&backup=yes&offline=yes&adopt=yes&current_version=0&target_version=2&password=ci-strong-test-password-only' "$base/")" 409
test "$(root_sql -N -B phurl3 -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='phurl3' AND TABLE_NAME='phurl_schema_migrations'")" = 0
# Explicitly authorized apply, no GET or startup DDL.
check "$(status --data-urlencode "csrf=$csrf" -d "$apply&password=ci-strong-test-password-only" "$base/")" 303
check "$(status "$base/")" 200
grep -q 'Migration completed and the schema check passed' "$tmp/body"
grep -q 'Database schema version 3 is current' "$tmp/body"
! grep -q 'Run pending migrations' "$tmp/body"
csrf=$(csrf_get)
check "$(status --data-urlencode "csrf=$csrf" -d "$apply&password=ci-strong-test-password-only" "$base/")" 409
history() { root_sql -N -B phurl3 -e "SELECT GROUP_CONCAT(CONCAT(version,':',name) ORDER BY version) FROM phurl_schema_migrations"; }
target_history='1:baseline-phurl-ng,2:link-moderation-events,3:abuse-report-queue'
test "$(history)" = "$target_history"
test "$(root_sql -N -B phurl3 -e 'SELECT COUNT(*) FROM phurl_link_moderation')" = 0
test "$(root_sql -N -B phurl3 -e 'SELECT COUNT(*) FROM phurl_abuse_reports')" = 0
echo 'Explicit private UI v0 to v3 completed; exact history and empty additive tables verified.'
root_sql -N -B phurl3 -e "SELECT SHA2(CONCAT_WS('|',id,uname,email,password,apiKey,type,suspended),256) FROM phurl_users ORDER BY id" > "$tmp/users-after"
cmp "$tmp/users-before" "$tmp/users-after"
test "$(root_sql -N -B phurl3 -e "SELECT url FROM phurl_urls WHERE code='testcode'")" = 'https://synthetic.example.invalid/'
test "$(root_sql -N -B phurl3 -e "SELECT clicks FROM phurl_stats WHERE alias='testcode'")" = 3
# Exercise independent, recognized v1 and v2 historical databases through the
# same real HTTP entry point (normal writers remain stopped). Only the
# disposable fixture is rewound; no live operator schema is ever changed.
candidate_project_is_owned "$project" "$owner"
root_sql phurl3 -e 'DROP TABLE phurl_abuse_reports,phurl_link_moderation; DELETE FROM phurl_schema_migrations WHERE version>=2'
verify_backup 1
check "$(status "$base/")" 200
grep -q 'version 1 needs an upgrade to 3' "$tmp/body"
! grep -q 'name="adopt"' "$tmp/body"
csrf=$(csrf_get)
apply='action=apply&backup=yes&offline=yes&current_version=1&target_version=3'
check "$(status --data-urlencode "csrf=$csrf" -d "$apply&password=ci-strong-test-password-only" "$base/")" 303
check "$(status "$base/")" 200
grep -q 'Database schema version 3 is current' "$tmp/body"
test "$(history)" = "$target_history"
test "$(root_sql -N -B phurl3 -e 'SELECT COUNT(*) FROM phurl_link_moderation')" = 0
test "$(root_sql -N -B phurl3 -e 'SELECT COUNT(*) FROM phurl_abuse_reports')" = 0
echo 'Explicit private UI v1 to v3 completed.'
# v2 contains real historical moderation evidence; v3 has not yet been created.
root_sql phurl3 <<'SQL'
INSERT INTO phurl_link_moderation (link_id,actor_id,action,reason,occurred_at)
SELECT u.id,a.id,'quarantine','maintenance-v2-quarantine','2025-01-02 03:04:05'
FROM phurl_urls u CROSS JOIN phurl_users a WHERE u.code='testcode' AND a.uname='testadmin';
DROP TABLE phurl_abuse_reports;
DELETE FROM phurl_schema_migrations WHERE version=3;
SQL
test "$(root_sql -N -B phurl3 -e 'SELECT COUNT(*) FROM phurl_link_moderation')" = 1
root_sql -N -B phurl3 -e 'SELECT * FROM phurl_link_moderation ORDER BY event_id' > "$tmp/moderation-before"
verify_backup 2
check "$(status "$base/")" 200
grep -q 'version 2 needs an upgrade to 3' "$tmp/body"
csrf=$(csrf_get)
apply='action=apply&backup=yes&offline=yes&current_version=2&target_version=3'
check "$(status --data-urlencode "csrf=$csrf" -d "$apply&password=ci-strong-test-password-only" "$base/")" 303
check "$(status "$base/")" 200
grep -q 'Database schema version 3 is current' "$tmp/body"
test "$(history)" = "$target_history"
root_sql -N -B phurl3 -e 'SELECT * FROM phurl_link_moderation ORDER BY event_id' > "$tmp/moderation-after"
cmp "$tmp/moderation-before" "$tmp/moderation-after"
test "$(root_sql -N -B phurl3 -e 'SELECT COUNT(*) FROM phurl_abuse_reports')" = 0
echo 'Explicit private UI v2 to v3 completed; existing moderation evidence unchanged.'
# Reports exist only after v3. Verify current-state idempotence and restore
# preserves full report review/resolution and original moderation evidence.
root_sql phurl3 <<'SQL'
INSERT INTO phurl_abuse_reports (link_id,category,details,created_at,status,reviewed_by,reviewed_at,review_reason,resolved_by,resolved_at,resolve_reason)
SELECT u.id,'other','maintenance-v3-report','2025-01-03 03:04:05','resolved',a.id,'2025-01-04 03:04:05','fixture review',a.id,'2025-01-05 03:04:05','fixture resolution'
FROM phurl_urls u CROSS JOIN phurl_users a WHERE u.code='testcode' AND a.uname='testadmin';
SQL
test "$(root_sql -N -B phurl3 -e 'SELECT COUNT(*) FROM phurl_abuse_reports')" = 1
root_sql -N -B phurl3 -e 'SELECT * FROM phurl_abuse_reports ORDER BY report_id' > "$tmp/report-before"
verify_backup 3
root_sql -N -B phurl_migration_restore_3 -e 'SELECT * FROM phurl_link_moderation ORDER BY event_id' > "$tmp/moderation-restored"
root_sql -N -B phurl_migration_restore_3 -e 'SELECT * FROM phurl_abuse_reports ORDER BY report_id' > "$tmp/report-restored"
cmp "$tmp/moderation-before" "$tmp/moderation-restored"
cmp "$tmp/report-before" "$tmp/report-restored"
csrf=$(csrf_get)
check "$(status --data-urlencode "csrf=$csrf" -d "$apply&password=ci-strong-test-password-only" "$base/")" 409
# Nonempty unstamped v3 history is a refusal, not silently adopted.
root_sql phurl3 -e 'DELETE FROM phurl_schema_migrations WHERE version=3'
check "$(status "$base/")" 503
grep -q 'Schema check refused' "$tmp/body"
test "$(root_sql -N -B phurl3 -e 'SELECT MAX(version) FROM phurl_schema_migrations')" = 2
root_sql -N -B phurl3 -e 'SELECT * FROM phurl_abuse_reports ORDER BY report_id' > "$tmp/report-after"
cmp "$tmp/report-before" "$tmp/report-after"
root_sql phurl3 -e "INSERT INTO phurl_schema_migrations (version,name) VALUES (3,'abuse-report-queue')"
# Unfamiliar history and drift are refused before rendering the UI.
root_sql phurl3 -e 'UPDATE phurl_schema_migrations SET version=99 WHERE version=3'
check "$(status "$base/")" 503
grep -q 'Schema check refused' "$tmp/body"
! grep -q '99' "$tmp/body"
root_sql phurl3 -e 'UPDATE phurl_schema_migrations SET version=3 WHERE version=99'
root_sql phurl3 -e 'ALTER TABLE phurl_urls ADD COLUMN fixture_drift INT NULL'
check "$(status "$base/")" 503
grep -q 'Schema check refused' "$tmp/body"
root_sql phurl3 -e 'ALTER TABLE phurl_urls DROP COLUMN fixture_drift'
# Suspending the authenticated administrator invalidates the maintenance session.
root_sql phurl3 -e "UPDATE phurl_users SET suspended='1' WHERE uname='testadmin'"
check "$(status "$base/")" 200
grep -q 'Administrator sign-in' "$tmp/body"
! grep -q 'Database schema version' "$tmp/body"
root_sql phurl3 -e "UPDATE phurl_users SET suspended='0' WHERE uname='testadmin'"
"${maint_comp[@]}" stop web app
"${maint_comp[@]}" rm -f web app
root_sql -e "DROP USER 'phurl_upgrade_fixture'@'%'"
"${base_comp[@]}" up -d --no-build --no-deps --wait app web
"${base_comp[@]}" exec -T app php /opt/phurl/migrate.php --check
curl -fsS "$normal/" > "$tmp/normal-home"
grep -q 'Shorten' "$tmp/normal-home"
test "$(curl -sS -o /dev/null -w '%{http_code}' "$normal/testalias")" = 404
curl -fsS -c "$tmp/normal-post-cookie" "$normal/admin/login.php" > "$tmp/normal-post-login"
csrf=$(normal_csrf "$tmp/normal-post-login")
test -n "$csrf"
test "$(curl -sS -b "$tmp/normal-post-cookie" -c "$tmp/normal-post-cookie" -o /dev/null -w '%{http_code}' --data-urlencode "csrf=$csrf" -d 'form=login&uname=testadmin&password=ci-strong-test-password-only' "$normal/admin/login.php")" = 302
curl -fsS -b "$tmp/normal-post-cookie" "$normal/admin/reports.php?status=resolved" > "$tmp/normal-post-reports"
grep -q 'maintenance-v3-report' "$tmp/normal-post-reports"
grep -q 'fixture review' "$tmp/normal-post-reports"
grep -q 'fixture resolution' "$tmp/normal-post-reports"
root_sql -N -B phurl3 -e 'SELECT * FROM phurl_link_moderation ORDER BY event_id' > "$tmp/moderation-final"
root_sql -N -B phurl3 -e 'SELECT * FROM phurl_abuse_reports ORDER BY report_id' > "$tmp/report-final"
cmp "$tmp/moderation-before" "$tmp/moderation-final"
cmp "$tmp/report-before" "$tmp/report-final"
echo 'Maintenance UI: blocked normal FPM/routes, admin+fresh auth and CSRF, backup/provenance confirmation, v0/v1/v2 to v3, nonempty partial/unknown/drift refusal, full audit restore and return to normal runtime passed.'

#!/usr/bin/env bash
set -euo pipefail

# This test intentionally creates and drops only synthetic CI tables.
# Do not point it at an application or operator database.
test "${PHURL_MIGRATION_FIXTURE:-}" = 1
test "${PHURL_DB_HOST:-}" = 127.0.0.1
test "${PHURL_DB_NAME:-}" = phurl_migration_ci
test "${PHURL_DB_USER:-}" = phurl_test
test "${PHURL_DB_PASSWORD:-}" = ci-migration-only
test "${PHURL_DB_PREFIX:-phurl_}" = phurl_
test -z "${PHURL_DB_PASSWORD_FILE:-}"
export MYSQL_PWD="$PHURL_DB_PASSWORD"

db() { mysql -h "$PHURL_DB_HOST" -u "$PHURL_DB_USER" "$PHURL_DB_NAME" "$@"; }
assert_status() {
  local expected="$1"; shift
  local actual=0
  "$@" || actual=$?
  if [[ "$actual" != "$expected" ]]; then
    printf 'Expected status %s, got %s\n' "$expected" "$actual" >&2
    exit 1
  fi
}
metadata_exists() { db --batch --skip-column-names -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='phurl_schema_migrations'"; }
snapshot() {
  # Digest every application row, not just links; never print token/password values.
  db --batch --raw --skip-column-names <<'SQL' | sha256sum | cut -d ' ' -f1
SELECT 'api'; SELECT * FROM phurl_api ORDER BY apiKey;
SELECT 'options'; SELECT * FROM phurl_options ORDER BY 1;
SELECT 'passReset'; SELECT * FROM phurl_passReset ORDER BY uId;
SELECT 'session'; SELECT * FROM phurl_session ORDER BY id;
SELECT 'settings'; SELECT * FROM phurl_settings ORDER BY last_number;
SELECT 'stats'; SELECT * FROM phurl_stats ORDER BY alias,country;
SELECT 'urls'; SELECT * FROM phurl_urls ORDER BY id;
SELECT 'users'; SELECT * FROM phurl_users ORDER BY id;
SELECT 'auth_attempts'; SELECT * FROM phurl_auth_attempts ORDER BY bucket;
SQL
}

# Unsupported, empty DB must fail closed and not initialize anything.
assert_status 1 php scripts/migrate.php --apply --adopt-unversioned
test "$(metadata_exists)" = 0

# Previous supported version shape and synthetic data. Provision a real
# administrator with an Argon2id credential, then insert synthetic retained rows.
db < tests/fixtures/schema-v0.sql
printf '%s\n' 'ci-strong-test-password-only' | php scripts/create-admin.php
db <<'SQL'
SET @owner = (SELECT apiKey FROM phurl_users WHERE uname='testadmin');
UPDATE phurl_users SET api_token_hash=REPEAT('a',64) WHERE uname='testadmin';
INSERT INTO phurl_urls (id,url,code,alias,expire_date,password,ip,api) VALUES
 (101,'https://example.invalid/','Code1','example',NULL,'synthetic-protected-hash','',@owner),
 (102,'','Gone1','reserved',NULL,'','','');
INSERT INTO phurl_stats (alias,country,clicks) VALUES ('Code1','RegionA',7);
INSERT INTO phurl_session (session,uId,ip,time) VALUES (REPEAT('b',64),2,'127.0.0.1',10000);
INSERT INTO phurl_passReset (uId,temp_pass,create_time,ip,hash) VALUES (2,'synthetic-reset','2025-01-01','127.0.0.1',REPEAT('c',64));
INSERT INTO phurl_api (apiKey,time,remain) VALUES (@owner,10000,12);
INSERT INTO phurl_auth_attempts (bucket,expires,attempts) VALUES (REPEAT('d',64),10000,3);
UPDATE phurl_settings SET last_number=777;
SQL
before=$(snapshot)
assert_status 2 php scripts/migrate.php --check
test "$(metadata_exists)" = 0
assert_status 1 php scripts/migrate.php --apply
test "$(metadata_exists)" = 0
test "$(snapshot)" = "$before"

# Drift (lost unique code index) refuses adoption, no metadata created.
db -e "ALTER TABLE phurl_urls DROP INDEX code"
assert_status 1 php scripts/migrate.php --apply --adopt-unversioned
test "$(metadata_exists)" = 0
db -e "ALTER TABLE phurl_urls ADD UNIQUE KEY code (code)"
assert_status 0 php scripts/migrate.php --apply --adopt-unversioned
test "$(snapshot)" = "$before"
test "$(db --batch --skip-column-names -e 'SELECT MAX(version) FROM phurl_schema_migrations')" = 3
assert_status 0 php scripts/migrate.php --check
assert_status 0 php scripts/migrate.php --apply
test "$(snapshot)" = "$before"

# Simulate interruption immediately after CREATE TABLE and before stamping.
db -e "DROP TABLE phurl_abuse_reports,phurl_link_moderation; DELETE FROM phurl_schema_migrations"
assert_status 2 php scripts/migrate.php --check
assert_status 0 php scripts/migrate.php --apply --adopt-unversioned
test "$(snapshot)" = "$before"

# A version-1 installation migrates without --adopt; interrupted DDL resumes.
db -e "DROP TABLE phurl_abuse_reports,phurl_link_moderation; DELETE FROM phurl_schema_migrations WHERE version>=2"
assert_status 2 php scripts/migrate.php --check
assert_status 0 php scripts/migrate.php --apply
test "$(snapshot)" = "$before"
db -e "DROP TABLE phurl_abuse_reports; DELETE FROM phurl_schema_migrations WHERE version>=2"
assert_status 2 php scripts/migrate.php --check
assert_status 0 php scripts/migrate.php --apply
db -e "INSERT INTO phurl_link_moderation (link_id,actor_id,action,reason,occurred_at) VALUES (101,2,'quarantine','synthetic reason',UTC_TIMESTAMP())"
assert_status 0 php scripts/migrate.php --apply
test "$(db --batch --skip-column-names -e 'SELECT COUNT(*) FROM phurl_link_moderation')" = 1
test "$(snapshot)" = "$before"

# Upgrade a previously versioned v2 installation and retain event history.
db -e "DROP TABLE phurl_abuse_reports; DELETE FROM phurl_schema_migrations WHERE version=3"
assert_status 2 php scripts/migrate.php --check
assert_status 0 php scripts/migrate.php --apply
test "$(db --batch --skip-column-names -e 'SELECT COUNT(*) FROM phurl_link_moderation')" = 1
db -e "DELETE FROM phurl_schema_migrations WHERE version=3"
assert_status 2 php scripts/migrate.php --check
assert_status 0 php scripts/migrate.php --apply
db -e "INSERT INTO phurl_abuse_reports (link_id,category,details,created_at) VALUES (101,'other','synthetic report',UTC_TIMESTAMP())"
assert_status 0 php scripts/migrate.php --apply
test "$(db --batch --skip-column-names -e 'SELECT COUNT(*) FROM phurl_abuse_reports')" = 1
db -e "DELETE FROM phurl_schema_migrations WHERE version=3"
assert_status 1 php scripts/migrate.php --check
assert_status 1 php scripts/migrate.php --apply
test "$(db --batch --skip-column-names -e 'SELECT COUNT(*) FROM phurl_abuse_reports')" = 1
db -e "INSERT INTO phurl_schema_migrations (version,name) VALUES (3,'abuse-report-queue')"
test "$(snapshot)" = "$before"
# Refuse a newer version or a schema mismatch despite a current stamp.
db -e "UPDATE phurl_schema_migrations SET version=4 WHERE version=3"
assert_status 1 php scripts/migrate.php --check
assert_status 1 php scripts/migrate.php --apply
test "$(db --batch --skip-column-names -e 'SELECT MAX(version) FROM phurl_schema_migrations')" = 4
db -e "UPDATE phurl_schema_migrations SET version=3 WHERE version=4; ALTER TABLE phurl_users DROP INDEX api_token_hash"
assert_status 1 php scripts/migrate.php --check
db -e "ALTER TABLE phurl_users ADD UNIQUE KEY api_token_hash (api_token_hash)"
test "$(snapshot)" = "$before"

# Fresh installation carries exactly the same current schema version.
db -e "DROP TABLE phurl_abuse_reports,phurl_link_moderation,phurl_schema_migrations,phurl_api,phurl_options,phurl_passReset,phurl_session,phurl_settings,phurl_stats,phurl_urls,phurl_users,phurl_auth_attempts"
db < phurl3db.sql
assert_status 0 php scripts/migrate.php --check
assert_status 0 php scripts/migrate.php --apply
test "$(db --batch --skip-column-names -e 'SELECT MAX(version) FROM phurl_schema_migrations')" = 3
printf '%s\n' 'ci-strong-test-password-only' | php scripts/create-admin.php
test "$(db --batch --skip-column-names -e "SELECT COUNT(*) FROM phurl_users WHERE uname='testadmin'")" = 1
echo 'Synthetic retained and fresh schema migration, refusal and restart tests passed.'

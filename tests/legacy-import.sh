#!/usr/bin/env bash
set -euo pipefail
# Disposable CI database only. Never point this test at a retained volume.
test "${PHURL_LEGACY_IMPORT_FIXTURE:-}" = 1
test "${PHURL_DB_HOST:-}" = 127.0.0.1
test "${PHURL_DB_NAME:-}" = phurl_legacy_import_ci
test "${PHURL_DB_USER:-}" = phurl_test
test "${PHURL_DB_PASSWORD:-}" = ci-legacy-import-only
test "${PHURL_DB_PREFIX:-phurl_}" = phurl_
test -z "${PHURL_DB_PASSWORD_FILE:-}"
export MYSQL_PWD="$PHURL_DB_PASSWORD"
db(){ mysql --batch --raw --skip-column-names -h "$PHURL_DB_HOST" -u "$PHURL_DB_USER" "$PHURL_DB_NAME" "$@"; }
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
snapshot(){ db -e 'SELECT * FROM phurl_urls ORDER BY id; SELECT * FROM phurl_users ORDER BY id; SELECT * FROM phurl_options ORDER BY 1; SELECT * FROM phurl_settings;' | sha256sum | cut -d' ' -f1; }
expect(){ local want="$1"; shift; local actual=0; "$@" || actual=$?; test "$actual" = "$want"; }
import(){ php scripts/import-legacy-242.php "$@"; }
db < phurl3db.sql
printf '%s\n' 'ci-strong-test-password-only' | php scripts/create-admin.php
# Synthetic tables mirror the published 2.4.2 MyISAM schema (no old executable application).
db <<'SQL'
CREATE TABLE fixture_242_settings(last_number BIGINT UNSIGNED NOT NULL DEFAULT 0, KEY(last_number)) ENGINE=MyISAM;
CREATE TABLE fixture_242_urls (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 url TEXT CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
 code VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
 alias VARCHAR(40) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
 date_added DATETIME NOT NULL, UNIQUE KEY(code), KEY(alias)
) ENGINE=MyISAM;
INSERT INTO fixture_242_settings VALUES (777);
INSERT INTO fixture_242_urls (id,url,code,alias,date_added) VALUES
 (1,'https://example.invalid/one?x=a%20b','Legacy1','old-link','2010-10-29 12:34:56'),
 (2,'https://example.invalid/two','legacy1','','2010-10-30 00:00:00');
INSERT INTO phurl_urls (url,code,alias,expire_date,password,ip,api) VALUES ('','Tomb','reserved-old',NULL,'','','');
SQL
db -e "SELECT JSON_OBJECT('format','phurl-2.4.2-data-v1','last_number',last_number,'site_title','Historical fixture') FROM fixture_242_settings; SELECT JSON_OBJECT('id',id,'url',url,'code',code,'alias',alias,'date_added',DATE_FORMAT(date_added,'%Y-%m-%d %H:%i:%s')) FROM fixture_242_urls ORDER BY id;" > "$tmp/export.ndjson"
before=$(snapshot)
expect 1 env PHURL_DB_HOST="bad host" php scripts/import-legacy-242.php --check --owner=testadmin < "$tmp/export.ndjson"
expect 1 env PHURL_DB_PASSWORD_FILE="$tmp/unused" php scripts/import-legacy-242.php --apply --owner=testadmin < "$tmp/export.ndjson"
test "$(snapshot)" = "$before"
expect 0 import --check --owner=testadmin --legacy-settings < "$tmp/export.ndjson"
test "$(snapshot)" = "$before"
expect 1 import --apply --owner=missing < "$tmp/export.ndjson"
test "$(snapshot)" = "$before"
expect 0 import --apply --owner=testadmin --legacy-settings < "$tmp/export.ndjson"
test "$(db -e "SELECT COUNT(*) FROM phurl_urls u JOIN phurl_users a ON u.api=a.apiKey WHERE a.uname='testadmin' AND u.code IN ('Legacy1','legacy1') AND u.password='' AND u.expire_date IS NULL AND u.ip=''")" = 2
test "$(db -e "SELECT date_added FROM phurl_urls WHERE BINARY code='Legacy1'")" = '2010-10-29 12:34:56'
test "$(db -e "SELECT alias FROM phurl_urls WHERE BINARY code='Legacy1'")" = old-link
test "$(db -e "SELECT value FROM phurl_options WHERE \`option\`='site_title'")" = 'Historical fixture'
test "$(db -e "SELECT value FROM phurl_options WHERE \`option\`='shortcode_type'")" = c
test "$(db -e "SELECT value FROM phurl_options WHERE \`option\`='site_url'")" = https://short.example
test "$(db -e 'SELECT last_number FROM phurl_settings')" -ge 777
# A subsequent batch imports URLs but leaves settings intact without the explicit flag.
next_code=$(php -r 'require "includes/config.php"; require "includes/functions.php"; echo generate_code(900);')
{ printf '%s\n' '{"format":"phurl-2.4.2-data-v1","last_number":900,"site_title":"Do not apply"}'; printf '{"id":9,"url":"https://example.invalid/next","code":"%s","alias":"","date_added":"2010-11-02 00:00:00"}\n' "$next_code"; } > "$tmp/next.ndjson"
expect 0 import --apply --owner=testadmin < "$tmp/next.ndjson"
test "$(db -e 'SELECT last_number FROM phurl_settings')" -gt 900
test "$(db -e "SELECT value FROM phurl_options WHERE \`option\`='site_title'")" = 'Historical fixture'
test "$(db -e "SELECT value FROM phurl_options WHERE \`option\`='shortcode_type'")" = c
after=$(snapshot)
expect 1 import --apply --owner=testadmin < "$tmp/export.ndjson"
test "$(snapshot)" = "$after"
# Preflight catches cross-namespace collisions, incl. deleted aliases, before insertion.
cat > "$tmp/collision.ndjson" <<'EOF'
{"format":"phurl-2.4.2-data-v1","last_number":800}
{"id":3,"url":"https://example.invalid/new","code":"fresh-code","alias":"","date_added":"2010-10-31 00:00:00"}
{"id":4,"url":"https://example.invalid/collision","code":"reserved-old","alias":"","date_added":"2010-10-31 00:00:00"}
EOF
expect 1 import --apply --owner=testadmin < "$tmp/collision.ndjson"
test "$(snapshot)" = "$after"
for bad in 'javascript:alert(1)' 'https://short.example/' 'ftp://example.invalid/'; do
  { printf '%s\n' '{"format":"phurl-2.4.2-data-v1","last_number":1}'; printf '{"id":5,"url":"%s","code":"bad-dest","alias":"","date_added":"2010-10-31 00:00:00"}\n' "$bad"; } > "$tmp/bad.ndjson"
  expect 1 import --apply --owner=testadmin < "$tmp/bad.ndjson"
  test "$(snapshot)" = "$after"
done
cat > "$tmp/zero.ndjson" <<'EOF'
{"format":"phurl-2.4.2-data-v1","last_number":1}
{"id":6,"url":"https://example.invalid/date","code":"zero-date","alias":"","date_added":"0000-00-00 00:00:00"}
EOF
expect 1 import --apply --owner=testadmin < "$tmp/zero.ndjson"
test "$(snapshot)" = "$after"
cat > "$tmp/duplicate.ndjson" <<'EOF'
{"format":"phurl-2.4.2-data-v1","last_number":1}
{"id":7,"url":"https://example.invalid/one","code":"new-one","alias":"new-two","date_added":"2010-11-01 00:00:00"}
{"id":8,"url":"https://example.invalid/two","code":"new-two","alias":"","date_added":"2010-11-01 00:00:00"}
EOF
expect 1 import --apply --owner=testadmin < "$tmp/duplicate.ndjson"
test "$(snapshot)" = "$after"
# Native redirect test: no external destination is followed.
php -S 127.0.0.1:18082 scripts/router.php > "$tmp/server.log" 2>&1 &
pid=$!; trap 'kill "$pid" 2>/dev/null || true; rm -rf "$tmp"' EXIT
for i in {1..20}; do curl -fsS http://127.0.0.1:18082/ > /dev/null && break; sleep 1; done
curl -sSI http://127.0.0.1:18082/old-link | grep -qi '^Location: https://example.invalid/one?x=a%20b'
curl -sSI http://127.0.0.1:18082/legacy1 | grep -qi '^Location: https://example.invalid/two'
test "$(curl -sS -o /dev/null -w '%{http_code}' http://127.0.0.1:18082/reserved-old)" = 404
echo '2.4.2 synthetic export, dry-run, atomic import, retained settings, redirects and collision refusal passed.'

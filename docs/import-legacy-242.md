# Importing historical Phurl 2.4.2 data

This CLI supports a bounded, **data-only** migration from the archived
2.4.2 tables, not an in-place upgrade of an obsolete PHP installation.
It preserves existing short-link codes, aliases, destinations and valid
historical timestamps. New database IDs are allocated and all imported
links belong to one explicitly selected, active Phurl-ng account.
No legacy passwords, session/API keys, executable PHP config, SQL dump
statements, or server secrets are accepted.

## Prepare an isolated export

Stop writes to the old installation and take a consistent backup of its
MyISAM tables. Restore/export the source using an isolated supported
MariaDB instance with a read-only database account. Never run the old
PHP installer or source code on a public server. Use the actual original
table prefix; the 2.4.2 default was `phurl_`.

For example, from that read-only restored snapshot, using a private
owner-only MariaDB client configuration (no password on the command line):

```sh
umask 077
mysql --defaults-extra-file=/private/legacy-readonly.cnf --batch --raw --skip-column-names legacy_snapshot <<'SQL' > export.ndjson
SELECT JSON_OBJECT('format','phurl-2.4.2-data-v1','last_number',last_number)
FROM phurl_settings;
SELECT JSON_OBJECT('id',id,'url',url,'code',code,'alias',alias,
                   'date_added',DATE_FORMAT(date_added,'%Y-%m-%d %H:%i:%s'))
FROM phurl_urls ORDER BY id;
SQL
```

Use a consistent source encoding with the modern export client. The first
line must be exactly one metadata object, then one JSON object per link.
The first line may include an optional, manually supplied
`"site_title":"Historical site title"` string from the old site's
configuration (read the config as text, never execute it or copy its
passwords). The source site URL is intentionally not adopted: configure
the destination's HTTPS origin with the normal installer. The optional
`--legacy-settings` flag restores the old site title and consecutive
short-code default, never enables anonymous access.

Example format (synthetic):

```json
{"format":"phurl-2.4.2-data-v1","last_number":123,"site_title":"Example shortener"}
{"id":1,"url":"https://example.invalid/page","code":"Old1","alias":"old-page","date_added":"2010-10-29 12:34:56"}
```

Each batch supports 1–10,000 links and up to 32 MiB. Large exports can be
split into independent complete batches with a copy of the same metadata;
validate them against an isolated restored target in sequence first. Keep
the export private: link destinations may contain sensitive data.

## Dry run and apply

Create a modern target database and a new administrator using the normal
secure procedure. Choose an active account to own the imported links.
Use a target account with appropriate metadata/trigger visibility, or have the DBA verify that target application tables have no triggers before applying.
Stop public traffic and all other application writers. Back up and verify
restore of the **target** database, then rehearse on a separate restored
copy first. If using schema versioning, run its documented preflight.

Native PHP (run from a trusted checkout, with its target DB configuration):

```sh
php scripts/import-legacy-242.php --check --owner=exampleadmin < export.ndjson
php scripts/import-legacy-242.php --apply --owner=exampleadmin < export.ndjson
```

Containerized checkout (the utility is mounted read-only into a one-off
app container; no public ports, no source data copied into the image):

```sh
docker compose run --rm -T --no-deps \
  -v "$PWD/scripts/import-legacy-242.php:/opt/phurl/import-legacy-242.php:ro" \
  app php /opt/phurl/import-legacy-242.php --check --owner=exampleadmin < export.ndjson
```

After verifying the dry run and backup, change `--check` to `--apply`
to commit the import. Add `--legacy-settings` to both operations only if
you want to copy the site title and consecutive default. The legacy next
sequence is always considered; the importer never moves the existing
sequence backwards. There is no automatic or silent import.

The importer accepts only the current supported destination/alias policy.
It rejects reserved/ambiguous aliases (including a trailing hyphen
reserved for the statistics route), duplicate legacy IDs, cross-code/alias
collisions within the input or existing links/tombstones, unsupported
schemes, invalid dates including the old zero date, and self-links pointing
to the new shortener. It does not silently rename a public link, overwrite
existing data or convert uncertain dates. Correct the export offline or
exclude those rows explicitly after reviewing which old URLs would no
longer work. Historical DATETIME values had no timezone metadata: convert
them offline if necessary before import; the retained values are treated
as UTC in Phurl-ng.

A nonzero exit is a refusal. The check rolls back without writes; the
apply creates the complete batch transactionally, or rolls it back on
error. A repeated import refuses existing identifiers rather than
duplicating/reassigning them. Test the resulting redirects, owner search,
new shortening and reserved aliases in the isolated environment before
restoring service. Restore the pre-import backup if a committed batch
needs to be undone. Never rerun initialization SQL against populated
volumes.

# Backup and restore CI rehearsal

The **Backup and restore rehearsal** workflow runs only synthetic data in two
separate disposable Compose projects with distinct volumes and loopback ports.
It builds one exact app/DB image pair, starts a fresh source, creates fixture
links and an administrator, stops source application writes, then makes a
MariaDB logical dump with `--single-transaction --skip-lock-tables`. A temporary
private client config reads the synthetic mounted database password, so no
password is passed on the command line. Dump files remain private, are not
uploaded or printed, and are removed on cleanup.

A separate fresh destination volume from the same DB image accepts the dump.
The test compares complete ordered, comment-free source and restored schema/data
dumps before starting app traffic, verifies the image IDs and distinct volumes,
and exercises login, retained API bearer token, click counts, ordinary and
password-protected redirects, expired links, deleted aliases and non-reuse.
When the versioned migration CLI is part of the tested candidate, it checks
the source and restored schema versions too.

This is a **test**, not a production restore utility. The script refuses to run
outside its explicit GitHub Actions fixture guard and never touches a preexisting
Compose project or secrets directory. Its volume removal is limited to the two
disposable projects. For real backups, stop writes or use a consistent MariaDB
backup mechanism, store encrypted/protected backup copies separately, record
the matching application/DB revisions, rehearse a verified restore in an
isolated environment and verify credentials, ownership, links and moderation
before changing traffic. Never run the destructive test cleanup against a
production installation. A successful logical restore of this synthetic database
does not prove historical import compatibility, restore time for large
databases or recovery of external configuration/secrets.

# Release-specific dev.10 to dev.11 upgrade and rollback rehearsal

This is an isolated test for #57, not a deployment tool or approval to
upgrade an existing site. The **Released dev.10 to dev.11 upgrade rehearsal**
workflow exercises both native supported architectures using the immutable
previous released source commit
`2e4bd950aa79ec2caadc5f068408d29db2f64137` (tag `v0.1.0-dev.10`) and
the combined dev.11 candidate
`3085b1b4a9784ad08f812f095e9a54d7cab6254f`. The script verifies the tag
and the application versions, builds the actual prior and candidate app/web
sources, and records their resulting image IDs. It explicitly checks all five
built image architectures against the native CI matrix before running them.
The previous release's
database runtime is rebuilt from its matching source and retained across the
app upgrade. Since the Dockerfiles update packages at build time, this
qualifies these source revisions with their newly built images; it does not
establish byte-identical reproduction of previously distributed images.

The workflow creates two explicitly owned, unique disposable Compose
projects, separate database volumes and loopback HTTP ports. It verifies
the previous runtime's v1 schema, creates real synthetic fixtures through
the normal application routes (login, shortening, click counts, protected,
expired and permanently reserved deleted aliases, bearer authentication),
stops writes, makes and verifies a complete logical backup on the separate
recovery volume, and confirms that a candidate read-only check and normal
startup refusal do not mutate the v1 snapshot.

It then explicitly applies pending migrations with the candidate CLI,
verifies the same original database volume and matching v1–v3 history,
compares complete ordered dumps of every pre-existing application table,
and proves repeat migration makes no additional changes. Real application
requests verify retained login, bearer token, statistics and link behavior
plus newly available moderation and abuse reports on the upgraded database.

For rollback, candidate traffic is stopped and the complete pre-upgrade
snapshot is reverified against the independent recovery volume. Only the
matching previous app/web/database runtime starts on that volume, and the
same retained user workflows are rechecked. The old runtime never starts
against the v3 database. This rehearsal models restoration of the exact
pre-upgrade state; later v3 changes, including moderation events, would
require explicit operator reconciliation and cannot be silently discarded.

The script refuses to run outside its explicit hosted CI guard, checks
project names and ownership before any destructive cleanup, uses private
temporary synthetic secrets and dumps, and does not upload raw data.
The workflow is deliberately release-specific, not a path-filtered required
check for arbitrary PRs. For the next release, update the two reviewed
immutable commits and version/schema expectations, then rerun and record
the evidence. A new combined candidate requires fresh qualification.
Historical qualification: the earlier candidate
`102d14bf5b053b69b2866edde655b2d8fbf43199` passed the full isolated source-based upgrade and rollback on both
architectures in [run 52089851264](https://github.com/hcuk94/phurl-ng/actions/runs/52089851264)
(PR head `6ca29fc07cf4a483da560a50a61cb7de2347a0f0`). This evidence is retained
for that revision only.

Previous candidate qualification (27 December 2026): the exact pinned
candidate `bd186617d6c46e149653f26825201ff1b50eee2e` passed all ten hosted PR
workflows at rehearsal head `7734fc36439605f8a6e9c4e373c7b441cbdcb0cc`.
The [native AMD64 job](https://github.com/hcuk94/phurl-ng/actions/runs/52103981262/job/161111251380)
and [native ARM64 job](https://github.com/hcuk94/phurl-ng/actions/runs/52103981262/job/161111250935)
both passed the exact-source rehearsal, including independent verified v1
restore, unchanged read-only preflight, retained-volume v1–v3 migration,
pre-existing table equality and repeat-apply idempotency, retained/new
application behavior and rollback to the verified independent v1 volume.
These links describe the earlier rehearsal head, before explicit image
architecture assertions. The subsequently refined rehearsal head
`f02fb80dee875c1a60a3f04eaa9b3873208565ab` also passed all ten workflows
against that same previous candidate, including all five architecture checks
on [AMD64](https://github.com/hcuk94/phurl-ng/actions/runs/52305783451/job/161763654784)
and [ARM64](https://github.com/hcuk94/phurl-ng/actions/runs/52305783451/job/161763654368).
Neither run qualifies the new frozen source `3085b1b4a9784ad08f812f095e9a54d7cab6254f`.
Fresh qualification is required for this pin; record its exact rehearsal head
and native job evidence in #195 and #57 after both jobs complete.

The other migration, maintenance UI, security and same-version backup/restore
workflows still run independently.

No production data, release tag, package publication, or deployment is
involved. Follow [schema lifecycle](schema-migrations.md) and
[deployment](deployment.md) for actual operator preflight, recovery and
rollback planning. Real installation-specific rehearsal remains required.

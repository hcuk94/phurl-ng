# Account deletion: impact preview and mutation contract

Issue [#85](https://github.com/hcuk94/phurl-ng/issues/85), post-dev.11 incremental design. This document is not an authorization to delete an existing account or run a production migration.

## Settled behaviour

Retire every retained link owned by the account, including expired, password
protected and quarantined links. Keep the original row, numeric ID, generated
code and custom alias permanently reserved. Clear its destination, credentials,
ownership and personal metadata; remove its aggregate clicks by immutable code.
Never transfer links to guest ID 1, another account, or reuse identifiers.
Erase the account and invalidate its sessions, reset grants and API access.
Re-registration of the same email/username creates independent ownership.
Reversible suspension remains distinct.

## Increment 1: a read-only service

`includes/account-deletion-impact.php` is an internal, read-only query. No HTTP
route, settings control, destructive form, database migration or deletion is
included. Its actor ID must come from the authenticated browser session. It
rechecks actor/target existence, active actor status, self-or-current-admin scope
and the reserved account guard in one database statement. It counts all
non-tombstoned links, even expired/protected/quarantined links; these are links
that would be retired, not necessarily currently reachable. The result
contains only three fields: affected link count, whether the target is the last
active administrator at that instant, and whether legacy ownership matching is
ambiguous. Missing/unauthorized/unavailable returns null, never a zero count.

The preview uses a bounded MariaDB statement because current `urls.api` has
no owner index. It compares existing collated ownership (used by the normal
owned-link list) with byte-exact matching. A divergence identifies legacy
ownership ambiguity, not permission to delete a fuzzy key match or silently
ignore those links. Before destructive work, reconcile any affected legacy
fixture and select one canonical ownership contract consistently across all
web/API actions. Return blocked/unavailable to the UI on this condition or
timeout. Do not disclose owner keys or destinations.

Unit and database fixtures are synthetic and rolled back. CI runs the helper
against the isolated provisioned MariaDB in both PHP matrix jobs and the
supported container. Development and Nginx HTTP allowlists must continue to
return 404 for direct access to the internal file. No preview page is exposed:
the subsequent UI increment can integrate it once the approach is reviewed.

## Subsequent increments: transactional invariants and rollout

1. **Unify the mutation boundary first.** Inventory the account creation,
   login, registration, reset, credential issuance/rotation, role/suspension,
   CLI bootstrap, link create/edit/delete, moderation, and click-record paths.
   Existing administrator role mutation locks actor/target rows ordered by ID;
   it is not a shared guard for account deletion. In particular, current
   browser and API identity resolution is separate from link allocation,
   and click resolution is separate from counters. Authentication or lookup
   before a write is not proof the actor is still authorized at write time.
   Establish an explicit common lock protocol and write invariants, benchmark
   contention in MariaDB, and test parallel operations before writing deletion.
2. **Design and qualify a numbered migration.** An owner index, stable
   privileged-operation guard, and minimal private deletion audit event may
   be required. Coordinate with #36 analytics visibility and #177 MFA; do
   not reserve the next schema number until concurrent migrations are agreed.
   Retain historical numeric IDs in moderation/report records; display deleted
   actor/owner without dereferencing missing PII. Document data retention, and
   do not add a destructive cascade of moderation or report history.
3. **Proposed lock protocol** (to be reviewed and qualified; not implemented
   here): transaction begins; acquire a single stable guard for all changes to
   active-admin membership (creation, demotion, suspension/reactivation,
   bootstrap, deletion); lock all actor/target account rows in immutable
   numeric ID order; freshly verify authentication/authorization and
   last-admin count after acquiring these locks; lock affected link rows in
   ID order and only then dependent stats/reset/session/audit rows. Other
   writers must obey the same applicable lock ordering. No transaction may
   acquire the guard after account/link locks. Ensure the same immutable
   ownership key is checked at link allocation/edit and click liveness is
   checked under the link lock before recording a click. Test lock timeouts,
   deadlock retry only where a known pre-commit rollback occurred, and bounds
   for accounts with many links. Refuse to execute an unbounded transaction.
   Independent reviewers must confirm actual lock acquisition on MariaDB
   rather than rely on query order alone.
4. **UI and confirmation.** Self flow derives target from server-verified
   session; administrator flow can only target another real account (self uses
   My Account). Non-destructive preview is GET/no-store and escaped; show
   current impact count and explicitly state irreversible link retirement.
   Action requires same-origin POST, CSRF, explicit confirmation, fresh
   authentication of the acting user and MFA step-up when required by #177,
   plus a short-lived server-bound preview reflecting exact actor/target/
   material scope. Changed scope must require another preview. Block reserved,
   invalid, missing, stale, ambiguous, and last-admin cases. Do **not** treat
   this preview service's count or Boolean as authorization or as a substitute
   for the locking/revalidation in step 3.
5. **Mutation.** Retire owned links and clear the ownership/destination/secret
   fields, remove their statistics, revoke account sessions/reset/API grants
   and future MFA/identity bindings, delete account and add restricted minimal
   audit in one transaction. Preserve numeric actor references and unresolved
   reports. Verify postconditions before commit. Clear the current PHP session
   only after confirmed commit. No partial mutation, resurrection, identifier
   recycling, owner transfer or unrelated-user changes. A failed commit with
   uncertain outcome must be reconciled, not blindly retried.
6. **Production readiness.** Test native PHP and real HTTPS browser flows,
   simultaneous admin changes, account/login/reset/API/link creation/edit/
   deletion, quarantine and click writes; verify rollback after an injected
   transactional failure and retained aliases after subsequent registration.
   Qualify fresh and prior schema, interrupted migration, upgrade/restore,
   supported runtime, strong reauthentication, and documented deletion-
   reconciliation following restore. A pre-deletion backup can resurrect
   accounts/tokens/links; keep protected minimum deletion-reconciliation
   evidence outside the restored dataset according to operator policy and
   reapply it before reopening service. Do not deploy until reviewed.

The initial read-only snapshot deliberately has no lock, write path, secrets,
or schema change. All steps after it remain unfinished until implemented and
independently qualified.

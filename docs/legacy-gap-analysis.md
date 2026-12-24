# Phurl 2.4.2 compatibility and recovery plan

Reference: [Phurl 2.4.2, Google Code Archive](https://code.google.com/archive/p/phurl/downloads),
uploaded 29 October 2010. The 9,653-byte archive was verified against the
published SHA-1 `92c323c402bbc7e17ba3e64c8c3954145373e195`; its SHA-256 is
`6911d93330d46d8962cc330d7b5993c60091c53486b68fb46a316b74f86d4172`.
The stable archive carries the original [BSD licence and copyright notice](Phurl-2.4.2-LICENSE.txt).
This notice records the historical release's licence, not a new licence
declaration for unrelated files or contributions to the later development branch.

The original 3.0 development history remains the basis of Phurl-ng. The
comparison is to the published release source, not an attempt to run or
copy its obsolete database/authentication implementation.

| Feature in 2.4.2 | 3.0 / maintenance baseline | Recovery or deliberate difference |
| --- | --- | --- |
| Exact code/custom alias search and literal long-URL substring search | Missing from the link listing | Restored in PR #4: parameterized, owner-scoped search and site-admin scope. |
| 25-row administration pages with previous/next | Only first 25 records displayed | Restored in PR #4: deterministic pagination and retained filters. |
| Delete shortened URLs from admin | Missing | Restored in PR #4: authenticated, CSRF-protected confirmed deletion; scrub destination/owner/stats while retaining code and alias as a tombstone against reassignment. |
| Generated consecutive codes and optional custom alias | Consecutive/configurable random modes and custom aliases, but 3.0 UI radio choices not honored | Restored in PR #6: per-request choices without changing configured default. |
| Reuse existing short URL for the same destination when no different custom alias is requested | Always creates a new code | Restored in PR #6 only for the same authenticated owner and eligible unprotected, unexpired links; never disclose another user's link or silently reuse anonymous records. |
| Browser bookmarklets, with or without custom alias | Legacy asset disabled; no safe equivalent | Restored in PR #8: bookmarklet-assisted form prefill without GET-based state mutation or target URLs in server logs. |
| Mailto and several other legacy URL schemes | Explicit HTTP(S)-only safety boundary | Compatibility: HTTP(S) by default; an operator may opt into `PHURL_ALLOW_MAILTO=1` for a single plain ASCII mailbox. No escaped bytes, headers, multiple recipients, subject or body. FTP/FTPS, news, mms, rtmp/rtmpt, e2dk/ed2k and arbitrary handlers remain unsupported: browser support is inconsistent, and invoking arbitrary external clients is not a safe URL-shortener default. |
| Version notification in admin | Removed unsafe remote HTTP lookup | Replaced by the Phurl-ng SemVer/GitHub Releases checker: explicit administrator request, fixed verified HTTPS origin and cached result. |
| Web installation wizard with generated credentials/config | Replaced by container setup and private CLI initialization | Preserve secure operator setup; do not revive the web wizard that stored plaintext credentials and generated PHP source. |
| 2.4.2 SQL schema and historical URLs | New schema supports multiple accounts, API keys, expiry and stats | The [data-only migration CLI](import-legacy-242.md) preflights a bounded 2.4.2 export, preserves supported codes/aliases/timestamps under an explicit active owner and uses transactional application. No old credentials or executable config/SQL are imported. |
| 301 redirects and unknown alias returned home | HTTP 302/no-store and 404 for absent/expired aliases | Deliberately retain reversible, uncached redirects and explicit missing-link status; evaluate legacy direct redirect endpoint only if migration evidence requires it. |

Additional 3.0 capabilities, such as account ownership, protected links,
expiry, statistics and API authentication, remain supported. Restore
features in small reviewed changes with regression tests; never undo
the security boundaries just to reproduce unsafe historical behavior.

## Interface parity audit

The archived 2.4.2 release has a public shortening form and result, two
bookmarklets, a linked site title, a single administrator sign-in, and an
administrator search/listing/delete/pagination view. The modern theme retains
those workflows: labelled native form fields and an explicit custom-alias
option; a shortening result and copyable short URL; safe fragment bookmarklet
prefill; linked site title; responsive login and user registration; scoped
search, table headings, filtered paging and confirmed deletion. The 3.0
account/expiry/password/statistics views are later additions, not missing
2.4.2 features. The historical installer is intentionally replaced by secure
container and CLI setup; the admin version notification is replaced by the
explicit GitHub Releases action. Redirect status and missing/expired URL
behavior remain deliberately uncached and safer. Responsive polishing beyond
these original workflows is a separate modernization task.

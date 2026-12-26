# Private development-preview walkthrough

Use this rehearsal to demonstrate a reviewed Phurl-ng development preview, not
a live customer service. [Production release sign-off](https://github.com/hcuk94/phurl-ng/issues/57)
is separate. Do not expose a preview publicly or use real customer URLs,
credentials, analytics, historic databases or mail/reputation services.

This guide describes the untagged, reviewed master snapshot with `VERSION`
`0.1.0-dev.10` at commit
[`728be4b5`](https://github.com/hcuk94/phurl-ng/commit/728be4b5881fbc8bd6684460a8ea9d0eaeb297a1),
including schema versions 1–3, reversible link quarantine and the manual
abuse-report queue. The existing `v0.1.0-dev.10` tag points to the older
[`2e4bd950`](https://github.com/hcuk94/phurl-ng/commit/2e4bd950aa79ec2caadc5f068408d29db2f64137)
commit, not this tested snapshot. Do not assume that tag contains these features.
Eight push workflows were green on `728be4b5`, including
[security](https://github.com/hcuk94/phurl-ng/actions/runs/51907418458)
and [native supported runtime qualification](https://github.com/hcuk94/phurl-ng/actions/runs/51907418474).
The operator still needs to rehearse the private stack.

## Prepare and rehearse

- Pick a specific commit or preview tag whose **exact** CI and security results
  have been reviewed. Record `git rev-parse HEAD`, `cat VERSION`, the
  [Actions run links](https://github.com/hcuk94/phurl-ng/actions), and the
  image IDs used in the rehearsal. Do not pull newer code in the middle of a
  demonstration. A green PR is not proof that a different merged revision
  is green.
- Follow the [expanded local quickstart](deployment.md#expanded-local-quickstart)
  on a trusted test machine. Use a fresh checkout, independent secrets and a
  distinct Compose project. For example, set
  `demo_project="phurl-preview-$(date +%s)"` in Bash, ensure that name has no
  existing containers or volumes, and add `-p "$demo_project"` to **every**
  Compose command in the quickstart and this rehearsal. Use an unused local
  port, private TLS proxy and trusted local hostname; keep both listeners
  loopback-only. Confirm the browser's TLS chain, not a certificate-warning
  bypass. Do not reuse or remove another project's volumes.
- Keep anonymous shortening and registration disabled (the default) and
  leave optional mail, country attribution and destination reputation off
  unless intentionally rehearsing them. For an offline-friendly review,
  set `PHURL_RELEASE_CHECK=0` before building/starting the app; this disables
  the optional outbound release check. Images and locked dependencies must
  already have been built/obtained as described in the deployment guide.
- Bootstrap a disposable administrator as in the quickstart. Sign in before
  screen sharing; do not display credentials, tokens, configuration secrets
  or private browser sessions. Use a separate clean/incognito browser
  profile for the signed-out visitor.
- Check `docker compose -p "$demo_project" ps`, verify the private HTTPS
  homepage, and rehearse every step below against this exact stack. A
  separate synthetic landing page on another trusted local HTTPS origin can
  be used as the destination for a live browser redirect, if already set up
  and verified; otherwise use the reserved example hostname below and inspect
  the redirect without following it.

## Six-minute product walkthrough

| Step | Action | What to verify/show |
| --- | --- | --- |
| 1. Access | In the signed-out browser, open the shortener; return to the already signed-in account. | Guests can follow active links, but cannot create links under the default policy. The account sees the shortening form. |
| 2. Shorten | Enter `https://destination.example.invalid/preview`, expand **Shortening options**, select a custom alias such as `walkthrough-public`, then **Shorten**. Choose a new alias if repeating. | The result displays both URLs and a character-count comparison; **Copy** copies the short URL or selects it if clipboard access is denied. |
| 3. Redirect and analytics | Use the local-only curl commands below, then open **View Stats** or add a trailing `-` to the short path. Refresh stats after the requests. | HTTP 302 to the exact destination; the HEAD adds no clicks, three successful GETs add three. The local chart and map render, and Unknown is expected for clicks while country attribution is disabled. |
| 4. Protected link | Create a different synthetic link, `walkthrough-protected`, with a new 12–512-byte private test password and future UTC expiry in **Optional link protection** before shortening. Open its short URL and stats path signed out, without entering the password. Show owner stats and its expiry from the signed-in profile. | Visitor gets a password challenge; protected stats are owner-only. The owner can change or remove expiry and protection. An expired, undeleted link can be recovered with Edit expiry in My URLs. Never imply protection encrypts the stored destination. |
| 5. Appearance and administration | Toggle dark mode and switch to a narrow browser window. In **My Account → My URLs**, find the test alias, inspect its stats and demonstrate deletion only if using a sacrificial alias. Show the site's administrator-only management pages from the disposable administrator profile. | Search and responsive UI; deletion is confirmed and the deleted alias remains reserved. The administrative URL listing can expose protected link destinations to administrators. Do not change live roles or data. |
| 6. Abuse and integrations | Show the optional synthetic abuse workflow below, if rehearsed. Explain the configured local DNS-host denylist and account/guest/instance rate limits; show **Developer** and the [API guide](api.md) without displaying a secret. | Manual reports and reversible administrator moderation are separate. Local policy blocks configured DNS hosts, not arbitrary malicious content or automatic phishing detection. Bearer API supports creation and stats, not full CRUD. |

### Deterministic click example

Use a freshly created, unprotected alias and the trusted private HTTPS origin
from your test deployment. Configure curl's CA trust as in the deployment
guide, including `--cacert /path/to/test-ca.pem` if required. Do **not**
follow the redirects or use `-k`.

```bash
origin='https://short.example.invalid'
alias='walkthrough-public'
# First check the owner's initial count; it should be zero on a fresh link.
curl -q --noproxy '*' --silent --show-error --head "$origin/$alias"
for _ in 1 2 3; do
  curl -q --noproxy '*' --silent --show-error --output /dev/null \
    --write-out '%{http_code} %{redirect_url}\n' "$origin/$alias"
done
```

Expect HEAD and all three GETs to return 302 and the chosen synthetic
destination, without making a request to that destination. The count should
increase by three, assuming no other requests and an unsaturated analytics
write budget. Counts are aggregates, not unique visitors; do not label them
as people. If geography is enabled, follow the
[offline country attribution guide](country-attribution.md) and explain
that the data is an estimate, not a live visitor location. Do not pretend
a synthetic map is real analytics.

See [API and browser behavior](api.md), [rate limits](rate-limits.md) and
[local destination policy](local-reputation.md) for exact boundaries and
configuration. Do not open external link destinations from a review screen.

### Optional abuse workflow (allow extra time)

Use a separate fresh, active, unprotected synthetic alias such as
`walkthrough-abuse` with a reserved `.invalid` destination. Never follow the
resulting redirect or report a real link. Prepare and rehearse these steps in
the disposable stack, then repeat with a new alias when presenting:

1. Signed out, choose **Report a short link** in the footer (`/report.php`).
   Enter only the short code or alias, choose **Other safety concern / appeal**,
   optionally enter `Synthetic demonstration only`, and select **Submit report**.
   The confirmation is neutral; the report does not itself change access.
2. In the administrator profile, open **Site Administration → Abuse reports**
   (`/admin/reports.php`), locate the report in **Pending**, enter a synthetic
   reason, tick **Confirm** and choose **Mark reviewed**.
3. In **Link moderation** (`/admin/moderation.php`), find the same alias,
   enter a synthetic reason, confirm and select **Quarantine link**. Reuse the
   HEAD command above with this alias: expect 404, without following redirects.
   Public redirects and stats are unavailable while quarantined; the owner,
   expiry, password and existing click count are retained.
4. Enter a separate reason, confirm **Reactivate link**, and repeat HEAD:
   expect 302 to its exact synthetic destination if otherwise eligible. In
   **Abuse reports → Reviewed**, enter a synthetic resolution reason, confirm
   and choose **Resolve report**. Show the recorded actor, UTC time and
   reason in the audit histories, not personal information.

Reports are manually reviewed, not proof of abuse or an automatic takedown.
The [operator security guide](operator-security.md) explains the bounds;
[report maintenance](abuse-report-maintenance.md) describes explicit operator
archive/prune, not an automatic deletion or a live-demo task. Do not execute
maintenance, change privileges or visit a reported destination in the demo.

## Go/no-go and fallback

Before the walkthrough, confirm the exact candidate has green relevant
PHP, HTTP/browser, migration, backup/restore, concurrency and supported
container security checks. Inspect actual findings rather than treating
a successful upload as a clean scan. Confirm local login, shortening,
the public redirect, password challenge, copy, stats and signed-out
restrictions. Rehearse optional functionality independently and omit it
if not verified.

If any core step fails, do not improvise a code update, expose the test site
or relax security controls. Use a previously verified isolated candidate
or screenshots captured in the same successful rehearsal, identify the
revision shown, and clearly label any fallback. If necessary, present the
current test evidence and roadmap instead of a broken demonstration.

The following features are outside the reviewed snapshot above; do not
include them in this walkthrough unless a newer exact revision is qualified:
[local QR generation](https://github.com/hcuk94/phurl-ng/pull/143),
[automatic reputation checks](https://github.com/hcuk94/phurl-ng/issues/30),
[further public escalation and appeals improvements](https://github.com/hcuk94/phurl-ng/issues/32),
[independent analytics privacy](https://github.com/hcuk94/phurl-ng/issues/36),
[expanded link-management API](https://github.com/hcuk94/phurl-ng/issues/107),
[private administrator migration UI](https://github.com/hcuk94/phurl-ng/pull/142),
[synthetic redirect benchmark](https://github.com/hcuk94/phurl-ng/pull/160),
[offline candidate packaging](https://github.com/hcuk94/phurl-ng/pull/161),
and [registry distribution](https://github.com/hcuk94/phurl-ng/issues/39).
The benchmark is an isolated diagnostic, not evidence of sustained live
traffic capacity or an SLA. The packaging proposal is not a published release.
A demo alone is not production qualification: governance, release artifact
integrity, migrations, backup/restore and supported deployment sign-off still
require the review described in [release readiness](https://github.com/hcuk94/phurl-ng/issues/57).

When finished, stop only the confirmed disposable demo project with
`docker compose -p "$demo_project" down` (without `-v`), remove its
temporary browser profiles and revoke/discard its disposable credentials
appropriately; retain the exact-revision rehearsal record without secrets. Never use live accounts
or share the preview on a public hostname.

# Local destination reputation policy

Phurl supports an optional operator-maintained DNS host denylist as a first
layer of destination screening. It does not automatically detect phishing,
prove that a permitted address is safe, visit a destination, resolve DNS, or
send URLs to a third party.

Set the app environment variable `PHURL_REPUTATION_DENY_HOSTS` to a comma-separated
list of ASCII DNS hostnames. For Docker Compose, for example:

```sh
PHURL_REPUTATION_DENY_HOSTS=blocked.example.invalid,other.invalid docker compose up -d --no-deps --force-recreate app
```

For persistent deployment, define it in the Compose environment or your
deployment configuration; recreate/restart the app to apply changes. The
empty/unset value disables this optional policy and preserves existing
behavior. Limit the configuration to 256 entries and 16,384 bytes. DNS names
must be ASCII (use the Punycode DNS name for an internationalized domain),
without protocol, credentials, port, path, wildcard or IP literal. Uppercase,
one trailing dot and surrounding ordinary spaces are normalized. A rule
matches that host and its subdomains, not an unrelated hostname that happens
to contain the same text. A malformed nonempty configuration fails closed;
review and correct it before serving links again. Ambiguous web hostnames
cannot be evaluated and are rejected while the denylist is active.

Create requests rejected by the policy receive HTTP 403 / API error 12.
Unavailable checks receive HTTP 503 / API error 13. The errors do not display
the submitted URL. Already-stored blocked links return a neutral 404 when
resolved, including protected and statistics routes, without recording a click.
Their records and aliases remain intact; authorized users can still see/delete
them in the management listing. Removing the matching rule restores existing
links subject to normal validity, expiry and access checks.

Canonical IP address literals, non-web schemes, destination content and
redirect chains are not evaluated against this DNS-host list. A permitted
verdict means only that the local policy did not block the address; it is not
a safe-browsing verdict. A remote or regularly refreshed reputation provider,
caching/rechecks, persisted moderation/review decisions, and review workflows
remain separate work under issue #30.

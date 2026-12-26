# Optional application-local country attribution

Country counts are off by default. Enable them using an operator-supplied
read-only country MMDB. Phurl performs the lookup itself: neither a reverse
proxy nor a proprietary hosting/CDN service is required, and no runtime
network lookup is performed. Existing historic aggregates remain unchanged.
This feature stores country estimates, not a person's location.

## Direct or proxied deployment

1. Obtain a supported database such as [DB-IP IP to Country Lite](https://db-ip.com/db/download/ip-to-country-lite)
   (CC BY 4.0; monthly updates) or [GeoLite2 Country](https://dev.maxmind.com/geoip/docs/databases/city-and-country/)
   (account and licence requirements apply). Use the provider's published
   checksum when offered. Keep the database current and comply with its
   terms. Phurl does not download databases automatically.
2. On a native installation, run `composer install --no-dev --no-interaction --no-scripts --no-plugins`
   from the source checkout. The maintained MaxMind DB Reader is already
   installed from the lock file in the official app container, outside the
   document root. Set up a private database directory outside the document
   root, readable by the app but not modifiable by it.
3. Configure the application:
   ```dotenv
   PHURL_COUNTRY_SOURCE=local_mmdb
   PHURL_COUNTRY_DB=/opt/phurl/geo/country.mmdb
   ```
   For containers, pass these variables and mount the database directory
   read-only. For example, a separate local Compose override:
   ```yaml
   services:
     app:
       volumes:
         - ./geo:/opt/phurl/geo:ro
   ```
   A native install can use any absolute local path outside the public
   document root instead. Ensure the file is readable and no larger than
   256 MiB. Recreate only the app container; no schema change is required.

With no additional configuration, Phurl uses the immediate connection address
(`REMOTE_ADDR`) and ignores all forwarding and country headers. Private,
reserved, unmatched or invalid addresses count as Unknown.

### Optional standard proxy headers

If the application sits behind a reverse proxy, it may see the proxy's
address instead of the visitor's address. Choose existing standard proxy
headers; do not implement GeoIP in the proxy. Configure the exact transport
peer addresses (not CIDRs/wildcards), e.g. these reserved example addresses:

```dotenv
PHURL_COUNTRY_TRUSTED_PEERS=192.0.2.10,2001:db8::10
PHURL_COUNTRY_CLIENT_HEADER=x-forwarded-for
```

The default is X-Forwarded-For; the proxy must either overwrite it or append
the actual connecting address. Phurl walks from right to left and uses the
first nontrusted address. If a deployment has multiple hops, explicitly
identify each trusted hop or use an existing single-address header set by
your trusted ingress: `x-real-ip` or, for authenticated CDN ingress only,
`cf-connecting-ip`. These single-address values must be overwritten by a
trusted edge and cannot be arbitrary incoming client headers. Restrict the
origin's ingress; never trust all clients or a shared NAT address. An invalid
peer list, missing header, malformed chain or unresolved lookup returns
Unknown. No changes to quota identity are made; geographic estimates are
not security identities. Don't use them to make access decisions.

### Compatibility option

Deployments already using the older `offline_proxy` mode can retain it:
only a valid country code in X-Phurl-Country from exact configured immediate
transport peers is accepted. This optional compatibility mode is no longer
the recommended setup; it is never required for normal application use.

## Data handling

Only coarse country code (or Unknown) and aggregate count are recorded.
The redirect remains HTTP 302; HEAD requests do not increment the count.
No raw address, city, coordinates, provider response, per-visit timestamp or
fingerprint is added to analytics. Missing, corrupt or unreadable databases
do not block redirects. The public map retains the top-five scope; full coarse
country counts are owner-only. Review web-server access logging separately.
Existing Unknown clicks cannot be assigned countries retrospectively.

The operator decides whether to enable estimation, documents the privacy
implications and respects provider licences. Static attribution links appear
on the stats page for [DB-IP](https://db-ip.com/) and [MaxMind](https://www.maxmind.com/).

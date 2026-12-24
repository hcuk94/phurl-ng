# Optional offline country attribution
Country counts are off by default. For deployments that already use a
reverse proxy, the proxy can perform the IP-to-country lookup locally with an
operator-supplied MMDB database. Phurl receives only a coarse country code;
it does not need a GeoIP API key or database copy, and does not read visitor
IP headers or visitor identities for this feature. No visitor address is stored in analytics.
This is an estimate about a network connection, not a person's location.
Existing historical records are unchanged and unknown visits still count.

## Configure a trusted local lookup
1. Obtain a supported offline country MMDB, such as
   [DB-IP IP to Country Lite](https://db-ip.com/db/download/ip-to-country-lite)
   (CC BY 4.0, monthly updates) or
   [MaxMind GeoLite2 Country](https://dev.maxmind.com/geoip/docs/databases/city-and-country/)
   (account and licence requirements apply). Use the provider's published
   checksum when available, keep it current, and respect its terms. Phurl
   does not distribute, automatically download or update these databases.
2. Configure a maintained compatible local reader on **your existing
   ingress**. For example, the
   [Nginx GeoIP2 module](https://github.com/leev/ngx_http_geoip2_module)
   supports a local MMDB, with both IPv4 and IPv6. An illustrative Nginx
   fragment (not a full site configuration):

   ```nginx
   # In the http context, using a local verified country MMDB.
   geoip2 /etc/geoip/country.mmdb {
       $phurl_country country iso_code;
   }
   # In the existing Phurl proxy location, replace any client-supplied header:
   proxy_set_header X-Phurl-Country $phurl_country;
   ```

   Use the genuine visitor address at that boundary. If another trusted
   edge proxy is in front, configure its exact trusted source ranges and
   overwritten client-IP header at the ingress; never trust an arbitrary
   X-Forwarded-For value. Configure no default country on lookup failure.
   Empty, invalid and unknown values should stay unknown. Review ingress
   access logging separately and test both successful and missing results.
3. Restrict the app listener to the exact ingress addresses (or private
   network). The address Phurl receives as REMOTE_ADDR must uniquely identify
   the actual immediate transport peer; do not use mod_remoteip or other
   application-side rewriting of that variable with this feature. If NAT
   makes different clients appear as the same peer, do not enable it.
   After verifying the peer addresses, set the app environment, e.g.

   ```dotenv
   PHURL_COUNTRY_SOURCE=offline_proxy
   PHURL_COUNTRY_TRUSTED_PEERS=192.0.2.10,2001:db8::10
   ```

   These are reserved documentation addresses; replace with your exact
   ingress peer addresses. The list is bounded to 16 individual IPv4/IPv6
   addresses, **not CIDRs or wildcards**. Any invalid entry invalidates the
   complete list. The app accepts a single valid uppercase ISO country code
   (or XK) only from a listed transport peer, not from any other incoming
   request; comma-joined duplicate headers, malformed values and missing
   headers count as Unknown. This optional mode is not intended for direct
   origin access. Recreate only the app container using the normal operator
   process; no schema migration is needed.

The app trusts the configured ingress to use an offline lookup and overwrite
the header. It cannot prove how a proxy obtained a value. Do not send visitor
addresses to third-party services for this feature. Verify the direct origin is
unreachable from the internet, and that an untrusted request carrying a
forged header cannot alter the country. If any condition cannot be verified,
leave the feature disabled. DNS/CDN changes and custom provider support are
out of scope for this implementation.

## Data handling and attribution
Country codes use the ISO 3166-1 alpha-2 assignments (plus XK); the static
list is based on the Debian iso-codes 3166-1 data.

The stored analytics remain an alias, country code/Unknown and aggregate
count; the redirect remains HTTP 302, and HEAD does not increment the count.
No IP, city, coordinates, provider response, per-visit timestamp or browser
fingerprint is added to the analytics table. The public map retains the
existing top-five exposure; full coarse country counts remain owner-only.
The operator remains responsible for deciding whether to enable country
estimation, documenting it, retaining aggregates/backups appropriately, and
respecting data-provider terms. The stats view includes static attribution
links for the supported optional datasets, including
[DB-IP](https://db-ip.com/) and [MaxMind](https://www.maxmind.com/).
Attribution is retained even if the feature is subsequently disabled.

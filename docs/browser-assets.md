# First-party browser assets

The Phurl application pages are intended to render without contacting any
other web origin. Keep every runtime font, stylesheet, script, icon, image,
chart and map needed for the UI in the repository or a deterministic,
versioned build artifact. Do not use a CDN, remote font service, analytics
script, map tile server or runtime geography API.

Current assets:

- Each registered theme uses local CSS (shared default plus a local overlay)
  and the shared `includes/themes/default/phurl.js`. The application serves
  the styles and script at content-fingerprinted paths.
- Font stacks use installed system fonts; no font files are fetched. Existing
  graphics and flags are bundled PNG assets.
- The statistics map is server-rendered inline SVG using the committed
  `includes/data/world-countries.json` (177 Natural Earth geometries). The chart
  and map updates use the same-origin dynamic statistics endpoint, not a
  third-party mapping library. See [map data provenance](map-data.md).
- The supported FPM image packages all theme files and the map geometry;
  the Nginx image packages its local static files. The map JSON is not a public
  HTTP endpoint. This is exercised through the real HTTPS browser fixture.

An external link that a user deliberately follows (a short-link destination,
project credit or dataset attribution) is navigation, not an embedded
resource. Do not preload, preview, preconnect to, or fetch such destinations.
An optional server-side operator integration, such as checking for releases
or loading local offline country data, is separate from browser rendering.

When adding UI assets, record their licence and source provenance alongside
the distributed files, and keep the build reproducible (pinned inputs and
checksums if generated). Verify local packaging and update the supported
container routes if required. Preserve the existing historical notices.

## Regression checks

The real HTTPS browser tests in `tests/browser.mjs` audit literal resource attributes in all application PHP templates, CSS
URLs/imports, common JS network-loading calls and JS/CSS source-map directives, intercept every page request
before it is issued, and fail on unexpected resource origins (including
attempts blocked by the browser's Content Security Policy and markup
connection hints). The markup audit uses a single forward token scan for
resource tags and PHP-template blocks, avoiding ambiguous regex backtracking.
The disposable Chromium profile uses an independent deny-only proxy as
protection against external egress, not as complete loopback isolation:
Chromium can bypass proxies for loopback addresses, so the CDP request guard
checks the exact allowed origin (including port). No external test destination
is requested; short-link redirection uses a manual fetch.

The suite covers guest and signed-in pages, login/reset, account and developer
pages, administrator settings/URL/user lists, native and dynamic creation,
all three themes and empty, populated, and public statistics. It also checks
that the bundled geography and pie chart render and update, the fingerprinted
CSS/JS responses match their content, and the local graphic loads in the
supported runtime. The scan includes root PHP entry points, admin/API and shared includes/assets;
real request interception covers dynamic URLs that literal patterns cannot.
The native and supported Alpine CI workflows provide
the browser and container fixtures; no real user data is required.

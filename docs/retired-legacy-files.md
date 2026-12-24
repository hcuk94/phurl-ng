# Retired legacy files

The retired PHP and non-image paths were excluded by the native,
Nginx/PHP-FPM and comparison Apache HTTP allowlists and had no active
callers. Retired static images were unreferenced by the supported theme. The
historical repository and all original commit ancestry remain intact.

- `admin/old.index.php`: retired pre-account entry point, already a
  non-functional 410 stub; current administration remains unchanged.
- `includes/saltgen.php` and unused `generate_salt` wrapper: old random
  character generator and compatibility stub. Current password hashing and
  random token generation remain unchanged.
- `includes/geoip/download.php`, `includes/geoip/geoip.inc`, disabled
  `_ENABLE_GEO` block and `maxmind_geoip`: disabled historical unauthenticated
  downloader, old reader and dead branch. No runtime lookup or download is
  removed from current functionality. The modern offline country counts
  are independent. The removed reader's notice is preserved below.
- `includes/check_url.txt` and no-op `check_url`: an opaque historical
  response fixture and retired external-content hook; neither is used.
- `includes/isoregion.php`: unused historical name/code table; current
  local geography helpers and map data remain unchanged.
- `includes/style.css` and five root image assets (`bkmbg.png`,
  `close.png`, `form_bg.jpg`, `gradient.png`, `gradient_hover.png`):
  replaced by the supported theme; none is referenced by its templates,
  JavaScript or CSS. The original theme's active graphic, stylesheet,
  historic license and local map are retained. The historical flags set
  is intentionally retained for potential UI use and a separate asset
  attribution review; it is not represented as a current GeoIP dependency.

Current releases do not use these old routines. Do not restore obsolete
downloaders, secret-generators, public maintenance helpers or arbitrary
remote content lookups to obtain historical compatibility.

## Historical GeoIP reader notice (retained for attribution)

Copyright (C) 2007 MaxMind LLC

 This library is free software; you can redistribute it and/or
 modify it under the terms of the GNU Lesser General Public
 License as published by the Free Software Foundation; either
 version 2.1 of the License, or (at your option) any later version.

 This library is distributed in the hope that it will be useful,
 but WITHOUT ANY WARRANTY; without even the implied warranty of
 MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the GNU
 Lesser General Public License for more details.

 You should have received a copy of the GNU Lesser General Public
 License along with this library; if not, write to the Free Software
 Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA

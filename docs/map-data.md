# Local world map data

The small world map used in the statistics view is derived from the
[Natural Earth 1:110m admin-0 countries](https://www.naturalearthdata.com/downloads/110m-cultural-vectors/110m-admin-0-countries/)
data, version 5.1.1. Natural Earth releases raster and vector data into
the public domain under its [terms of use](https://www.naturalearthdata.com/about/terms-of-use/).
We retain only country name, country-code metadata and simplified projected
outline paths, not other thematic attributes.

Source: [tagged GeoJSON](https://github.com/nvkelso/natural-earth-vector/blob/v5.1.1/geojson/ne_110m_admin_0_countries.geojson)
SHA-256: `6866c877d39cba9c357620878839b336d569f8c662d3cfab4cb1dbe2d39c977f`.

To regenerate offline from those exact downloaded bytes:

```sh
node scripts/build-world-map.mjs /path/to/ne_110m_admin_0_countries.geojson > includes/data/world-countries.json
```

The map is illustrative, uses Natural Earth's de facto boundaries and
cannot represent every tiny territory at this scale. An unknown code or
a country without a mapped outline remains unplotted. There are no third-party
chart images, requests or tracking scripts. The figures use existing
aggregate country rows. Optional new country attribution is described in
[country attribution](country-attribution.md); it remains disabled by default. The owner receives all valid recorded country counts; a public
statistics view exposes only the same five listed regions as before.
The pie chart includes an explicit Other regions segment when necessary.

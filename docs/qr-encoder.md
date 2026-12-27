# Local QR codes

The creation result and statistics page can display a QR code of the already
visible short URL. Nothing is sent to a third party, and the original
destination and link password are never encoded. The browser loads the encoder
on demand from the same content-fingerprinted asset service as the themes.
When JavaScript or canvas is unavailable, the short URL remains available as
text; the copy control remains independent of QR generation.

The bundled `includes/themes/default/qrcode.js` is the unmodified MIT-licensed
JavaScript distribution of [qrcode-generator 2.0.4](https://www.npmjs.com/package/qrcode-generator/v/2.0.4)
by Kazuhiko Arase. Its full licence is in `includes/themes/default/qrcode-LICENSE.txt`.

- Upstream commit: `83b7e8fe3fddd3b0368dbafd6ce56995bd25e3c8`
- Upstream path: `js/dist/qrcode.js`
- Distributed file SHA-256: `79ec86f82856005b1c887905cfccfcfbec3821ca61c7fd5a952faa5f778f791c`
- npm package SHA-512 integrity: `sha512-mZSiP6RnbHl4xL2Ap5HfkjLnmxfKcPWpWe/c+5XxCuetEenqmNFf1FH/ftXPCtFG5/TDobjsjz6sSNL0Sr8Z9g==`

When updating, compare the published package integrity and exact file against
the pinned upstream source, retain the licence, review advisories, and run
the browser tests. No npm installation is required at runtime. The browser
tests compare the full RGBA matrix to a synthetic reference independently
decoded with jsQR 1.4.0 (test-only, not distributed).

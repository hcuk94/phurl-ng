# Licensing and attribution

Phurl-ng continues the historically distributed PHP Phurl project. The
maintainers have recorded the intended continuity of the New BSD
(BSD-3-Clause) licence used for Phurl 2.4.2, and their respective new
Phurl-ng contributions under BSD-3-Clause. See the [maintainer licensing
record](https://github.com/hcuk94/phurl-ng/issues/57), including the
[separate contributor confirmation](https://github.com/hcuk94/phurl-ng/issues/57#issuecomment-8196492909).
The [root licence](../LICENSE) records those grants. New contributions
should be made under BSD-3-Clause for material the contributor has the
right to license. This is not a blanket relicensing of earlier authors'
work, or a claim of ownership of third-party material.

## Original Phurl

Preserve the complete [original 2.4.2 notice](Phurl-2.4.2-LICENSE.txt)
verbatim, including the 2009 copyright of original author Hidayet Dogan
and the conditions and disclaimer. The historical [Google Code archive](https://code.google.com/archive/p/phurl/)
identifies Phurl as New BSD licensed. The later source retains its
historical Git ancestry and attribution. Earlier Phurl 1.1 was separately
published under GPLv2; this document does not change the terms of
that archive or other contributors' existing rights. See
[project history](project-history.md). Neither historical attribution nor
the name of any maintainer implies endorsement.

## Bundled source material

| Material | Licence and attribution |
| --- | --- |
| 247 historic PNG flags under `images/flags/` | Mark James's [famfamfam flag icons](https://github.com/markjames/famfamfam-flag-icons/tree/52560376b8aed5274e9fddb60991561b6c9cedf4/icons/png), public domain. The committed files match the upstream Git blobs. |
| `images/flags/unknown.png` and `includes/themes/default/enter-url-here.png` | Original graphics by Henry Cole, explicitly authorised for BSD-3-Clause distribution in the [asset confirmation](https://github.com/hcuk94/phurl-ng/issues/57#issuecomment-8159606077). |
| Local map outlines | Natural Earth 5.1.1, public domain; [provenance](map-data.md). |
| Local QR encoder | Kazuhiko Arase, qrcode-generator 2.0.4, MIT; retain the [full bundled licence](../includes/themes/default/qrcode-LICENSE.txt) and [provenance](qr-encoder.md). |
| Synthetic MaxMind test data | MaxMind, Inc., MIT; retain the [test-fixture licence](../tests/fixtures/maxmind-db-test-LICENSE.txt). |

## Source versus binary distributions

The source archive contains the committed files and notices above. It
does not include a third-party GeoIP country database. Treat any
operator-supplied database as separately licensed.

Dependencies installed or compiled during a supported container build
have their own terms. In particular:

- Composer locks [maxmind-db/reader v1.15.0](https://github.com/maxmind/MaxMind-DB-Reader-php/tree/135915ad1ce99520fccfebb8f4ce53cf848dcc78)
  under Apache-2.0; retain its upstream [licence](https://github.com/maxmind/MaxMind-DB-Reader-php/blob/135915ad1ce99520fccfebb8f4ce53cf848dcc78/LICENSE).
- The DB build uses [gosu](https://github.com/tianon/gosu/tree/29b939aa5bd4dc588af765b8248f6e39150d2565)
  (Apache-2.0), including the linked moby/sys/user v0.4.1 (Apache-2.0)
  and golang.org/x/sys v0.1.0; retain the applicable licence, patent and
  other required notice texts for these and the compiled Go runtime. The DB
  builder verifies the binary's pinned Go version and linked modules, collects
  exact licence and patent texts from that builder's module cache and toolchain,
  and installs them read-only under `/usr/share/doc/phurl-ng/compiled-gosu/`.
  The offline kit exports the same files from the qualified DB image, checks
  their pinned hashes and includes source attribution.

- The supported PHP-FPM image retains its exact PHP 8.4.29 source archive,
  verified against the pinned official image's SHA-256. The app build
  collects the upstream PHP, Zend, TSRM, FPM and bundled component licence,
  notice and patent files under `/usr/share/doc/phurl-ng/compiled-php/`.
  The offline kit verifies those texts and exports the same source archive
  from the qualified app image. A future PHP version requires refreshing
  the reviewed source hash and notice manifest together.

This list is a source inventory, not a complete binary-image licence
inventory or distribution approval. Before publishing built images or
offline image kits, review the exact image SBOMs and all applicable
base-image, package, compiled-dependency and project notices. Include the
required notices in accompanying distribution materials, verify them
against the exact artifacts, and follow [release guidance](releasing.md).
The source prerelease remains a development preview; supported binary
distribution and operator migration qualification are separate.

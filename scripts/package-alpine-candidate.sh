#!/usr/bin/env bash
# Export ONLY the exact, already qualified supported images from this CI job.
set -euo pipefail
source "$(dirname -- "${BASH_SOURCE[0]}")/candidate-fixture.sh"
candidate_require_ci
: "${RUNNER_TEMP:?Isolated runner required}" "${GITHUB_SHA:?Source revision required}" "${GITHUB_OUTPUT:?Step output required}"
case "$(uname -m):$CANDIDATE_ARCH" in x86_64:amd64|aarch64:arm64) ;; *) exit 2 ;; esac
[[ "$GITHUB_SHA" =~ ^[a-f0-9]{40}$ ]]
test "$(git rev-parse HEAD)" = "$GITHUB_SHA"
test ! -e secrets && test ! -L secrets
test ! -e .env && test ! -L .env
report="$RUNNER_TEMP/phurl-alpine-report"
test -s "$report/smoke.txt"
grep -Fxq "revision=$GITHUB_SHA" "$report/source.txt"
grep -Fxq "platform=linux/$CANDIDATE_ARCH" "$report/source.txt"
version=$(cat VERSION)
# Safe Docker-tag subset of SemVer, without build metadata. Leave room for the
# full source revision and architecture; nothing is published under this tag.
[[ "$version" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z-]+(\.[0-9A-Za-z-]+)*)?$ && ${#version} -le 70 ]]
suffix="$version-$GITHUB_SHA-$CANDIDATE_ARCH"
output="$RUNNER_TEMP/phurl-offline-candidate"
test ! -e "$output" && test ! -L "$output"
umask 077
bundle=$(mktemp -d "$RUNNER_TEMP/phurl-offline-stage.XXXXXXXX")
trap 'rm -rf -- "$bundle"' EXIT
mkdir "$bundle/evidence"

declare -A ids tags
for kind in app web db; do
  case "$kind" in
    app) local_tag=phurl-experimental-fpm:local ;;
    web) local_tag=phurl-experimental-nginx:local ;;
    db) local_tag=phurl-experimental-db:local ;;
  esac
  id=$(cat "$report/$kind.image-id")
  [[ "$id" =~ ^sha256:[a-f0-9]{64}$ ]]
  test "$(docker image inspect -f '{{.Id}}' "$local_tag")" = "$id"
  test "$(docker image inspect -f '{{.Os}}/{{.Architecture}}' "$id")" = "linux/$CANDIDATE_ARCH"
  test "$(docker image inspect -f '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$id")" = "$GITHUB_SHA"
  # Recheck retained policy evidence for the exact image, never rescan/rebuild.
  node scripts/security-gate.mjs trivy "$kind" "$report/$kind.trivy.json" .github/security-exceptions.json "$local_tag" "$id" "$CANDIDATE_ARCH"
  tag="phurl-offline-$kind:$suffix"
  if docker image inspect "$tag" >/dev/null 2>&1; then
    echo "Refusing to overwrite existing candidate tag: $tag" >&2
    exit 1
  fi
  docker image tag "$id" "$tag"
  test "$(docker image inspect -f '{{.Id}}' "$tag")" = "$id"
  ids[$kind]="$id"
  tags[$kind]="$tag"
  for ext in image-id packages.txt trivy.json sbom.cdx.json findings.json; do
    test -s "$report/$kind.$ext"
    cp -- "$report/$kind.$ext" "$bundle/evidence/"
  done
done
for name in source.txt smoke.txt runtime.txt trivy-version.txt; do
  test -s "$report/$name"
  cp -- "$report/$name" "$bundle/evidence/"
done
awk -F '\t' 'NR == 1 || $1 == "app" || $1 == "web" || $1 == "db"' "$report/sizes.tsv" > "$bundle/evidence/sizes.tsv"
cp -- .github/security-exceptions.json "$bundle/evidence/security-exceptions.json"
cp -- compose.yml "$bundle/compose.yml"
cp -- VERSION "$bundle/VERSION"
cp -- docs/Phurl-2.4.2-LICENSE.txt "$bundle/Phurl-2.4.2-LICENSE.txt"
cp -- LICENSE "$bundle/LICENSE"
bash scripts/export-gosu-notices.sh "${ids[db]}" "$bundle/compiled-gosu"
sh scripts/php-notices.sh export "${ids[app]}" "$bundle/compiled-php"
jq -n --arg version "$version" --arg revision "$GITHUB_SHA" --arg arch "$CANDIDATE_ARCH" \
  --arg run "$GITHUB_RUN_ID" --arg attempt "$GITHUB_RUN_ATTEMPT" \
  --arg app "${tags[app]}" --arg appid "${ids[app]}" \
  --arg web "${tags[web]}" --arg webid "${ids[web]}" \
  --arg db "${tags[db]}" --arg dbid "${ids[db]}" \
  '{format:1, kind:"development-preview", version:$version, source_revision:$revision, platform:("linux/"+$arch), workflow_run_id:$run, workflow_attempt:$attempt, images:{app:{tag:$app,image_id:$appid},web:{tag:$web,image_id:$webid},db:{tag:$db,image_id:$dbid}}}' \
  > "$bundle/manifest.json"
# No generated Compose config or environment is bundled: the exact source
# compose definition plus this tiny override contains no fixture credentials.
cat > "$bundle/compose.candidate.yml" <<YAML
services:
  app:
    image: ${tags[app]}
    pull_policy: never
  web:
    image: ${tags[web]}
    pull_policy: never
  db:
    image: ${tags[db]}
    pull_policy: never
YAML
# Check the offline override against the actual Compose frontend. No up,
# build, pull or runtime data is needed to validate the merged configuration.
PHURL_BIND_ADDRESS=127.0.0.1 PHURL_BIND_PORT=18080 PHURL_RELEASE_CHECK=0 docker compose \
  --env-file /dev/null --project-name phurl-package-check \
  -f "$bundle/compose.yml" -f "$bundle/compose.candidate.yml" config --format json | \
  jq -e --arg app "${tags[app]}" --arg web "${tags[web]}" --arg db "${tags[db]}" '
    .services.app.image == $app and .services.web.image == $web and .services.db.image == $db
    and all(.services[]; .pull_policy == "never")
    and (.services.app.read_only and .services.web.read_only)
    and ((.services.app.ports // []) | length == 0)
    and ((.services.db.ports // []) | length == 0)
    and (.services.web.ports | length == 1 and .[0].host_ip == "127.0.0.1")
    and .networks.back.internal == true
  ' >/dev/null
# The archive contains exactly the three versioned tags, with their already
# qualified config digests; no baseline image, container or volume export.
docker image save "${tags[app]}" "${tags[web]}" "${tags[db]}" | gzip -n -6 > "$bundle/images.tar.gz"
node scripts/verify-candidate-archive.mjs "$bundle/images.tar.gz" "$bundle/manifest.json"
cat > "$bundle/README.txt" <<TXT
Phurl-ng development-preview candidate: $version
Source revision: $GITHUB_SHA, platform linux/$CANDIDATE_ARCH
GitHub Actions run: https://github.com/hcuk94/phurl-ng/actions/runs/$GITHUB_RUN_ID

Private, disposable, synthetic evaluation only. This is NOT a published
release, production sign-off, a signed OCI index, or a production backup.
Read the exact run and confirm all other revision-specific checks before use.
The checksums detect accidental corruption, not authenticity. Obtain the
artifact directly from the reviewed repository and run. The version alone
is not an immutable identity; use the full revision, architecture and IDs.

On a separate Docker engine of the matching architecture:
1. Verify: sha256sum -c SHA256SUMS
2. Check manifest.json. Do not load if any named tag already exists.
3. Load: gzip -dc images.tar.gz | docker image load
4. Compare docker image inspect --format '{{.Id}}' IMAGE_TAG with all
   image_id values in manifest.json before starting.
5. Follow the fresh project/secret/HTTPS instructions in the exact docs:
   https://github.com/hcuk94/phurl-ng/blob/$GITHUB_SHA/docs/deployment.md
   Create only new synthetic data. PHURL_RELEASE_CHECK=0 avoids optional
   outbound release checks. Do not reuse an existing volume.
6. Use both files, explicitly preventing rebuilds or registry pulls:
   docker compose -p phurl-offline-demo -f compose.yml -f compose.candidate.yml up -d --no-build --pull never --wait
   Use the same project and both files for all subsequent compose commands.

Evidence was collected from the same image IDs. SHA256SUMS covers these
bundle bytes. Distro repositories may change; a later rebuild need not be
byte-identical. Project and compiled gosu/Go and PHP notices are included,
with the exact PHP source archive retained from the qualified app image.
Complete third-party and base-image notice review, signing, publication and
release sign-off remain separate.
TXT
(
  cd "$bundle"
  sha256sum -- VERSION README.txt LICENSE Phurl-2.4.2-LICENSE.txt manifest.json compose.yml compose.candidate.yml images.tar.gz evidence/* compiled-gosu/{gosu/LICENSE,moby-sys-user/LICENSE,golang-x-sys/LICENSE,golang-x-sys/PATENTS,go/LICENSE,go/PATENTS,SOURCES.txt,SHA256SUMS} > SHA256SUMS
  find compiled-php -type f -print0 | sort -z | xargs -0 sha256sum -- >> SHA256SUMS
  sha256sum -c SHA256SUMS
)
mv -- "$bundle" "$output"
trap - EXIT
printf 'artifact_name=phurl-offline-%s-%s-%s\n' "$version" "${GITHUB_SHA:0:12}" "$CANDIDATE_ARCH" >> "$GITHUB_OUTPUT"
echo "Supported offline candidate archived and verified; no registry publication."

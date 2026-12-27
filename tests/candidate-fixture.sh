#!/usr/bin/env bash
# Mock Docker only; no live Docker daemon or persistent data is used here.
set -euo pipefail
source "$(dirname -- "${BASH_SOURCE[0]}")/../scripts/candidate-fixture.sh"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
require_fail() {
    if "$@"; then echo "Expected refusal: $*" >&2; exit 1; fi
}
export GITHUB_ACTIONS=true PHURL_DISPOSABLE_CI_FIXTURE=1 GITHUB_RUN_ID=12345 GITHUB_RUN_ATTEMPT=2 CANDIDATE_ARCH=amd64
GITHUB_ACTIONS=false require_fail candidate_require_ci
PHURL_DISPOSABLE_CI_FIXTURE=0 require_fail candidate_require_ci
GITHUB_RUN_ID=foo require_fail candidate_require_ci
GITHUB_RUN_ATTEMPT=0 require_fail candidate_require_ci
CANDIDATE_ARCH=not-native require_fail candidate_require_ci
project=$(candidate_project_name)
test "$project" = phurl-candidate-12345-2-amd64
test "$(CANDIDATE_ARCH=arm64 candidate_project_name)" = phurl-candidate-12345-2-arm64
test "$(GITHUB_RUN_ATTEMPT=3 candidate_project_name)" = phurl-candidate-12345-3-amd64

# Simulate both labeled resources and name-only collisions, and Docker errors.
owner=0123456789abcdef0123456789abcdef
kind_collision=''
filter_collision=''
inspect_owner=$owner
list_error=0
docker() {
    case "$1:$2" in
        container:ls|volume:ls|network:ls)
            if ((list_error)); then return 17; fi
            if [[ $1 == "$kind_collision" && ${*: -1} == "$filter_collision" ]]; then
                printf 'fixture-id\n'
            fi;;
        container:inspect|volume:inspect|network:inspect)
            printf '%s\n' "$inspect_owner";;
        *) echo "Unexpected mock Docker call: $*" >&2; return 2;;
    esac
}
candidate_project_is_empty "$project"
for kind in container volume network; do
    kind_collision=$kind
    for filter in "label=com.docker.compose.project=$project" "name=$project"; do
        filter_collision=$filter
        require_fail candidate_project_is_empty "$project"
        inspect_owner=$owner
        candidate_project_is_owned "$project" "$owner"
        inspect_owner=foreign
        require_fail candidate_project_is_owned "$project" "$owner"
    done
done
kind_collision=''
list_error=1
require_fail candidate_project_is_empty "$project"
require_fail candidate_project_is_owned "$project" "$owner"
list_error=0

cd "$tmp"
mkdir secrets
touch secrets/database_password secrets/database_root_password secrets/unrelated
require_fail candidate_cleanup_secrets
test ! -e secrets/database_password
test ! -e secrets/database_root_password
test -e secrets/unrelated
rm -- secrets/unrelated
candidate_cleanup_secrets
test ! -e secrets
echo 'Disposable fixture boundaries and collision/cleanup regressions passed.'

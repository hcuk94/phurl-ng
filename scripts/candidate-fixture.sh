#!/usr/bin/env bash
# Shared by candidate script and mock-only boundary regression tests.
candidate_require_ci() {
    if [[ ${GITHUB_ACTIONS:-} != true || ${PHURL_DISPOSABLE_CI_FIXTURE:-} != 1 ||
          ! ${GITHUB_RUN_ID:-} =~ ^[1-9][0-9]*$ || ! ${GITHUB_RUN_ATTEMPT:-} =~ ^[1-9][0-9]*$ ]]; then
        echo "Refusing candidate work outside an explicitly enabled disposable GitHub Actions fixture" >&2
        return 1
    fi
    case "${CANDIDATE_ARCH:-}" in amd64|arm64) ;; *) echo "Invalid candidate architecture" >&2; return 1;; esac
}
candidate_project_name() {
    candidate_require_ci || return 1
    printf 'phurl-candidate-%s-%s-%s\n' "$GITHUB_RUN_ID" "$GITHUB_RUN_ATTEMPT" "$CANDIDATE_ARCH"
}
candidate_resource_ids() {
    local kind=$1 filter=$2
    case "$kind" in
        container) docker container ls -a -q --filter "$filter";;
        volume) docker volume ls -q --filter "$filter";;
        network) docker network ls -q --filter "$filter";;
        *) return 2;;
    esac
}
candidate_project_is_empty() {
    local project=$1 kind filter ids
    # Include matching names as a second check for unlabeled resources.
    for kind in container volume network; do
        for filter in "label=com.docker.compose.project=$project" "name=$project"; do
            ids=$(candidate_resource_ids "$kind" "$filter") || return 1
            if [[ -n $ids ]]; then
                echo "Refusing fixture startup: existing $kind matches project $project" >&2
                return 1
            fi
        done
    done
}
candidate_project_is_owned() {
    local project=$1 owner=$2 kind filter ids id label format
    [[ $owner =~ ^[a-f0-9]{32}$ ]] || return 1
    for kind in container volume network; do
        for filter in "label=com.docker.compose.project=$project" "name=$project"; do
            ids=$(candidate_resource_ids "$kind" "$filter") || return 1
            if [[ $kind == container ]]; then
                format='{{ index .Config.Labels "org.phurl.candidate.fixture" }}'
            else
                format='{{ index .Labels "org.phurl.candidate.fixture" }}'
            fi
            while IFS= read -r id; do
                [[ -n $id ]] || continue
                label=$(docker "$kind" inspect --format "$format" "$id") || return 1
                if [[ $label != "$owner" ]]; then
                    echo "Refusing fixture cleanup: $kind $id has no matching fixture owner" >&2
                    return 1
                fi
            done <<< "$ids"
        done
    done
}
candidate_cleanup_secrets() {
    # The caller created this directory. Do not delete any other files in it.
    rm -f -- secrets/database_password secrets/database_root_password || return 1
    rmdir -- secrets
}

#!/usr/bin/env bash
# Bounded concurrency exclusively against this job's freshly seeded loopback Compose app.
set -euo pipefail
[[ "${PHURL_AUTH_TEST_ISOLATED:-}" == 1 && "${COMPOSE_PROJECT_NAME:-}" == phurlauthci ]] || { echo "Refusing non-fixture environment."; exit 1; }
base=http://127.0.0.1:18080
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
fixture() {
    docker compose exec -T -e PHURL_AUTH_TEST_ISOLATED=1 -e "PHURL_AUTH_TEST_PHASE=$1" app php < tests/auth-concurrency-fixture.php
}
token() {
    sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1
}
request_path() {
    if [[ "$1" == login ]]; then printf '%s' '/admin/login.php'
    elif [[ "$2" == secondary ]]; then printf '%s' '/password.php?alias=auth-concurrency-two'
    else printf '%s' '/password.php?alias=auth-concurrency-one'
    fi
}
prepare_request() {
    local kind=$1 role=$2 prefix=$3 path
    path=$(request_path "$kind" "$role")
    curl --max-time 20 --connect-timeout 5 --fail --silent --show-error -c "$prefix.cookie" "$base$path" > "$prefix.form" || return 1
    token "$prefix.form" > "$prefix.csrf" || return 1
    [[ $(wc -c < "$prefix.csrf") -eq 65 ]]
}
post_request() {
    local kind=$1 role=$2 prefix=$3 correct=$4 path user pass
    path=$(request_path "$kind" "$role")
    local -a fields=(--data-urlencode "csrf=$(cat "$prefix.csrf")")
    if [[ "$kind" == login ]]; then
        user=authfixture
        [[ "$role" == secondary ]] && user=authother
        pass=ci-auth-password-only
        [[ "$correct" == 0 ]] && pass=synthetic-incorrect
        fields+=(-d form=login --data-urlencode "uname=$user" --data-urlencode "password=$pass")
    else
        pass=ci-link-password-only
        [[ "$correct" == 0 ]] && pass=synthetic-incorrect
        fields+=(--data-urlencode "urlPass=$pass")
    fi
    curl --max-time 30 --connect-timeout 5 --silent --show-error -b "$prefix.cookie" "${fields[@]}" -D "$prefix.header" -o "$prefix.body" -w '%{http_code}' "$base$path" > "$prefix.status"
}
check_allowed() {
    local kind=$1 prefix=$2 correct=$3 status expected
    status=$(cat "$prefix.status")
    if [[ "$correct" == 1 ]]; then
        [[ "$status" == 302 ]] || return 1
        if [[ "$kind" == login ]]; then expected='^Location: https://short\.example/admin/'
        else expected='^Location: https://example\.invalid/auth-fixture'
        fi
        grep -qiE "$expected" "$prefix.header"
    else
        [[ "$status" == 200 ]] || return 1
        if [[ "$kind" == login ]]; then grep -qi 'error with your username/password' "$prefix.body"
        else grep -qi 'incorrect password' "$prefix.body"
        fi
    fi
}
run_case() {
    local kind=$1 limit number slot correct status prefix
    local allowed=0 denied=0 invalid=0 good=0
    local -a pids=()
    if [[ "$kind" == login ]]; then limit=12; number=16; else limit=15; number=19; fi
    fixture "prepare-$kind" || return 1
    # Every distinct session has its own CSRF token and cookie; no shared
    # PHP session lock serializes the parallel POSTs.
    for ((slot=1; slot<=number; slot++)); do
        prepare_request "$kind" primary "$tmp/$kind-$slot" || return 1
    done
    for ((slot=1; slot<=number; slot++)); do
        correct=$((slot%2))
        post_request "$kind" primary "$tmp/$kind-$slot" "$correct" &
        pids+=("$!")
        # At most eight simultaneous requests, never follow a redirect.
        if (( ${#pids[@]} == 8 || slot == number )); then
            for pid in "${pids[@]}"; do wait "$pid" || invalid=$((invalid+1)); done
            pids=()
        fi
    done
    for ((slot=1; slot<=number; slot++)); do
        prefix="$tmp/$kind-$slot"; correct=$((slot%2))
        status=$(cat "$prefix.status" 2>/dev/null || true)
        if [[ "$status" == 429 ]]; then
            denied=$((denied+1))
        elif check_allowed "$kind" "$prefix" "$correct"; then
            allowed=$((allowed+1))
            if [[ "$correct" == 1 ]]; then good=$((good+1)); fi
        else
            echo "$kind fixture request $slot unexpected HTTP status ${status:-missing}; no redirect followed."
            invalid=$((invalid+1))
        fi
    done
    printf '%s concurrency results: admitted=%d limited=%d unexpected_or_transport_errors=%d successful-valid=%d\n' "$kind" "$allowed" "$denied" "$invalid" "$good"
    (( allowed == limit && denied == number-limit && invalid == 0 && good > 0 )) || return 1
    fixture "prime-$kind" || return 1
    # Same IP should still be able to use an unrelated correct credential
    # once, until the separate source-level threshold is reached.
    for slot in 1 2; do
        prefix="$tmp/$kind-secondary-$slot"
        prepare_request "$kind" secondary "$prefix" || return 1
        post_request "$kind" secondary "$prefix" 1 || return 1
        if [[ "$slot" == 1 ]]; then check_allowed "$kind" "$prefix" 1 || return 1
        else [[ $(cat "$prefix.status") == 429 ]] || return 1
        fi
    done
    fixture "verify-$kind"
}
fixture seed
fixture retry-seed
fixture retry-hold > "$tmp/lock-ready" &
holder=$!
for ((i=0;i<100;i++)); do
    grep -q LOCK_READY "$tmp/lock-ready" && break
    kill -0 "$holder" 2>/dev/null || break
    sleep 0.02
done
grep -q LOCK_READY "$tmp/lock-ready" || { wait "$holder" || true; exit 1; }
fixture retry-charge || { wait "$holder" || true; exit 1; }
wait "$holder"
failures=0
# Execute both independent counters, even if the baseline's first group fails.
run_case login || failures=$((failures+1))
run_case link || failures=$((failures+1))
(( failures == 0 )) || { echo "Authentication concurrency regression failed in $failures group(s)."; exit 1; }
echo 'Concurrent login and protected-link throttling preserved thresholds, atomic counters, and valid access.'

#!/usr/bin/env bash
set -euo pipefail
base=${BASE_URL:-http://localhost:8080}
[[ "$base" = http://localhost:8080 || "$base" = http://localhost:18080 || "$base" = http://127.0.0.1:18080 ]]
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
get_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
status() { curl -sS -D "$tmp/headers" -o "$tmp/body" -w '%{http_code}' "$@"; }
equal() { if [[ "$1" != "$2" ]]; then echo "Expected status $2 got $1"; exit 1; fi; }
login() {
  local cookie=$1 user=$2 pass=$3 token
  curl -fsS -c "$cookie" "$base/admin/login.php" > "$tmp/login"
  token=$(get_csrf "$tmp/login")
  equal "$(status -b "$cookie" -c "$cookie" --data-urlencode "csrf=$token" -d "form=login&uname=$user&password=$pass" "$base/admin/login.php")" 302
  curl -fsS -b "$cookie" "$base/admin/" > "$tmp/list"
}
admin="$tmp/admin"; owner="$tmp/owner"
login "$admin" testadmin ci-strong-test-password-only
csrf=$(get_csrf "$tmp/list")
login "$owner" testnormal ci-normal-password-only
owner_csrf=$(get_csrf "$tmp/list")
dest='https://example.invalid/moderation-fixture'
alias=moderation-fixture
equal "$(status -b "$owner" --data-urlencode "csrf=$owner_csrf" --data-urlencode "url=$dest" -d "response=json&mode=custom&a=$alias" "$base/api/create.php")" 200
equal "$(status "$base/$alias")" 302
equal "$(status -b "$owner" --data-urlencode "csrf=$owner_csrf" -d "form=url_password&alias=$alias&password=fixture-protected-password" "$base/update_url.php")" 303
equal "$(status -b "$owner" --data-urlencode "csrf=$owner_csrf" -d 'form=rotate_token' "$base/admin/api.php")" 200
key=$(sed -n 's/.*id="new-api-key">\([a-f0-9]\{64\}\)<.*/\1/p' "$tmp/body")
test "${#key}" = 64
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=$alias")" 200
before=$(node -e 'console.log(JSON.parse(require("fs").readFileSync(process.argv[1])).clicks)' "$tmp/body")
code=$(node -e 'console.log(JSON.parse(require("fs").readFileSync(process.argv[1])).data.code)' "$tmp/body")
equal "$(status -b "$admin" "$base/admin/moderation.php?alias=$alias")" 200
grep -q 'Not quarantined' "$tmp/body"
id=$(sed -n 's/.*name="id" value="\([0-9]*\)".*/\1/p' "$tmp/body" | head -1)
test -n "$id"
equal "$(status "$base/admin/moderation.php?id=$id")" 302
equal "$(status -b "$owner" "$base/admin/moderation.php?id=$id")" 302
equal "$(status -b "$owner" --data-urlencode "csrf=$owner_csrf" -d "id=$id&action=quarantine&confirm=yes&reason=owner attempt" "$base/admin/moderation.php")" 302
equal "$(status -b "$admin" -d "id=$id&action=quarantine&confirm=yes&reason=no csrf" "$base/admin/moderation.php")" 403
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$id&action=quarantine&reason=no confirmation" "$base/admin/moderation.php")" 400
# GET with mutation-like parameters is read-only.
equal "$(status -b "$admin" "$base/admin/moderation.php?id=$id&action=quarantine&confirm=yes")" 200
grep -q 'Not quarantined' "$tmp/body"
curl -fsS -c "$tmp/guest" "$base/password.php?alias=$alias" > "$tmp/protected"
guest_csrf=$(get_csrf "$tmp/protected")
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" --data-urlencode 'reason=fixture <script>audit</script>' -d "id=$id&action=quarantine&confirm=yes" "$base/admin/moderation.php")" 303
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$id&action=quarantine&confirm=yes&reason=duplicate" "$base/admin/moderation.php")" 409
equal "$(status -b "$admin" "$base/admin/moderation.php?id=$id")" 200
grep -q 'Quarantined' "$tmp/body"
grep -q 'fixture &lt;script&gt;audit&lt;/script&gt;' "$tmp/body"
for path in "$alias" "$code" "$alias-" "$code-" "password.php?alias=$alias" "includes/dynstats.php?alias=$alias"; do
  equal "$(status "$base/$path")" 404
  ! grep -Fq "$dest" "$tmp/body"
  ! grep -qi '^Location:' "$tmp/headers"
done
equal "$(status -b "$tmp/guest" --data-urlencode "csrf=$guest_csrf" -d 'urlPass=fixture-protected-password' "$base/password.php?alias=$alias")" 404
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=$alias")" 404
equal "$(status -b "$owner" --data-urlencode "csrf=$owner_csrf" -d "form=url_unprotect&alias=$alias&confirm=yes" "$base/update_url.php")" 404
equal "$(status -b "$owner" --data-urlencode "csrf=$owner_csrf" --data-urlencode "url=$dest" -d "response=json&mode=custom&a=$alias" "$base/api/create.php")" 409
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$id&action=reactivate&confirm=yes&reason=review complete" "$base/admin/moderation.php")" 303
equal "$(status -b "$admin" "$base/admin/moderation.php?id=$id")" 200
grep -q 'Not quarantined' "$tmp/body"
grep -q 'review complete' "$tmp/body"
grep -q 'fixture &lt;script&gt;audit&lt;/script&gt;' "$tmp/body"
equal "$(status -H "Authorization: Bearer $key" "$base/api/stats.php?alias=$alias")" 200
test "$(node -e 'console.log(JSON.parse(require("fs").readFileSync(process.argv[1])).clicks)' "$tmp/body")" = "$before"
equal "$(status "$base/$code")" 302
grep -qi '^Location: /password.php?' "$tmp/headers"
equal "$(status -b "$tmp/guest" --data-urlencode "csrf=$guest_csrf" -d 'urlPass=fixture-protected-password' "$base/password.php?alias=$alias")" 302
grep -Fqi "Location: $dest" "$tmp/headers"
# Tombstone stays dead and identifier reserved after moderation and deletion.
equal "$(status -b "$owner" --data-urlencode "csrf=$owner_csrf" -d "form=delete_url&id=$id&confirm=1" "$base/admin/")" 303
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$id&action=reactivate&confirm=yes&reason=tombstone" "$base/admin/moderation.php")" 404
equal "$(status "$base/$alias")" 404
equal "$(status -b "$admin" "$base/admin/moderation.php?id=$id")" 200
grep -q 'Deleted (cannot reactivate)' "$tmp/body"
# Default reuse must reject a matching quarantined unprotected short link.
reuse_dest='https://example.invalid/moderation-reuse-fixture'
reuse_alias=moderation-reuse-fixture
equal "$(status -H "Authorization: Bearer $key" --data-urlencode "url=$reuse_dest" -d "response=json&mode=custom&a=$reuse_alias" "$base/api/create.php")" 200
equal "$(status -b "$admin" "$base/admin/moderation.php?alias=$reuse_alias")" 200
reuse_id=$(sed -n 's/.*name="id" value="\([0-9]*\)".*/\1/p' "$tmp/body" | head -1)
test -n "$reuse_id"
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "id=$reuse_id&action=quarantine&confirm=yes&reason=reuse regression" "$base/admin/moderation.php")" 303
equal "$(status -H "Authorization: Bearer $key" --data-urlencode "url=$reuse_dest" -d 'response=json&mode=default' "$base/api/create.php")" 403
node -e 'const r=JSON.parse(require("fs").readFileSync(process.argv[1])); if(r.error[0]!=="12" || "url" in r) process.exit(1)' "$tmp/body"
equal "$(status "$base/$reuse_alias")" 404
# Quarantine is link-specific, not a destination-wide block.
equal "$(status -H "Authorization: Bearer $key" --data-urlencode "url=$reuse_dest" -d 'response=json&mode=custom&a=moderation-reuse-other' "$base/api/create.php")" 200
equal "$(status "$base/moderation-reuse-other")" 302
echo 'Quarantined unprotected duplicate rejected; explicit distinct link remains eligible.'
echo 'Administrator-only CSRF-confirmed moderation, protected-link blocking, audit, restoration and tombstones passed.'

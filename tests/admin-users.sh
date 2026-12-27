#!/usr/bin/env bash
set -euo pipefail
base=${BASE_URL:-http://localhost:8080}
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
get_csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$1" | head -1; }
status() { curl -sS -o "$tmp/body" -w '%{http_code}' "$@"; }
equal() { if [[ "$1" != "$2" ]]; then echo "Expected status $2 got $1"; exit 1; fi; }
login() {
  local cookie=$1 user=$2 pass=$3 token
  curl -fsS -c "$cookie" "$base/admin/login.php" > "$tmp/login"
  token=$(get_csrf "$tmp/login")
  equal "$(status -b "$cookie" -c "$cookie" --data-urlencode "csrf=$token" --data-urlencode "uname=$user" --data-urlencode "password=$pass" -d 'form=login' "$base/admin/login.php")" 302
  curl -fsS -b "$cookie" "$base/admin/" > "$tmp/list"
}
admin="$tmp/admin"
normal="$tmp/normal"
login "$admin" testadmin ci-strong-test-password-only
csrf=$(get_csrf "$tmp/list")
curl -fsS -b "$admin" "$base/admin/users.php" > "$tmp/page1"
grep -q 'Page 1 of 2' "$tmp/page1"
grep -q 'rel="next"' "$tmp/page1"
test "$(grep -c '<tr data-user-id=' "$tmp/page1")" = 25
! grep -q 'data-user-id="1"' "$tmp/page1"
curl -fsS -b "$admin" "$base/admin/users.php?page=9999999999" > "$tmp/page2"
grep -q 'Page 2 of 2' "$tmp/page2"
grep -q 'rel="prev"' "$tmp/page2"
grep -q 'page-user-26' "$tmp/page2"
id_for() { node -e 'const d=require("fs").readFileSync(process.argv[1],"utf8"); const u=process.argv[2]; for(const m of d.matchAll(/<tr data-user-id="(\d+)">[\s\S]*?<\/tr>/g)){if(m[0].includes("<td>"+u+"</td>")){console.log(m[1]);process.exit(0)}}process.exit(1)' "$1" "$2"; }
id=$(id_for "$tmp/page1" testnormal)
actor=$(id_for "$tmp/page1" testadmin)
login "$normal" testnormal ci-normal-password-only
normal_csrf=$(get_csrf "$tmp/list")
equal "$(status -b "$normal" "$base/admin/users.php")" 302
equal "$(status -b "$normal" --data-urlencode "csrf=$normal_csrf" -d "form=theme_path&data=default" "$base/admin/site.php")" 302
equal "$(status -b "$normal" --data-urlencode "csrf=$normal_csrf" -d "action=promote&target=$id&confirm=yes&current_password=ci-normal-password-only" "$base/admin/users.php")" 302
equal "$(status -b "$admin" "$base/admin/users.php?role=promote&target=$id")" 200
grep -q 'Confirm role change' "$tmp/body"
equal "$(status -b "$admin" -d "action=promote&target=$id&confirm=yes&current_password=ci-strong-test-password-only" "$base/admin/users.php")" 403
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "action=promote&target=$id&current_password=ci-strong-test-password-only" "$base/admin/users.php")" 400
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "action=promote&target=$id&confirm=yes&current_password=wrong" "$base/admin/users.php")" 403
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "action=demote&target=$actor&confirm=yes&current_password=ci-strong-test-password-only" "$base/admin/users.php")" 400
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d 'action=promote&target=1&confirm=yes&current_password=ci-strong-test-password-only' "$base/admin/users.php")" 400
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "action=suspend&target=$id" "$base/admin/users.php")" 303
equal "$(status -b "$normal" "$base/admin/")" 302
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "action=promote&target=$id&confirm=yes&current_password=ci-strong-test-password-only" "$base/admin/users.php")" 409
equal "$(status -b "$admin" "$base/admin/users.php?role=promote&target=$id")" 404
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "action=unsuspend&target=$id" "$base/admin/users.php")" 303
login "$normal" testnormal ci-normal-password-only
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "action=promote&target=$id&confirm=yes&current_password=ci-strong-test-password-only" "$base/admin/users.php")" 303
equal "$(status -b "$normal" "$base/admin/")" 302
login "$normal" testnormal ci-normal-password-only
equal "$(status -b "$normal" "$base/admin/users.php")" 200
grep -q 'Site users' "$tmp/body"
curl -fsS -b "$admin" "$base/admin/users.php" > "$tmp/promoted"
node -e 'const d=require("fs").readFileSync(process.argv[1],"utf8");const row=[...d.matchAll(/<tr data-user-id="(\d+)">[\s\S]*?<\/tr>/g)].find(m=>m[1]===process.argv[2]);if(!row||!row[0].includes("Administrator")||!row[0].includes("Demote")||row[0].includes("Suspend</button>"))process.exit(1)' "$tmp/promoted" "$id"
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "action=suspend&target=$id" "$base/admin/users.php")" 409
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "action=demote&target=$id&confirm=yes&current_password=ci-strong-test-password-only" "$base/admin/users.php")" 303
equal "$(status -b "$normal" "$base/admin/")" 302
login "$normal" testnormal ci-normal-password-only
equal "$(status -b "$normal" "$base/admin/users.php")" 302
fields='action=create_admin&confirm=yes&current_password=ci-strong-test-password-only&username=created-admin&email=created-admin@example.invalid&first_name=New&last_name=Admin&new_password=ci-created-admin-password'
equal "$(status -b "$admin" -d "$fields" "$base/admin/users.php")" 403
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "$fields" "$base/admin/users.php")" 303
equal "$(status -b "$admin" --data-urlencode "csrf=$csrf" -d "$fields" "$base/admin/users.php")" 409
created="$tmp/created"
login "$created" created-admin ci-created-admin-password
equal "$(status -b "$created" "$base/admin/users.php")" 200
echo 'Admin user pagination, reauthentication, owner guards, roles, session revocation and admin creation passed.'

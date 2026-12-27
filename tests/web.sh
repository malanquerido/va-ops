#!/usr/bin/env bash
# A private copy keeps these requests away from real configuration and runtime data.
set -eu
dir=$(mktemp -d)
pid=
cleanup() {
  if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" || true; fi
  rm -rf "$dir"
}
trap cleanup EXIT
cp -R src httpdocs migrations VERSION "$dir/"
mkdir "$dir"/{db,sessions}
cp .env.example "$dir/.env"
cat >>"$dir/.env" <<'ENV'

OPS_ENABLED=1
OPS_REDIRECT_URI="https://ops.example.com/"
OPS_ADMINS="123"
VAMSYS_CLIENT_ID="fixture"
VAMSYS_CLIENT_SECRET="fixture"
VAMSYS_SCOPE="ops:read"
VAMSYS_PILOT_SCOPE="identity:basic pilot:read"
VAMSYS_PILOT_CLIENT_ID="fixture"
CALLSIGN_PREFIXES="EXV"
ENV
cat >"$dir/router.php" <<'PHP'
<?php
$_SERVER['HTTPS'] = isset($_GET['secure']) ? 'on' : 'off';
return false;
PHP
base=http://127.0.0.1:18484
php -S 127.0.0.1:18484 -t "$dir/httpdocs" "$dir/router.php" >"$dir/log" 2>&1 &
pid=$!
sleep 0.3
kill -0 "$pid"
request() {
  local page=$1
  shift
  curl --noproxy '*' -sS -D "$dir/headers" -o "$dir/body" -w '%{http_code}' "$@" "$base/$page"
}
for page in index.php api.php; do
  request "$page?secure" >/dev/null
  grep -qx 'Strict-Transport-Security: max-age=31536000' <(tr -d '\r' <"$dir/headers")
  request "$page" >/dev/null
  if grep -qi 'Strict-Transport-Security' "$dir/headers"; then exit 1; fi
done
# Public responses must work before full application startup.
touch "$dir/.maintenance"
[[ $(request 'index.php?secure') == 503 ]]
grep -q 'Maintenance mode' "$dir/body"
[[ $(request 'index.php?secure&action=manifest') == 200 ]]
grep -q 'application/manifest+json' "$dir/headers"
rm "$dir/.maintenance"
[[ $(request 'index.php') == 403 ]]
[[ $(request 'index.php?secure&action=settings') == 401 ]]
grep -q 'https://github.com/malanquerido' "$dir/body"
grep -q "ops.css?v=$(stat -c %Y "$dir/httpdocs/ops.css")" "$dir/body"
[[ $(request 'index.php?secure' -H 'Accept: application/json') == 401 ]]
grep -q '^Content-Type: application/json' "$dir/headers"

# Simulate a verified session using only the isolated fixture's local files.
sid=$(cd "$dir" && php <<'PHP'
<?php
require 'src/Runtime.php';
VaAcars\loadRuntime('cli');
(new VaAcars\MigrationRunner(__DIR__ . '/db'))->migrate();
(new VaAcars\Cache(__DIR__ . '/db'))->store('telex-last-drop', ['at' => 3600], 3600);
session_start(['save_path' => __DIR__ . '/sessions']);
$_SESSION = [
    'access' => ['token' => 'fixture', 'expires' => time() + 86400, 'absolute_expiry' => time() + 604800],
    'verified_actor' => ['actor' => ['id' => '123', 'name' => 'Example Pilot', 'admin' => true], 'until' => time() + 120],
    'csrf' => 'fixture',
];
echo session_id();
PHP
)
cookie="VAOPS=$sid"
[[ $(request 'index.php?secure' -b "$cookie") == 200 ]]
grep -q 'Welcome, Example Pilot' "$dir/body"
grep -q 'Incoming message limit reached at 01:00 UTC' "$dir/body"
[[ $(request 'index.php?secure&action=message-updates' -b "$cookie") == 200 ]]
grep -q 'telexWarning.*01:00 UTC' "$dir/body"
[[ $(request 'index.php?secure' -b "$cookie") == 200 ]]
grep -q 'id="active-flights"' "$dir/body"
grep -q 'https://github.com/malanquerido' "$dir/body"
[[ $(request 'index.php?secure&view=acars' -b "$cookie") == 200 ]]
grep -q 'Incoming message limit reached at 01:00 UTC' "$dir/body"
grep -q 'messages-dashboard' "$dir/body"
[[ $(request 'index.php?secure&action=flight-info&aircraft=EXV1' -b "$cookie") == 404 ]]
[[ $(request 'index.php?secure' -b "$cookie" -d 'action=logout&csrf=wrong') == 403 ]]
[[ $(request 'index.php?secure' -b "$cookie" -d 'action=logout&csrf=fixture') == 303 ]]
[[ $(request 'index.php?secure' -b "$cookie") == 401 ]]

[[ $(request 'index.php?secure&action=login') == 303 ]]
for endpoint in login api; do
  if [[ $(date +%S) == 59 ]]; then sleep 1; fi
  printf '{"minute":%s,"total":1200,"clients":{}}' "$(( $(date +%s) / 60 ))" >"$dir/db/$endpoint.limit"
  page='index.php?secure&action=login'
  if [[ "$endpoint" == api ]]; then page='api.php?resource=events'; fi
  [[ $(request "$page") == 429 ]]
  grep -q '^Retry-After: ' "$dir/headers"
done

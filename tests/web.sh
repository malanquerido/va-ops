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
cp -R src httpdocs "$dir/"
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
  curl --noproxy '*' -sS -D "$dir/headers" -o /dev/null -w '%{http_code}' "$base/$1"
}
for page in index.php api.php; do
  request "$page?secure" >/dev/null
  grep -qx 'Strict-Transport-Security: max-age=31536000' <(tr -d '\r' <"$dir/headers")
  request "$page" >/dev/null
  if grep -qi 'Strict-Transport-Security' "$dir/headers"; then exit 1; fi
done
[[ $(request 'index.php?secure&action=login') == 303 ]]
for endpoint in login api; do
  if [[ $(date +%S) == 59 ]]; then sleep 1; fi
  printf '{"minute":%s,"total":1200,"clients":{}}' "$(( $(date +%s) / 60 ))" >"$dir/db/$endpoint.limit"
  page='index.php?secure&action=login'
  if [[ "$endpoint" == api ]]; then page='api.php?resource=events'; fi
  [[ $(request "$page") == 429 ]]
  grep -q '^Retry-After: ' "$dir/headers"
done

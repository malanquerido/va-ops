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
OPS_DISPATCHERS="456"
VAMSYS_CLIENT_ID="fixture"
VAMSYS_CLIENT_SECRET="fixture"
VAMSYS_SCOPE="ops:read"
VAMSYS_PILOT_SCOPE="identity:basic pilot:read"
VAMSYS_PILOT_CLIENT_ID="fixture"
CALLSIGN_PREFIXES="EXV"
HOPPIE_LOGON_VATSIM="offline-hoppie"
ENV
cat >"$dir/router.php" <<'PHP'
<?php
$_SERVER['HTTPS'] = isset($_GET['secure']) ? 'on' : 'off';
if (($_GET['code'] ?? null) === 'fixture-authorized' || isset($_GET['settings-fixture'])) {
    require __DIR__ . '/src/Runtime.php';
    VaAcars\loadRuntime('ops');
    VaAcars\runOps(new class implements VaAcars\Http {
        public function request(string $service, string $url, array $query = [], ?array $form = null,
            array $headers = [], ?array $json = null): string
        {
            $pilot = isset($_GET['dispatcher']) ? 123 : 456;
            $scopes = isset($_GET['partial-grant']) ? ['scope' => 'identity:basic pilot:read flights:read'] : [];
            $result = match ($service) {
                'vAMSYS Pilot OAuth' => ($form['client_id'] ?? null) === 'fixture'
                    && ($form['redirect_uri'] ?? null) === 'https://ops.example.com/'
                    ? ['access_token' => 'offline-shared-access', 'refresh_token' => 'offline-shared-refresh', 'expires_in' => 3600] + $scopes
                    : throw new RuntimeException('Unexpected client or redirect URI.'),
                'vAMSYS OAuth' => ['access_token' => 'offline-operations', 'expires_in' => 3600],
                'vAMSYS Pilot profile', 'vAMSYS Operations pilot' => [
                    'data' => ['id' => $pilot, 'airline_id' => 1, 'username' => 'EXV123', 'name' => 'Example Pilot'],
                ],
                default => throw new RuntimeException('Unexpected provider request in test.'),
            };
            return json_encode($result, JSON_THROW_ON_ERROR);
        }
    });
}
if (strcasecmp(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/vamsys') === 0) {
    require __DIR__ . '/httpdocs/index.php';
    return true;
}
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
cp "$dir/.env" "$dir/configured.env"
sed '/^CONX_MIN_TRANSFER_MIN=/d' "$dir/configured.env" > "$dir/.env"
[[ $(request 'index.php?secure') == 503 ]]
grep -q 'temporarily unavailable' "$dir/body"
mv "$dir/configured.env" "$dir/.env"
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

# The Admin switch requires a verified grant from vAMSYS, using only base scopes in .env.
settings_fixture='settings?secure&settings-fixture=1&dispatcher=1'
[[ $(request "$settings_fixture" -b "$cookie") == 200 ]]
grep -q 'disabled.*data-disabled-reason="Allow flights:read and flights:write on the Pilot OAuth client in Orwell' "$dir/body"
grep -qF 'Orwell → Settings → API → API v3' "$dir/body"
grep -qF 'Check vAMSYS booking access</button>' "$dir/body"
[[ $(request "$settings_fixture" -b "$cookie" -d 'csrf=fixture&setting=telex_toggle&telex_name=NEXT&enabled=1') == 409 ]]
[[ $(request 'settings?secure&settings-fixture=1' -b "$cookie" -d 'csrf=fixture&setting=verify_next_scopes') == 403 ]]
[[ $(request "$settings_fixture" -b "$cookie" -d 'csrf=wrong&setting=verify_next_scopes') == 403 ]]
for grant in partial full; do
  [[ $(request "$settings_fixture" -b "$cookie" -d 'csrf=fixture&setting=verify_next_scopes') == 303 ]]
  grep -q '^Location: https://vamsys.io/oauth/authorize?.*flights%3Aread.*flights%3Awrite' "$dir/headers"
  verify_state=$(sed -nE 's/^Location: .*&state=([0-9a-f]{64})&.*/\1/p' "$dir/headers")
  [[ -n "$verify_state" ]]
  verify_callback="?secure&state=$verify_state&code=fixture-authorized&dispatcher=1"
  if [[ "$grant" == partial ]]; then
    [[ $(request "$verify_callback&partial-grant=1" -b "$cookie") == 303 ]]
    grep -q '^Location: /settings?notice=next-scopes-unverified' "$dir/headers"
    [[ $(request "$settings_fixture" -b "$cookie" -d 'csrf=fixture&setting=telex_toggle&telex_name=NEXT&enabled=1') == 409 ]]
  else
    [[ $(request "$verify_callback" -b "$cookie") == 303 ]]
    grep -q '^Location: /settings?notice=next-scopes-verified' "$dir/headers"
    if grep -q '^Set-Cookie: VAOPSNEXT=' "$dir/headers"; then exit 1; fi
  fi
done
[[ $(request "$settings_fixture" -b "$cookie") == 200 ]]
grep -q 'id="telex-NEXT"' "$dir/body"
grep -q 'disabled checked.*data-disabled-reason="METAR requests' "$dir/body"
[[ $(request 'vamsys?secure') == 404 ]]
grep -qF 'Next flight booking is disabled.' "$dir/body"
(cd "$dir" && php -r 'require "src/Runtime.php"; VaAcars\loadRuntime("ops"); $config = VaAcars\Config::load(__DIR__); exit((new VaAcars\NextLegStore($config))->connection("123", "1") === null ? 0 : 1);')
[[ $(request "$settings_fixture" -b "$cookie" -H 'Accept: application/json' -d 'csrf=fixture&setting=telex_toggle&telex_name=NEXT&enabled=1') == 204 ]]
cp "$dir/.env" "$dir/configured.env"
printf '\nHOPPIE_LOGON_VATSIM=""\n' >> "$dir/.env"
[[ $(request "$settings_fixture" -b "$cookie") == 200 ]]
grep -q 'data-disabled-reason="Set HOPPIE_LOGON_VATSIM or HOPPIE_LOGON_IVAO in .env."> Enable automatic TELEX' "$dir/body"
[[ $(request "$settings_fixture" -b "$cookie" -d 'csrf=fixture&setting=automatic_acars&enabled=1') == 409 ]]
mv "$dir/configured.env" "$dir/.env"

[[ $(request 'index.php?secure' -b "$cookie" -d 'action=logout&csrf=wrong') == 403 ]]
[[ $(request 'index.php?secure' -b "$cookie" -d 'action=logout&csrf=fixture') == 303 ]]
[[ $(request 'index.php?secure' -b "$cookie") == 401 ]]

# Exercise the NEXT public page without contacting vAMSYS.
next_session=$(cd "$dir" && php <<'PHP'
<?php
require 'src/Runtime.php';
VaAcars\loadRuntime('ops');
$config = VaAcars\Config::load(__DIR__, useEnvironment: false);
$connection = (new VaAcars\NextLegStore($config))->connect('123', '1', [
    'token' => 'offline-fixture', 'refresh_token' => 'offline-refresh-fixture', 'token_expires' => time() + 3600,
]);
mkdir(__DIR__ . '/sessions/next');
session_start(['save_path' => __DIR__ . '/sessions/next']);
$_SESSION = ['connection' => $connection, 'csrf' => 'next-fixture'];
echo session_id();
PHP
)
[[ $(request 'VAMSYS?secure') == 200 ]]
grep -q 'Do you want this App to be able to create bookings for you?' "$dir/body"
grep -q 'href="/ops.css?' "$dir/body"
next_cookie=$(sed -nE 's/^Set-Cookie: (VAOPSNEXT=[^;]*);.*/\1/p' "$dir/headers")
next_csrf=$(sed -nE 's/.*name="csrf" value="([^"]+)".*/\1/p' "$dir/body")
[[ -n "$next_cookie" && -n "$next_csrf" ]]
[[ $(request 'vamsys?secure' -b "$next_cookie" -d 'action=allow&csrf=wrong') == 403 ]]
[[ $(request 'vamsys?secure' -b "$next_cookie" -d "action=allow&csrf=$next_csrf") == 303 ]]
grep -q 'Location: https://vamsys.io/oauth/authorize?.*flights%3Awrite' "$dir/headers"
grep -q 'client_id=fixture.*redirect_uri=https%3A%2F%2Fops.example.com%2F' "$dir/headers"
[[ $(request '?secure&state=next-wrong&code=fixture' -b "$next_cookie") == 403 ]]
grep -q 'The vAMSYS request was declined or has expired.' "$dir/body"

[[ $(request 'vamsys?secure&state=wrong&code=fixture' -b "$next_cookie") == 403 ]]
[[ $(request 'vamsys?secure' -b "$next_cookie" -d "action=allow&csrf=$next_csrf") == 303 ]]
next_state=$(sed -nE 's/^Location: .*&state=(next-[0-9a-f]{64})&.*/\1/p' "$dir/headers")
[[ -n "$next_state" ]]
[[ $(request "?secure&state=$next_state&code=fixture-authorized" -b "$next_cookie") == 303 ]]
grep -q '^Location: https://ops.example.com/vamsys' "$dir/headers"
pilot_cookie=$(sed -nE 's/^Set-Cookie: (VAOPSNEXT=[^;]*);.*/\1/p' "$dir/headers")
[[ $(request 'vamsys?secure' -b "$pilot_cookie") == 200 ]]
grep -q 'Connection established' "$dir/body"
[[ $(request 'index.php?secure' -b "$pilot_cookie") == 401 ]]

[[ $(request 'vamsys?secure' -b "VAOPSNEXT=$next_session") == 200 ]]
grep -qF 'Connection established.' "$dir/body"
grep -qF 'Send <strong>NEXT <var>ICAO</var></strong> by TELEX in flight to book your next leg.' "$dir/body"
grep -qF 'During preflight, open the vAMSYS booking, generate a SimBrief OFP if needed, and file your network flight plan.' "$dir/body"
grep -q 'Open vAMSYS' "$dir/body"
(cd "$dir" && php -r 'require "src/Runtime.php"; VaAcars\loadRuntime("ops"); (new VaAcars\Settings(__DIR__ . "/db"))->setTelexEnabled("NEXT", false);')
[[ $(request 'vamsys?secure') == 404 ]]
[[ $(request 'vamsys?secure' -b "VAOPSNEXT=$next_session") == 200 ]]
grep -qF 'Next flight booking is disabled.' "$dir/body"
if grep -qF 'Send <strong>NEXT' "$dir/body"; then exit 1; fi
[[ $(request 'vamsys?secure' -b "VAOPSNEXT=$next_session" -d 'action=disconnect&csrf=next-fixture') == 303 ]]
[[ $(request 'vamsys?secure' -b "VAOPSNEXT=$next_session") == 404 ]]

# OPS sign-in requests the configured scopes through the same sign-in button.
(cd "$dir" && php -r 'require "src/Runtime.php"; VaAcars\loadRuntime("ops"); (new VaAcars\Settings(__DIR__ . "/db"))->setTelexEnabled("NEXT", true);')
[[ $(request 'index.php?secure') == 401 ]]
[[ $(grep -o 'Sign in with vAMSYS</a>' "$dir/body" | wc -l) == 1 ]]
if grep -q 'action=login&amp;next=' "$dir/body"; then exit 1; fi
[[ $(request 'index.php?secure&action=login') == 303 ]]
grep -q 'scope=identity%3Abasic%20pilot%3Aread&' "$dir/headers"
ops_cookie=$(sed -nE 's/^Set-Cookie: (VAOPS=[^;]*);.*/\1/p' "$dir/headers")
ops_state=$(sed -nE 's/^Location: .*&state=([0-9a-f]{64})&.*/\1/p' "$dir/headers")
[[ $(request "?secure&state=$ops_state&code=fixture-authorized&dispatcher=1" -b "$ops_cookie") == 303 ]]
if grep -q '^Set-Cookie: VAOPSNEXT=' "$dir/headers"; then exit 1; fi
cp "$dir/.env" "$dir/configured.env"
printf '\nVAMSYS_PILOT_SCOPE="identity:basic pilot:read flights:read flights:write"\n' >> "$dir/.env"
[[ $(request 'index.php?secure&action=login') == 303 ]]
grep -q 'Location: https://vamsys.io/oauth/authorize?.*flights%3Awrite' "$dir/headers"
ops_cookie=$(sed -nE 's/^Set-Cookie: (VAOPS=[^;]*);.*/\1/p' "$dir/headers")
ops_state=$(sed -nE 's/^Location: .*&state=([0-9a-f]{64})&.*/\1/p' "$dir/headers")
[[ -n "$ops_cookie" && -n "$ops_state" ]]
[[ $(request "?secure&state=$ops_state&code=fixture-authorized&dispatcher=1" -b "$ops_cookie") == 303 ]]
ops_cookie=$(sed -nE 's/^Set-Cookie: (VAOPS=[^;]*);.*/\1/p' "$dir/headers")
dispatcher_next_cookie=$(sed -nE 's/^Set-Cookie: (VAOPSNEXT=[^;]*);.*/\1/p' "$dir/headers")
[[ -n "$ops_cookie" && -n "$dispatcher_next_cookie" ]]
[[ $(request 'index.php?secure' -b "$ops_cookie") == 200 ]]
grep -q 'Welcome, Example Pilot' "$dir/body"
ops_csrf=$(sed -nE 's/.*name="csrf" value="([^"]+)".*/\1/p' "$dir/body" | head -1)
[[ -n "$ops_csrf" ]]
[[ $(request 'index.php?secure' -b "$ops_cookie" -d "action=logout&csrf=$ops_csrf") == 303 ]]
[[ $(request 'index.php?secure' -b "$ops_cookie") == 401 ]]
[[ $(request 'vamsys?secure' -b "$dispatcher_next_cookie") == 200 ]]
grep -q 'Connection established' "$dir/body"

mv "$dir/configured.env" "$dir/.env"
[[ $(request 'index.php?secure&action=login') == 303 ]]
grep -q 'scope=identity%3Abasic%20pilot%3Aread&' "$dir/headers"
for endpoint in login api; do
  if [[ $(date +%S) == 59 ]]; then sleep 1; fi
  printf '{"minute":%s,"total":1200,"clients":{}}' "$(( $(date +%s) / 60 ))" >"$dir/db/$endpoint.limit"
  page='index.php?secure&action=login'
  if [[ "$endpoint" == api ]]; then page='api.php?resource=events'; fi
  [[ $(request "$page") == 429 ]]
  grep -q '^Retry-After: ' "$dir/headers"
done

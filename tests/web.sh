#!/usr/bin/env bash
# A private copy keeps these requests away from real configuration and runtime data.
set -Eeu
trap 'printf "Web check failed at line %s\n" "$LINENO" >&2' ERR
dir=$(mktemp -d)
pid=
cleanup() {
  if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" || true; fi
  rm -rf "$dir"
}
trap cleanup EXIT
cp -R src httpdocs migrations VERSION "$dir/"
mkdir "$dir"/{data,sessions}
cp .env.example "$dir/.env"
cat >>"$dir/.env" <<'ENV'

OPS_ENABLED=1
OPS_REDIRECT_URI="https://ops.example.com/"
OPS_NAME="Example ACARS & OPS"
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
if (($_GET['code'] ?? null) === 'fixture-authorized' || isset($_GET['settings-fixture']) || isset($_GET['pirep-fixture'])
    || strcasecmp(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/vamsys') === 0) {
    require __DIR__ . '/src/Runtime.php';
    VaAcars\loadRuntime('ops');
    $http = new class implements VaAcars\Http {
        public function request(string $service, string $url, array $query = [], ?array $form = null,
            array $headers = [], ?array $json = null): string
        {
            $pilot = isset($_GET['dispatcher']) ? 123 : 456;
            $recordId = $service === 'vAMSYS Operations pilot' ? (int) basename($url) : $pilot;
            $name = match ($recordId) { 123 => 'Example Pilot', 789 => 'Jörg Lévesque', default => 'Example Dispatcher' };
            $scopes = isset($_GET['partial-grant']) ? ['scope' => 'identity:basic pilot:read flights:read'] : [];
            $result = match ($service) {
                'vAMSYS Pilot OAuth' => ($form['client_id'] ?? null) === 'fixture'
                    && ($form['redirect_uri'] ?? null) === 'https://ops.example.com/'
                    ? ['access_token' => "offline-shared-access-$pilot", 'refresh_token' => 'offline-shared-refresh', 'expires_in' => 3600] + $scopes
                    : throw new RuntimeException('Unexpected client or redirect URI.'),
                'vAMSYS OAuth' => ['access_token' => 'offline-operations', 'expires_in' => 3600],
                'vAMSYS PIREP pilot directory' => match ($query['page[cursor]'] ?? null) {
                    null => ['data' => [['id' => 123, 'username' => 'EXV123', 'name' => 'Example Pilot']],
                        'meta' => ['next_cursor' => 'next-pilots']],
                    'next-pilots' => ['data' => [
                        ['id' => 456, 'username' => 'EXV456', 'name' => 'Example Dispatcher'],
                        ['id' => 789, 'username' => 'EXV789', 'name' => 'Jörg Lévesque'],
                    ], 'meta' => ['next_cursor' => null]],
                    default => throw new RuntimeException('Unexpected pilot cursor.'),
                },
                'vAMSYS Pilot profile', 'vAMSYS Operations pilot' => [
                    'data' => ['id' => $recordId, 'airline_id' => 1, 'username' => 'EXV' . $recordId, 'name' => $name]
                        + (isset($_GET['banned']) ? ['airline_ban' => true] : []),
                ],
                'vAMSYS PIREPs', 'vAMSYS PIREP', 'vAMSYS PIREP comment', 'vAMSYS PIREP decision' =>
                    pirepFixture($url, $query, $form, $json),
                'vAMSYS NEXT pilot bookings' => isset($_GET['booking-unavailable'])
                    ? throw new VaAcars\ApiFailure('Fixture bookings unavailable.', 503) : ['data' => []],
                'vAMSYS Pilot user' => ['data' => match (true) {
                    in_array('Authorization: Bearer offline-fixture', $headers, true) => [
                        'pilot' => ['id' => 789, 'airline_id' => 1], 'networks' => ['vatsim_id' => 123456, 'ivao_id' => null],
                    ],
                    in_array('Authorization: Bearer offline-shared-access-123', $headers, true) => [
                        'pilot' => ['id' => 123, 'airline_id' => 1], 'networks' => ['vatsim_id' => 123456, 'ivao_id' => 340001],
                    ],
                    default => ['pilot' => ['id' => 456, 'airline_id' => 1], 'networks' => ['vatsim_id' => null, 'ivao_id' => null]],
                }],
                default => throw new RuntimeException('Unexpected provider request in test.'),
            };
            return $result === null ? '' : json_encode($result, JSON_THROW_ON_ERROR);
        }
    };
    if (isset($_GET['refresh-pirep-pilots'])) {
        (new VaAcars\Vamsys($http, new VaAcars\Cache(__DIR__ . '/data'), 'fixture', 'fixture', 'ops:read'))
            ->refreshPirepPilotDirectory();
    }
    VaAcars\runOps($http);
}
function pirepFixture(string $url, array $query, ?array $form, ?array $json): ?array
{
    $file = __DIR__ . '/pirep-reports.json';
    $reports = is_file($file) ? json_decode(file_get_contents($file), true) : [];
    foreach ([101, 102, 103, 104, 105, 106, 107, 108] as $id) {
        $reports[$id] ??= ['id' => $id, 'callsign' => 'EXV' . $id, 'airline_id' => 1,
            'pilot_id' => in_array($id, [101, 104], true) ? 123 : 456,
            'status' => 'failed', 'type' => $id >= 105 ? 'claim' : 'scheduled', 'need_reply' => false,
            'booking_id' => $id === 108 ? null : $id + 9000,
            'flight_length' => $id >= 105 ? 1800 : null,
            'points' => $id - 101, 'bonus_sum' => match (true) { $id === 102 || $id >= 105 => 0, $id === 103 => -5, default => 17 },
            'created_at' => sprintf('2025-01-27T18:%02d:00Z', 108 - $id),
            'updated_at' => '2025-01-27T18:00:00Z', 'comments' => []];
    }
    if (str_ends_with($url, '/pireps')) {
        if (isset($_GET['pirep-unavailable'])) {
            throw new VaAcars\ApiFailure('Fixture PIREPs unavailable.', 503);
        }
        if (($query['sort'] ?? null) !== '-created_at,-id') {
            throw new RuntimeException('Unexpected PIREP sort.');
        }
        foreach ($query as $name => $value) {
            if (!preg_match('/^filter\[(\w+)\]$/D', $name, $filter)) {
                continue;
            }
            $reports = array_filter($reports, static fn (array $report): bool => match ($filter[1]) {
                'callsign' => str_contains($report['callsign'], $value),
                'need_reply' => $report['need_reply'] === ($value === 'true'),
                default => (string) $report[$filter[1]] === $value,
            });
        }
        usort($reports, static fn (array $a, array $b): int => [$b['created_at'], $b['id']] <=> [$a['created_at'], $a['id']]);
        $second = ($query['page[cursor]'] ?? null) === 'next-page';
        return ['data' => array_slice(array_values($reports), $second ? 4 : 0, 4),
            'meta' => ['next_cursor' => !$second && count($reports) > 4 ? 'next-page' : null,
                'prev_cursor' => $second ? 'first-page' : null]];
    }
    preg_match('~/pireps/(\d+)(?:/([\w-]+))?$~', $url, $path);
    [, $id] = $path;
    $action = $path[2] ?? '';
    if (!isset($reports[$id])) {
        throw new VaAcars\ApiFailure('Missing fixture PIREP.', 404);
    }
    if ($action === '') {
        $claim = $reports[$id]['type'] === 'claim' ? ['claim' => [
            'message' => '<b>Manual flight evidence</b>',
            'departure_time' => $id === '107' ? '2025-01-26T23:35:00Z' : '2025-01-27T15:00:00Z',
            'arrival_time' => match (true) {
                isset($_GET['invalid-claim']) => '2025-01-26T12:00:00Z',
                $id === '105' => '2025-01-27T16:35:00Z',
                $id === '107' => '2025-01-27T00:12:00Z',
                default => '2025-01-27T17:00:00Z',
            },
            'proof' => ['https://example.com/claim-proof', 'storage/other-attachment'],
        ]] : [];
        return ['data' => $reports[$id] + $claim];
    }
    if ($action === 'comments' && is_string($json['comment'] ?? null) && is_bool($json['mark_required'] ?? null)) {
        $reports[$id]['comments'][] = ['comment' => $json['comment'], 'commenter_name' => 'Vamsys Robot'];
        $reports[$id]['need_reply'] = $json['mark_required'];
        $reports[$id]['updated_at'] = '2025-01-27T18:30:00Z';
        file_put_contents($file, json_encode($reports));
        return ['data' => end($reports[$id]['comments'])];
    }
    if ($reports[$id]['type'] === 'claim' && $action === 'accept-claim' && $form === null
        && is_int($json['hours'] ?? null) && is_int($json['minutes'] ?? null) && is_int($json['points'] ?? null)) {
        $reports[$id]['status'] = 'complete';
        $reports[$id]['points'] = $json['points'];
        $reports[$id]['credited_time'] = $json['hours'] * 3600 + $json['minutes'] * 60;
        file_put_contents($file, json_encode($reports));
        return ['data' => ['status' => 'complete', 'message' => 'Claim accepted successfully']];
    }
    if ($reports[$id]['type'] === 'claim' && $action === 'reject-claim' && $form === [] && $json === null) {
        $reports[$id]['status'] = 'rejected';
        $reports[$id]['points'] = $reports[$id]['bonus_sum'] = $reports[$id]['flight_length'] = $reports[$id]['credited_time'] = 0;
        file_put_contents($file, json_encode($reports));
        return null;
    }
    if ($reports[$id]['type'] !== 'claim' && $form === [] && in_array($action, ['accept', 'reject'], true)) {
        if ($id === '104') {
            throw new VaAcars\ApiFailure('Fixture landing error.', 422, providerCode: 'landing_selection_required');
        }
        $reports[$id]['status'] = $action === 'accept' ? 'accepted' : 'rejected';
        file_put_contents($file, json_encode($reports));
        return null;
    }
    throw new RuntimeException('Unexpected PIREP fixture request.');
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
csrf_from_body() {
  sed -nE 's/.*name="csrf" value="([^"]+)".*/\1/p' "$dir/body" | head -1
}
pirep_revision() {
  php -r '
    $detail = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)["detail"];
    if (!preg_match("/data-revision=\"([a-f0-9]{64})\"/", $detail, $match)) exit(1);
    echo $match[1];
  ' "$dir/body"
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
grep -qF '>Sign in to dispatch</a>' "$dir/body"
[[ $(grep -oF 'class="access-option"' "$dir/body" | wc -l) == 1 ]]
if grep -qF '>Sign in as pilot</a>' "$dir/body"; then exit 1; fi
grep -q 'https://github.com/malanquerido' "$dir/body"
grep -q "ops.css?v=$(stat -c %Y "$dir/httpdocs/ops.css")" "$dir/body"
[[ $(request 'index.php?secure' -H 'Accept: application/json') == 401 ]]
grep -q '^Content-Type: application/json' "$dir/headers"

# Prepare a signed-in OPS session without calling the identity provider.
sid=$(cd "$dir" && php <<'PHP'
<?php
require 'src/Runtime.php';
VaAcars\loadRuntime('cli');
(new VaAcars\MigrationRunner(__DIR__ . '/data'))->migrate();
$cache = new VaAcars\Cache(__DIR__ . '/data');
$cache->store('telex-last-drop', ['at' => 3600], 3600);
$cache->store('vamsys-pirep-review:fixture', ['pending' => true], 300);
(new VaAcars\OpsLog(__DIR__ . '/data'))->record('EXVOPS', 'EXV101', 'manual_in', 'Example inbound TELEX', 'received');
session_start(['save_path' => __DIR__ . '/sessions']);
$config = VaAcars\Config::load(__DIR__, useEnvironment: false);
$cipher = new VaAcars\VamsysTokenCipher($config, VaAcars\VamsysTokenCipher::OPS_SESSION);
$_SESSION = [
    'access' => [
        'encrypted_tokens' => $cipher->seal(['session_id' => session_id(), 'token' => 'fixture-ops-access', 'refresh_token' => 'fixture-ops-refresh']),
        'token_expires' => time() + 3600, 'expires' => time() + 86400, 'absolute_expiry' => time() + 604800,
    ],
    'verified_actor' => ['actor' => ['id' => '123', 'name' => 'Example Pilot', 'admin' => true], 'until' => time() + 120],
    'csrf' => 'fixture',
];
echo session_id();
PHP
)
[[ $(request 'index.php?secure' -b "VAOPS=$sid") == 401 ]]
cookie="vaops_login=$sid"
[[ $(request 'index.php?secure' -b "$cookie") == 200 ]]
grep -q 'Welcome, Example Pilot' "$dir/body"
grep -qF 'aria-label="ACARS, 1 unread TELEX message"' "$dir/body"
grep -qF 'aria-label="PIREPs, reports awaiting review"' "$dir/body"
grep -qF 'name="action" value="logout">Sign out</button>' "$dir/body"
if grep -qF 'class="session-menu"' "$dir/body"; then exit 1; fi
grep -qF 'encrypted_tokens' "$dir/sessions/sess_$sid"
if grep -Eq 'fixture-ops-(access|refresh)' "$dir/sessions/sess_$sid"; then exit 1; fi
grep -q 'Incoming message limit reached at 01:00 UTC' "$dir/body"
[[ $(request 'index.php?secure&action=message-updates' -b "$cookie") == 200 ]]
grep -q 'telexWarning.*01:00 UTC' "$dir/body"
grep -qF '"pendingPireps":true' "$dir/body"
nav_status='index.php?secure&action=navigation-updates'
[[ $(request "$nav_status" -H 'Accept: application/json') == 401 ]]
[[ $(request "$nav_status" -b "$cookie") == 200 ]]
grep -qF '{"unread":1,"pendingPireps":true}' "$dir/body"
[[ $(request 'acars?secure&settings-fixture=1&dispatcher=1' -b "$cookie" -d 'action=read&message_id=1&csrf=fixture') == 200 ]]
[[ $(request "$nav_status" -b "$cookie") == 200 ]]
grep -qF '{"unread":0,"pendingPireps":true}' "$dir/body"
[[ $(request 'acars?secure&settings-fixture=1&dispatcher=1' -b "$cookie" -d 'action=unread&message_id=1&csrf=fixture') == 200 ]]
[[ $(request 'index.php?secure' -b "$cookie") == 200 ]]
grep -q 'id="active-flights"' "$dir/body"
grep -q 'https://github.com/malanquerido' "$dir/body"
[[ $(request 'index.php?secure&view=acars' -b "$cookie") == 200 ]]
grep -q 'Incoming message limit reached at 01:00 UTC' "$dir/body"
grep -q 'messages-dashboard' "$dir/body"
[[ $(request 'index.php?secure&action=flight-info&aircraft=EXV1' -b "$cookie") == 404 ]]
for action in send resend read unread delay delete_message; do
  telex_fixture='acars?secure&settings-fixture=1'
  [[ $(request "$telex_fixture" -d "action=$action&csrf=fixture") == 401 ]]
  [[ $(request "$telex_fixture" -b "$cookie" -d "action=$action&csrf=wrong") == 403 ]]
  grep -q 'Invalid request' "$dir/body"
done

# PIREPs share OPS authorization and allow browsing with read-only credentials.
pirep_fixture='pireps?secure&pirep-fixture=1'
[[ $(request "$pirep_fixture") == 401 ]]
[[ $(request "$pirep_fixture" -b "$cookie") == 200 ]]
grep -qF 'aria-label="ACARS, 1 unread TELEX message"' "$dir/body"
grep -qF 'aria-label="PIREPs, reports awaiting review"' "$dir/body"
grep -qF 'aria-label="Details for PIREP 101">Details</button>' "$dir/body"
grep -qF 'data-updated-time' "$dir/body"
grep -qF '>Show pending</a>' "$dir/body"
grep -qF 'data-label="Pilot"' "$dir/body"
if grep -qF 'Review requires PIREP write permissions' "$dir/body"; then exit 1; fi
grep -qF 'data-label="Points">0 <small class="watch-early" title="Bonus points">+17</small></td>' "$dir/body"
grep -qF 'data-label="Points">1</td>' "$dir/body"
grep -qF 'data-label="Points">2 <small class="watch-delay" title="Bonus points">-5</small></td>' "$dir/body"
if grep -qF 'data-label="Bonus points"' "$dir/body"; then exit 1; fi
grep -qF '<th scope="col" aria-sort="descending">Filed</th>' "$dir/body"
grep -qF 'data-label="Filed">2025-01-27 1807Z</td>' "$dir/body"
grep -qF '<input type="hidden" name="before" value="next-page">' "$dir/body"
grep -qF '>Load more PIREPs</button>' "$dir/body"
if grep -qE 'class="message-pages"|data-sort-link' "$dir/body"; then exit 1; fi
if grep -q 'data-pirep-decision=' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture" -b "$cookie" -d 'csrf=fixture') == 403 ]]
[[ $(request "$pirep_fixture&action=pirep-pilot&pilot_id=456" -b "$cookie" -H 'Accept: application/json') == 200 ]]
grep -qF 'Example Dispatcher' "$dir/body"
[[ $(request "$pirep_fixture" -b "$cookie") == 200 ]]
grep -qF '<a href="https://vamsys.io/orwell/pilots/pilots/EXV456" target="_blank" rel="noopener noreferrer">Example Dispatcher</a>' "$dir/body"
[[ $(request "$pirep_fixture&action=pirep-list" -b "$cookie" -H 'Accept: application/json') == 200 ]]
grep -qE '"checkedUtc":"[0-9]{2}:[0-9]{2}"' "$dir/body"
[[ $(request "$pirep_fixture&action=pirep-list&pirep-unavailable=1" -b "$cookie" -H 'Accept: application/json') == 200 ]]
grep -qF '"fallback":false' "$dir/body"

# The worker publishes the directory only after all pages load. IDs work in the meantime.
[[ $(request "$pirep_fixture&pilot=Example&refresh-pirep-pilots=1" -b "$cookie") == 200 ]]
grep -qF 'You can search by pilot ID now.' "$dir/body"
[[ $(request "$pirep_fixture&pilot=456" -b "$cookie") == 200 ]]
grep -qF '<label>Pilot<input name="pilot" value="456"' "$dir/body"
grep -qF 'data-pirep-id="102"' "$dir/body"
if grep -qF 'data-pirep-id="101"' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture&pilot=Example&refresh-pirep-pilots=1" -b "$cookie") == 200 ]]
grep -qF 'href="./pireps?pilot=456">Example Dispatcher · EXV456 · #456</a>' "$dir/body"
grep -qF 'href="./pireps?pilot=123">Example Pilot · EXV123 · #123</a>' "$dir/body"
if grep -qF 'data-pirep-id=' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture&pilot=example+dispatcher&callsign=exv10" -b "$cookie") == 200 ]]
grep -qF 'name="pilot" value="example dispatcher"><input type="hidden" name="callsign" value="EXV10"><input type="hidden" name="before" value="next-page"' "$dir/body"
[[ $(grep -oE 'data-pirep-id="[0-9]+"' "$dir/body" | head -1) == 'data-pirep-id="102"' ]]
[[ $(request "$pirep_fixture&pilot=example+dispatcher&callsign=EXV10&before=next-page" -b "$cookie") == 200 ]]
grep -qF 'data-pirep-id="108"' "$dir/body"
if grep -qE 'data-pirep-id="(101|102)"|data-pirep-more' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture&pilot=J%C3%96RG" -b "$cookie") == 200 ]]
grep -qF 'No PIREPs match these filters.' "$dir/body"
[[ $(request "$pirep_fixture&pilot=Unknown" -b "$cookie") == 200 ]]
grep -qF 'No pilots match this name.' "$dir/body"

cp "$dir/.env" "$dir/read-only.env"
printf '\nVAMSYS_SCOPE="ops:read ops:flights:write ops:moderation:write"\n' >> "$dir/.env"
settings_fixture='settings?secure&settings-fixture=1&dispatcher=1'
dispatcher_settings='settings?secure&settings-fixture=1'
[[ $(request "$settings_fixture" -b "$cookie") == 200 ]]
grep -qF '<section id="pirep-settings"><h2>PIREPs</h2><div class="settings-toggles">' "$dir/body"
grep -qF 'aria-label="Show PIREPs management" checked' "$dir/body"
grep -qF 'aria-label="Allow only admins to manage PIREPs">' "$dir/body"
[[ $(request "$dispatcher_settings" -b "$cookie" -d 'csrf=fixture&setting=pireps_enabled') == 403 ]]
[[ $(request "$settings_fixture" -b "$cookie" -d 'csrf=wrong&setting=pireps_enabled') == 403 ]]
[[ $(request "$settings_fixture" -b "$cookie" -d 'csrf=fixture&setting=pireps_enabled') == 303 ]]
[[ $(request "$pirep_fixture" -b "$cookie") == 404 ]]
[[ $(request "$pirep_fixture&action=pirep-pilot&pilot_id=456" -b "$cookie") == 404 ]]
[[ $(request "$nav_status" -b "$cookie") == 200 ]]
grep -qF '"pendingPireps":false' "$dir/body"
[[ $(request 'index.php?secure' -b "$cookie") == 200 ]]
if grep -qF 'href="./pireps"' "$dir/body"; then exit 1; fi
[[ $(request "$settings_fixture" -b "$cookie" -d 'csrf=fixture&setting=pireps_enabled&enabled=1') == 303 ]]
[[ $(request "$settings_fixture" -b "$cookie" -H 'Accept: application/json' -d 'csrf=fixture&setting=pireps_admins_only&enabled=1') == 204 ]]
[[ $(request "$pirep_fixture" -b "$cookie") == 200 ]]
grep -qF 'aria-label="Review for PIREP 101">Review</button>' "$dir/body"
if grep -qF 'data-pirep-decision=' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture&action=pirep-detail&id=101" -b "$cookie" -H 'Accept: application/json') == 200 ]]
php -r 'echo json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)["detail"];' "$dir/body" |
  grep -qF '<dt>Filed</dt><dd>2025-01-27 1807Z</dd>'
grep -qF 'Accept for PIREP 101' "$dir/body"
grep -qF 'Reject for PIREP 101' "$dir/body"
grep -qF 'Request pilot reply' "$dir/body"
[[ $(request "$dispatcher_settings" -b "$cookie") == 200 ]]
[[ $(request "$pirep_fixture" -b "$cookie") == 200 ]]
grep -qF 'aria-label="Details for PIREP 101">Details</button>' "$dir/body"
if grep -q 'data-pirep-decision=' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture&action=pirep-detail&id=101" -b "$cookie" -H 'Accept: application/json') == 200 ]]
if grep -q 'data-pirep-decision=' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture" -b "$cookie" -d 'csrf=fixture&id=101&decision=accept&comment=Read-only') == 403 ]]
grep -qF 'Only OPS admins can manage PIREPs.' "$dir/body"
[[ $(request "$settings_fixture" -b "$cookie" -H 'Accept: application/json' -d 'csrf=fixture&setting=pireps_admins_only') == 204 ]]
[[ $(request "$dispatcher_settings" -b "$cookie") == 200 ]]
[[ $(request "$pirep_fixture&pilot_id=456&callsign=exv10&sort=-points" -b "$cookie") == 200 ]]
grep -qF 'name="pilot" value="456"><input type="hidden" name="callsign" value="EXV10"><input type="hidden" name="before" value="next-page"' "$dir/body"
[[ $(grep -oE 'data-pirep-id="[0-9]+"' "$dir/body" | head -1) == 'data-pirep-id="102"' ]]
[[ $(request "$pirep_fixture&pilot_id=456&callsign=EXV10&before=next-page" -b "$cookie") == 200 ]]
grep -qF 'EXV108' "$dir/body"
if grep -qF 'EXV101' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture&status=pending&before=next-page" -b "$cookie") == 200 ]]
[[ $(grep -oF 'class="message-origin">Manual<' "$dir/body" | wc -l) == 4 ]]

# Non-admins can inspect their own PIREPs, while the review POST checks the provider's pilot ID.
[[ $(request "$pirep_fixture&id=102" -b "$cookie") == 200 ]]
grep -qF 'aria-label="Review for PIREP 102">Review</button>' "$dir/body"
if grep -qF 'data-pirep-decision=' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture&action=pirep-detail&id=102" -b "$cookie" -H 'Accept: application/json') == 200 ]]
grep -qF 'Accept for PIREP 102\" disabled' "$dir/body"
revision=$(pirep_revision)
[[ $(request "$pirep_fixture" -b "$cookie" -d "csrf=fixture&id=102&decision=accept&revision=$revision&comment=Self-approval") == 403 ]]
grep -qF 'Only OPS admins can accept their own PIREPs or claims.' "$dir/body"
[[ $(request "$pirep_fixture&action=pirep-detail&id=102" -b "$cookie" -H 'Accept: application/json') == 200 ]]
grep -qF 'Only OPS admins can accept their own PIREPs or claims.' "$dir/body"
if grep -qF 'Self-approval' "$dir/body"; then exit 1; fi

for pair in 101:accept 102:reject 103:reply 104:accept; do
  id=${pair%:*}
  decision=${pair#*:}
  [[ $(request "$pirep_fixture&action=pirep-detail&id=$id" -b "$cookie" -H 'Accept: application/json') == 200 ]]
  revision=$(pirep_revision)
  [[ -n "$revision" ]]
  review="id=$id&revision=$revision&decision=$decision&comment=%3Cscript%3EPilot%3C%2Fscript%3E&username=EXV999"
  [[ $(request "$pirep_fixture" -b "$cookie" -d "$review") == 403 ]]
  expected=200
  if [[ $id == 104 ]]; then expected=409; fi
  review_fixture=$pirep_fixture
  if [[ $id == 101 ]]; then review_fixture+='&dispatcher=1'; fi
  [[ $(request "$review_fixture" -b "$cookie" -H 'Accept: application/json' -d "csrf=fixture&$review") == "$expected" ]]
  if [[ $id == 104 ]]; then
    grep -q 'The comment was posted. Select the landing in Orwell' "$dir/body"
  else
    grep -qF '"success":true' "$dir/body"
    [[ $(request "$pirep_fixture&id=$id" -b "$cookie") == 200 ]]
    grep -qF "aria-label=\"Details for PIREP $id\">Details</button>" "$dir/body"
  fi
  [[ $(request "$pirep_fixture" -b "$cookie" -d "csrf=fixture&$review") == 409 ]]
  [[ $(request "$pirep_fixture&action=pirep-detail&id=$id" -b "$cookie" -H 'Accept: application/json') == 200 ]]
  [[ $(grep -oF '&lt;script&gt;Pilot&lt;' "$dir/body" | wc -l) == 1 ]]
  expected_author=EXV456
  if [[ $id == 101 ]]; then expected_author=EXV123; fi
  php -r '
    $report = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)[$argv[2]];
    $comment = $report["comments"][0];
    exit($comment["comment"] === "<script>Pilot</script>\n\n— " . $argv[3] && $comment["commenter_name"] === "Vamsys Robot" ? 0 : 1);
  ' "$dir/pirep-reports.json" "$id" "$expected_author"
  case "$decision:$id" in
    accept:101) grep -qF '>Accepted<' "$dir/body" ;;
    reject:102) grep -qF '>Rejected<' "$dir/body" ;;
    reply:103) grep -qF '>Awaiting pilot<' "$dir/body" ;;
    accept:104) grep -qF '>Pending review<' "$dir/body" ;;
  esac
done
[[ $(request "$pirep_fixture&before=next-page" -b "$cookie") == 200 ]]
grep -qF 'EXV105' "$dir/body"
[[ $(grep -oF 'class="message-origin">Manual<' "$dir/body" | wc -l) == 4 ]]
grep -qF 'aria-label="Review for PIREP 105">Review</button>' "$dir/body"
if grep -qF 'data-pirep-more' "$dir/body"; then exit 1; fi
if grep -q 'data-pirep-decision=' "$dir/body"; then exit 1; fi
[[ $(request "$pirep_fixture&action=pirep-detail&id=105" -b "$cookie" -H 'Accept: application/json') == 200 ]]
grep -qF 'Accept for PIREP 105\" disabled' "$dir/body"
grep -qF 'Reject for PIREP 105' "$dir/body"
grep -qF 'Request pilot reply for PIREP 105' "$dir/body"
revision=$(pirep_revision)
[[ $(request "$pirep_fixture" -b "$cookie" -d "csrf=fixture&id=105&decision=accept&revision=$revision&comment=Example&hours=2&minutes=5&points=45") == 403 ]]
grep -qF 'Only OPS admins can accept their own PIREPs or claims.' "$dir/body"
(cd "$dir" && php <<'PHP'
<?php
require 'src/Runtime.php';
VaAcars\loadRuntime('cli');
$cache = new VaAcars\Cache(__DIR__ . '/data');
$now = time();
$pilot = ['pilot_id' => '42', 'departure' => 'EDDF', 'arrival' => 'EGLL', 'stamp' => $now,
    'sample' => ['takeoff_at' => $now - 7200, 'landing_at' => $now]];
$sources = ['vamsys' => true, 'vatsim' => true, 'ivao' => true];
$tracks = ['vatsim' => ['EXV105' => ['callsign' => 'EXV105', 'session' => 'first'] + $pilot],
    'ivao' => ['EXV106:ivao' => ['callsign' => 'EXV106', 'session' => 'second'] + $pilot]];
$matches = ['vatsim' => [9105 => ['key' => 'EXV105', 'session' => 'first', 'ready' => true]],
    'ivao' => [9106 => ['key' => 'EXV106:ivao', 'session' => 'second', 'ready' => true]]];
(new VaAcars\FlightObservations($cache))->record($sources, $tracks, $matches, $matches, [], $now);
PHP
)
for id in 105 106 107 108; do
  [[ $(request "$pirep_fixture&action=pirep-detail&id=$id" -b "$cookie" -H 'Accept: application/json') == 200 ]]
  grep -qF '>Manual<' "$dir/body"
  grep -qF "https:\/\/vamsys.io\/orwell\/flight-centre\/pireps\/$id\/review" "$dir/body"
  grep -qF '>View attachments in Orwell<\/a>' "$dir/body"
  grep -qF '<p class=\"muted\"><a href=\"https:\/\/vamsys.io\/orwell' "$dir/body"
  case "$id" in
    105) grep -qF '2h 00m (VATSIM estimate)' "$dir/body"
         grep -qF 'data-claim-hours=\"2\" data-claim-minutes=\"0\"' "$dir/body"
         grep -qF '&lt;b&gt;Manual flight evidence&lt;\/b&gt;' "$dir/body"
         grep -qF 'https:\/\/example.com\/claim-proof' "$dir/body" ;;
    106) grep -qF '2h 00m (IVAO estimate)' "$dir/body" ;;
    107) grep -qF 'Claimed elapsed time' "$dir/body"
         grep -qF 'data-claim-hours=\"0\" data-claim-minutes=\"37\"' "$dir/body" ;;
    108) grep -qF 'Claimed elapsed time' "$dir/body"
         grep -qF 'data-claim-hours=\"2\" data-claim-minutes=\"0\"' "$dir/body" ;;
  esac
done
[[ $(request "$pirep_fixture&action=pirep-detail&id=108&invalid-claim" -b "$cookie" -H 'Accept: application/json') == 200 ]]
if grep -qF 'data-claim-hours' "$dir/body"; then exit 1; fi

# Claims use their own decision endpoints and the reviewer supplies the full award.
[[ $(request "$pirep_fixture&action=pirep-detail&id=105" -b "$cookie" -H 'Accept: application/json') == 200 ]]
revision=$(pirep_revision)
claim_review="csrf=fixture&id=105&decision=accept&revision=$revision&comment=Verified+flight"
[[ $(request "$pirep_fixture&dispatcher=1" -b "$cookie" -H 'Accept: application/json' -d "$claim_review") == 422 ]]
grep -qF 'Enter whole numbers for the claim award.' "$dir/body"
[[ $(request "$pirep_fixture&dispatcher=1" -b "$cookie" -H 'Accept: application/json' -d "$claim_review&hours=25&minutes=5&points=45") == 422 ]]
[[ $(request "$pirep_fixture&dispatcher=1" -b "$cookie" -H 'Accept: application/json' -d "$claim_review&hours=2&minutes=61&points=45") == 422 ]]
[[ $(request "$pirep_fixture&dispatcher=1" -b "$cookie" -H 'Accept: application/json' -d "$claim_review&hours=2&minutes=5&points=-1") == 422 ]]
[[ $(request "$pirep_fixture&dispatcher=1" -b "$cookie" -H 'Accept: application/json' -d "$claim_review&hours=2&minutes=5&points=45") == 200 ]]
grep -qF 'Claim accepted.' "$dir/body"
[[ $(request "$pirep_fixture&status=complete" -b "$cookie") == 200 ]]
grep -qF 'aria-label="Details for PIREP 105">Details</button>' "$dir/body"
grep -qF 'data-label="Points">45</td>' "$dir/body"
[[ $(request "$pirep_fixture&action=pirep-detail&id=105" -b "$cookie" -H 'Accept: application/json') == 200 ]]
grep -qF '<dt>Credited time<\/dt><dd>2h 05m<\/dd>' "$dir/body"
[[ $(grep -oF 'Verified flight' "$dir/body" | wc -l) == 1 ]]

for pair in 106:reject 107:reply; do
  id=${pair%:*}
  decision=${pair#*:}
  [[ $(request "$pirep_fixture&action=pirep-detail&id=$id" -b "$cookie" -H 'Accept: application/json') == 200 ]]
  revision=$(pirep_revision)
  [[ $(request "$pirep_fixture" -b "$cookie" -H 'Accept: application/json' -d "csrf=fixture&id=$id&revision=$revision&decision=$decision&comment=Review+note") == 200 ]]
  [[ $(request "$pirep_fixture&action=pirep-detail&id=$id" -b "$cookie" -H 'Accept: application/json') == 200 ]]
  if grep -qF 'data-pirep-decision=' "$dir/body"; then exit 1; fi
  case "$decision" in
    reject) grep -qF '>Rejected<' "$dir/body"; grep -qF '<dt>Credited time<\/dt><dd>0h 00m<\/dd>' "$dir/body" ;;
    reply) grep -qF '>Awaiting pilot<' "$dir/body" ;;
  esac
done
mv "$dir/read-only.env" "$dir/.env"
(cd "$dir" && php <<'PHP'
<?php
require 'src/Runtime.php';
VaAcars\loadRuntime('cli');
(new VaAcars\Cache(__DIR__ . '/data'))->expire('ops-flight-observation:9105:vatsim');
PHP
)
[[ $(request "$pirep_fixture&action=pirep-detail&id=105" -b "$cookie" -H 'Accept: application/json') == 200 ]]
grep -qF '>0h 30m<' "$dir/body"

# NEXT defaults to enabled with the required Pilot scopes and the Admin preference persists.
next_toggle='csrf=fixture&setting=telex_toggle&telex_name=NEXT'
[[ $(request "$settings_fixture" -b "$cookie") == 200 ]]
grep -qF 'aria-label="ACARS, 1 unread TELEX message"' "$dir/body"
grep -qF 'aria-label="PIREPs, reports awaiting review"' "$dir/body"
grep -q 'disabled.*data-disabled-reason="Include flights:read, flights:write and identity:networks in VAMSYS_PILOT_SCOPE' "$dir/body"
[[ $(request "$settings_fixture" -b "$cookie" -d "$next_toggle&enabled=1") == 409 ]]
[[ $(request 'vamsys?secure') == 404 ]]

# Notification checkboxes save independently of the remaining personal preferences.
[[ $(request "$settings_fixture" -b "$cookie" -H 'Accept: application/json' -d 'csrf=fixture&setting=alerts') == 204 ]]
[[ $(request "$settings_fixture" -b "$cookie" -H 'Accept: application/json' -d 'csrf=fixture&setting=system_alerts&enabled=1') == 204 ]]
[[ $(request "$settings_fixture" -b "$cookie" -H 'Accept: application/json' -d 'csrf=fixture&setting=personal&quiet_start=22:00&quiet_end=06:00&page_size=40&refresh_seconds=120') == 204 ]]
[[ $(request "$settings_fixture" -b "$cookie") == 200 ]]
grep -qF 'aria-label="Show unread message count in the browser tab">' "$dir/body"
grep -qF 'aria-label="Show system notifications for new messages" checked>' "$dir/body"
grep -qF 'name="quiet_start" value="22:00"' "$dir/body"

cp "$dir/.env" "$dir/base.env"
printf '\nVAMSYS_PILOT_SCOPE="identity:basic identity:networks pilot:read flights:read flights:write"\n' >> "$dir/.env"
# The public home page offers both role-specific entry points without creating a session.
[[ $(request '?secure') == 401 ]]
grep -qF 'href="https://ops.example.com/?action=login">Sign in to dispatch</a>' "$dir/body"
grep -qF 'href="https://ops.example.com/vamsys">Sign in as pilot</a>' "$dir/body"
[[ $(grep -oF 'class="access-option"' "$dir/body" | wc -l) == 2 ]]
grep -q '</svg>Pilot</h3>.*</svg>Dispatch</h3>' "$dir/body"
grep -qF 'For authorized dispatchers and administrators.' "$dir/body"
grep -qF 'No staff access needed.' "$dir/body"
if grep -qi '^Set-Cookie:' "$dir/headers"; then exit 1; fi
[[ $(request 'index.php?secure' -b "$cookie") == 200 ]]
grep -qF 'href="https://ops.example.com/vamsys" title="Pilot access and next flight">Pilot</a>' "$dir/body"

[[ $(request "$settings_fixture" -b "$cookie") == 200 ]]
grep -qF 'name="telex_name" value="NEXT"><label class="filter-toggle"><input type="checkbox" name="enabled" value="1" checked' "$dir/body"
grep -qF '<div class="personal-settings"><div class="settings-fields"><div class="settings-toggles"><form method="post" class="setting" data-save="navigate"' "$dir/body"
grep -qF 'Allow creation of vAMSYS bookings for me' "$dir/body"
grep -q 'disabled checked.*data-disabled-reason="METAR requests' "$dir/body"
[[ $(request "$settings_fixture" -b "$cookie" -H 'Accept: application/json' -d "$next_toggle") == 204 ]]
[[ $(request 'vamsys?secure') == 404 ]]
[[ $(request "$settings_fixture" -b "$cookie" -H 'Accept: application/json' -d "$next_toggle&enabled=1") == 204 ]]
cp "$dir/.env" "$dir/configured.env"
printf '\nHOPPIE_LOGON_VATSIM=""\n' >> "$dir/.env"
[[ $(request "$settings_fixture" -b "$cookie") == 200 ]]
grep -q 'data-disabled-reason="Set HOPPIE_LOGON_VATSIM or HOPPIE_LOGON_IVAO in .env."> Enable automatic TELEX' "$dir/body"
[[ $(request "$settings_fixture" -b "$cookie" -d 'csrf=fixture&setting=automatic_acars&enabled=1') == 409 ]]
mv "$dir/configured.env" "$dir/.env"

[[ $(request 'index.php?secure' -b "$cookie" -d 'action=logout&csrf=wrong') == 403 ]]
[[ $(request 'index.php?secure' -b "$cookie" -d 'action=logout&csrf=fixture') == 303 ]]
[[ $(request 'index.php?secure' -b "$cookie") == 401 ]]

# Exercise the vAMSYS connection page without contacting vAMSYS.
vamsys_session=$(cd "$dir" && php <<'PHP'
<?php
require 'src/Runtime.php';
VaAcars\loadRuntime('ops');
$config = VaAcars\Config::load(__DIR__, useEnvironment: false);
$connection = (new VaAcars\VamsysPilotConnections($config))->connect('789', '1', [
    'token' => 'offline-fixture', 'refresh_token' => 'offline-refresh-fixture', 'token_expires' => time() + 3600,
]);
mkdir(__DIR__ . '/sessions/vamsys');
session_start(['save_path' => __DIR__ . '/sessions/vamsys']);
$_SESSION = ['connection' => $connection, 'csrf' => 'vamsys-fixture'];
echo session_id();
PHP
)
[[ $(request 'VAMSYS?secure' -b "VAOPSNEXT=$vamsys_session") == 200 ]]
grep -q 'Verify your vAMSYS identity and allow OPS to create onward bookings on your behalf. This does not grant dispatch access.' "$dir/body"
grep -qF 'class="button-row" method="post"' "$dir/body"
grep -qF 'class="access-options access-options-single"' "$dir/body"
grep -qF 'class="access-portal pilot-connection" aria-labelledby="page-title"><header class="heading"><h2 tabindex="-1" id="page-title">Booking, Briefing &amp; Pilot Identity</h2></header>' "$dir/body"
grep -qF 'name="action" value="allow">Authenticate</button></form><p>Once connected,' "$dir/body"
if grep -qF 'data-pilot-refresh' "$dir/body"; then exit 1; fi
if grep -qF '<h3>Next flight</h3>' "$dir/body"; then exit 1; fi
if grep -qF 'https://dispatch.simbrief.com/home' "$dir/body"; then exit 1; fi
grep -q 'href="/ops.css?' "$dir/body"
vamsys_cookie=$(sed -nE 's/^Set-Cookie: (vaops_vamsys=[^;]*);.*/\1/p' "$dir/headers")
vamsys_csrf=$(sed -nE 's/.*name="csrf" value="([^"]+)".*/\1/p' "$dir/body")
[[ -n "$vamsys_cookie" && -n "$vamsys_csrf" ]]
[[ $(request 'vamsys?secure' -b "$vamsys_cookie" -d 'action=allow&csrf=wrong') == 403 ]]
[[ $(request 'vamsys?secure' -b "$vamsys_cookie" -d "action=allow&csrf=$vamsys_csrf") == 303 ]]
grep -q 'Location: https://vamsys.io/oauth/authorize?.*flights%3Awrite.*identity%3Anetworks' "$dir/headers"
grep -q 'client_id=fixture.*redirect_uri=https%3A%2F%2Fops.example.com%2F' "$dir/headers"
[[ $(request '?secure&state=vamsys-wrong&code=fixture' -b "$vamsys_cookie") == 403 ]]
grep -q 'The vAMSYS request was declined or has expired.' "$dir/body"

[[ $(request 'vamsys?secure&state=wrong&code=fixture' -b "$vamsys_cookie") == 403 ]]
[[ $(request 'vamsys?secure' -b "$vamsys_cookie" -d "action=allow&csrf=$vamsys_csrf") == 303 ]]
vamsys_state=$(sed -nE 's/^Location: .*&state=(vamsys-[0-9a-f]{64})&.*/\1/p' "$dir/headers")
[[ -n "$vamsys_state" ]]
[[ $(request "?secure&state=$vamsys_state&code=fixture-authorized" -b "$vamsys_cookie") == 303 ]]
grep -q '^Location: https://ops.example.com/vamsys' "$dir/headers"
pilot_cookie=$(sed -nE 's/^Set-Cookie: (vaops_vamsys=[^;]*);.*/\1/p' "$dir/headers")
[[ $(request 'vamsys?secure' -b "$pilot_cookie") == 200 ]]
grep -q 'Connection established' "$dir/body"
grep -qF '<span class="welcome">Welcome, Example Dispatcher</span><a class="button nav-button" href="/">Example ACARS &amp; OPS</a>' "$dir/body"
grep -qF 'name="action" value="logout">Sign out</button>' "$dir/body"
grep -qF 'Your vAMSYS profile has no VATSIM or IVAO ID.' "$dir/body"
grep -qF 'target="_blank" rel="noopener noreferrer" href="https://vamsys.io/user/social">Set network ID</a>' "$dir/body"
if grep -qF 'While airborne, send <code class="telex-text">NEXT EDDF' "$dir/body"; then exit 1; fi
[[ $(request 'index.php?secure' -b "$pilot_cookie") == 401 ]]
grep -qF '>Sign in as pilot</a>' "$dir/body"
if grep -qF 'Welcome,' "$dir/body"; then exit 1; fi
[[ $(request 'index.php?secure' -b "vaops_login=${pilot_cookie#vaops_vamsys=}") == 401 ]]
[[ ! -e "$dir/sessions/sess_${pilot_cookie#vaops_vamsys=}" ]]

booking_only_session=$(cd "$dir" && php <<'PHP'
<?php
require 'src/Runtime.php';
VaAcars\loadRuntime('ops');
$config = VaAcars\Config::load(__DIR__, useEnvironment: false);
$connection = (new VaAcars\VamsysPilotConnections($config))->connect('456', '1', [
    'token' => 'offline-booking-consent', 'refresh_token' => 'offline-booking-refresh', 'token_expires' => time() + 3600,
    'scope' => 'identity:basic pilot:read flights:read flights:write',
]);
session_start(['save_path' => __DIR__ . '/sessions/vamsys']);
$_SESSION = ['connection' => $connection, 'csrf' => 'booking-only-fixture'];
echo session_id();
PHP
)
[[ $(request 'vamsys?secure' -b "vaops_vamsys=$booking_only_session") == 200 ]]
grep -qF 'name="action" value="reconnect">Reconnect</button>' "$dir/body"
[[ $(request 'vamsys?secure' -b "vaops_vamsys=$booking_only_session" -d 'action=reconnect&csrf=booking-only-fixture') == 303 ]]
grep -q 'Location: https://vamsys.io/oauth/authorize?.*identity%3Anetworks' "$dir/headers"
booking_only_state=$(sed -nE 's/^Location: .*&state=(vamsys-[0-9a-f]{64})&.*/\1/p' "$dir/headers")
[[ -n "$booking_only_state" ]]
[[ $(request "?secure&state=$booking_only_state&code=fixture-authorized" -b "vaops_vamsys=$booking_only_session") == 303 ]]
grep -q '^Location: https://ops.example.com/vamsys' "$dir/headers"

[[ $(request 'vamsys?secure' -b "vaops_vamsys=$vamsys_session") == 200 ]]
grep -qF 'Connection established.' "$dir/body"
grep -qF 'While airborne, send <code class="telex-text">NEXT EDDF</code> by TELEX to book your next leg to EDDF.' "$dir/body"
grep -qF '<div class="access-options"><div class="access-option"><h3>Next flight</h3>' "$dir/body"
grep -qF '<dt>C/S</dt><dd>—</dd>' "$dir/body"
grep -qF 'Your next booking will appear here once created.</p><p>While airborne, send <code class="telex-text">NEXT EDDF</code>' "$dir/body"
grep -qF '<span class="welcome">Welcome, Jörg Lévesque</span><form' "$dir/body"
if grep -qF 'href="/">Example ACARS &amp; OPS</a>' "$dir/body"; then exit 1; fi
if grep -qF 'Back to OPS home' "$dir/body"; then exit 1; fi
grep -qF 'data-pilot-refresh data-refresh-seconds="60"' "$dir/body"
grep -qF 'src="ops.js?' "$dir/body"
grep -qF 'Your vAMSYS profile has no IVAO ID.' "$dir/body"
grep -qF 'target="_blank" rel="noopener noreferrer" href="https://vamsys.io/phoenix/flight-center/book">Create booking</a>' "$dir/body"
grep -qF 'target="_blank" rel="noopener noreferrer" href="https://dispatch.simbrief.com/home">SimBrief</a>' "$dir/body"
if grep -qF 'https://vats.im/vdgs' "$dir/body"; then exit 1; fi
grep -qF 'target="_blank" rel="noopener noreferrer" href="https://vamsys.io/user/social">Set network ID</a>' "$dir/body"
grep -qF 'name="action" value="disconnect">Disconnect</button>' "$dir/body"
[[ $(request 'vamsys?secure&booking-unavailable' -b "vaops_vamsys=$vamsys_session") == 200 ]]
grep -qF 'Booking details are temporarily unavailable.' "$dir/body"
if grep -qF '>Create booking</a>' "$dir/body"; then exit 1; fi
(cd "$dir" && php -r 'require "src/Runtime.php"; VaAcars\loadRuntime("ops"); (new VaAcars\Settings(__DIR__ . "/data"))->setTelexEnabled("NEXT", false);')
[[ $(request '?secure') == 401 ]]
if grep -qF '>Sign in as pilot</a>' "$dir/body"; then exit 1; fi
[[ $(request '?secure' -b "vaops_vamsys=$vamsys_session") == 401 ]]
grep -qF '>Manage pilot access</a>' "$dir/body"
[[ $(request 'vamsys?secure') == 404 ]]
[[ $(request 'vamsys?secure' -b "vaops_vamsys=$vamsys_session") == 200 ]]
grep -qF 'Next flight booking is disabled.' "$dir/body"
if grep -qF '<code class="telex-text">NEXT EDDF</code>' "$dir/body"; then exit 1; fi
[[ $(request 'vamsys?secure' -b "vaops_vamsys=$vamsys_session" -d 'action=disconnect&csrf=vamsys-fixture') == 303 ]]
[[ $(request 'vamsys?secure' -b "vaops_vamsys=$vamsys_session") == 404 ]]

# OPS consent is automatic only for a complete grant and stays disabled after either opt-out.
(cd "$dir" && php -r 'require "src/Runtime.php"; VaAcars\loadRuntime("ops"); (new VaAcars\Settings(__DIR__ . "/data"))->setTelexEnabled("NEXT", true);')
rm "$dir/data/login.limit"
ops_login() {
  [[ $(request 'index.php?secure&action=login') == 303 ]]
  grep -q 'Location: https://vamsys.io/oauth/authorize?.*flights%3Awrite' "$dir/headers"
  ops_cookie=$(sed -nE 's/^Set-Cookie: (vaops_login=[^;]*);.*/\1/p' "$dir/headers")
  local state
  state=$(sed -nE 's/^Location: .*&state=([0-9a-f]{64})&.*/\1/p' "$dir/headers")
  [[ -n "$ops_cookie" && -n "$state" ]]
  [[ $(request "?secure&state=$state&code=fixture-authorized&dispatcher=1${1:-}" -b "$ops_cookie") == 303 ]]
  ops_cookie=$(sed -nE 's/^Set-Cookie: (vaops_login=[^;]*);.*/\1/p' "$dir/headers")
  dispatcher_vamsys_cookie=$(sed -nE 's/^Set-Cookie: (vaops_vamsys=[^;]*);.*/\1/p' "$dir/headers")
  [[ -n "$ops_cookie" ]]
}
ops_login '&partial-grant=1'
[[ -z "$dispatcher_vamsys_cookie" ]]
ops_session_file="$dir/sessions/sess_${ops_cookie#vaops_login=}"
grep -qF 'encrypted_tokens' "$ops_session_file"
if grep -Eq 'offline-shared-(access|refresh)' "$ops_session_file"; then exit 1; fi
[[ $(request "$settings_fixture" -b "$ops_cookie") == 200 ]]
ops_login
[[ -n "$dispatcher_vamsys_cookie" ]]
ops_session_file="$dir/sessions/sess_${ops_cookie#vaops_login=}"
grep -qF 'pilot_connection' "$ops_session_file"
if grep -Eq 'encrypted_tokens|offline-shared-(access|refresh)' "$ops_session_file"; then exit 1; fi
[[ $(request 'vamsys?secure' -b "$dispatcher_vamsys_cookie") == 200 ]]
grep -qF 'Connection established.' "$dir/body"
[[ $(request "$settings_fixture" -b "$ops_cookie") == 200 ]]
grep -qF 'name="setting" value="booking_access"><label class="filter-toggle"><input type="checkbox" name="enabled" value="1" checked' "$dir/body"
first_ops_cookie=$ops_cookie
first_pilot_cookie=$dispatcher_vamsys_cookie
first_csrf=$(csrf_from_body)
[[ -n "$first_csrf" ]]
# A second browser keeps the first dispatcher and pilot sessions valid; logout is browser-specific.
ops_login
[[ -n "$dispatcher_vamsys_cookie" && "$first_ops_cookie" != "$ops_cookie" ]]
[[ $(request "$settings_fixture" -b "$first_ops_cookie") == 200 ]]
for pilot_cookie in "$first_pilot_cookie" "$dispatcher_vamsys_cookie"; do
  [[ $(request 'vamsys?secure' -b "$pilot_cookie") == 200 ]]
  grep -qF 'Connection established.' "$dir/body"
  grep -qF '<span class="welcome">Welcome, Example Pilot <span class="muted">(Admin)</span></span><a class="button nav-button" href="/">Example ACARS &amp; OPS</a>' "$dir/body"
done
# Pilot sign-out ends only that browser's pilot session, not the shared grant or dispatcher login.
[[ $(request 'vamsys?secure' -b "$first_pilot_cookie") == 200 ]]
pilot_csrf=$(csrf_from_body)
[[ $(request 'vamsys?secure' -b "$first_pilot_cookie" -d 'action=logout&csrf=wrong') == 403 ]]
[[ $(request 'vamsys?secure' -b "$first_pilot_cookie" -d "action=logout&csrf=$pilot_csrf") == 303 ]]
grep -q '^Location: https://ops.example.com/vamsys' "$dir/headers"
[[ ! -e "$dir/sessions/vamsys/sess_${first_pilot_cookie#vaops_vamsys=}" ]]
[[ $(request 'vamsys?secure' -b "$first_pilot_cookie") == 200 ]]
grep -qF 'value="allow">Authenticate' "$dir/body"
[[ $(request 'vamsys?secure' -b "$dispatcher_vamsys_cookie") == 200 ]]
grep -qF 'Connection established.' "$dir/body"
[[ $(request "$settings_fixture" -b "$first_ops_cookie") == 200 ]]
grep -qF 'name="setting" value="booking_access"><label class="filter-toggle"><input type="checkbox" name="enabled" value="1" checked' "$dir/body"
[[ $(request 'index.php?secure' -b "$first_ops_cookie" -d "action=logout&csrf=$first_csrf") == 303 ]]
[[ $(request 'index.php?secure' -b "$first_ops_cookie") == 401 ]]
[[ $(request "$settings_fixture" -b "$ops_cookie") == 200 ]]
ops_csrf=$(csrf_from_body)
[[ $(request "$settings_fixture" -b "$ops_cookie" -d 'setting=booking_access&csrf=wrong') == 403 ]]
[[ $(request "$settings_fixture" -b "$ops_cookie" -H 'Accept: application/json' -d "setting=booking_access&csrf=$ops_csrf") == 200 ]]
grep -qF 'settings?notice=booking-access-disabled' "$dir/body"
# Disabling booking access must keep the original dispatcher cookie and encrypted credentials.
[[ $(request 'index.php?secure' -b "$ops_cookie") == 200 ]]
ops_session_file="$dir/sessions/sess_${ops_cookie#vaops_login=}"
grep -qF 'encrypted_tokens' "$ops_session_file"
if grep -Eq 'pilot_connection|offline-shared-(access|refresh)' "$ops_session_file"; then exit 1; fi
[[ $(request 'vamsys?secure' -b "$dispatcher_vamsys_cookie") == 200 ]]
grep -qF 'value="allow">Authenticate' "$dir/body"
# Re-enabling requires a fresh booking grant, not a second dispatcher login.
[[ $(request "$settings_fixture" -b "$ops_cookie") == 200 ]]
ops_csrf=$(csrf_from_body)
grep -qF 'name="setting" value="booking_access"><label class="filter-toggle"><input type="checkbox" name="enabled" value="1">' "$dir/body"
for grant in 'partial' 'different-account' 'full'; do
  [[ $(request "$settings_fixture" -b "$ops_cookie" -d "setting=booking_access&csrf=$ops_csrf&enabled=1") == 303 ]]
  grep -q 'Location: https://vamsys.io/oauth/authorize?.*flights%3Awrite' "$dir/headers"
  consent_cookie=$(sed -nE 's/^Set-Cookie: (vaops_vamsys=[^;]*);.*/\1/p' "$dir/headers")
  consent_state=$(sed -nE 's/^Location: .*&state=(vamsys-[0-9a-f]{64})&.*/\1/p' "$dir/headers")
  [[ -n "$consent_cookie" && -n "$consent_state" ]]
  callback="?secure&state=$consent_state&code=fixture-authorized"
  if [[ "$grant" == partial ]]; then callback+='&dispatcher=1&partial-grant=1'; fi
  if [[ "$grant" == full ]]; then callback+='&dispatcher=1'; fi
  [[ $(request "$callback" -b "$consent_cookie") == 303 ]]
  if [[ "$grant" == full ]]; then
    grep -q '^Location: /settings?notice=booking-access-enabled' "$dir/headers"
    dispatcher_vamsys_cookie=$(sed -nE 's/^Set-Cookie: (vaops_vamsys=[^;]*);.*/\1/p' "$dir/headers")
  else
    grep -q '^Location: /settings?notice=booking-access-denied' "$dir/headers"
  fi
done
[[ -n "$dispatcher_vamsys_cookie" ]]
[[ $(request "$settings_fixture" -b "$ops_cookie") == 200 ]]
grep -qF 'name="setting" value="booking_access"><label class="filter-toggle"><input type="checkbox" name="enabled" value="1" checked' "$dir/body"
[[ $(request 'vamsys?secure' -b "$dispatcher_vamsys_cookie") == 200 ]]
disconnect_csrf=$(csrf_from_body)
[[ $(request 'vamsys?secure' -b "$dispatcher_vamsys_cookie" -d "action=disconnect&csrf=$disconnect_csrf") == 303 ]]
[[ $(request "$settings_fixture" -b "$ops_cookie") == 200 ]]
grep -qF 'name="setting" value="booking_access"><label class="filter-toggle"><input type="checkbox" name="enabled" value="1">' "$dir/body"
ops_login
[[ -z "$dispatcher_vamsys_cookie" ]]

[[ $(request "$settings_fixture" -b "$ops_cookie") == 200 ]]
ops_csrf=$(csrf_from_body)
[[ -n "$ops_csrf" ]]
[[ $(request 'acars?secure&settings-fixture=1&dispatcher=1&banned=1' -b "$ops_cookie" -d "action=send&csrf=$ops_csrf") == 403 ]]
grep -qF 'This vAMSYS pilot account is not authorized to use OPS.' "$dir/body"

mv "$dir/base.env" "$dir/.env"
[[ $(request 'index.php?secure&action=login') == 303 ]]
grep -q 'scope=identity%3Abasic%20pilot%3Aread&' "$dir/headers"
for endpoint in login api; do
  if [[ $(date +%S) == 59 ]]; then sleep 1; fi
  printf '{"minute":%s,"total":1200,"clients":{}}' "$(( $(date +%s) / 60 ))" >"$dir/data/$endpoint.limit"
  page='index.php?secure&action=login'
  if [[ "$endpoint" == api ]]; then page='api.php?resource=events'; fi
  [[ $(request "$page") == 429 ]]
  grep -q '^Retry-After: ' "$dir/headers"
done

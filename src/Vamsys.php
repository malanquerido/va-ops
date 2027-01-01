<?php

declare(strict_types=1);

namespace VaAcars;

final class Vamsys
{
    public const PIREP_REVIEW_FILTER = ['status' => 'failed', 'need_reply' => 'false'];
    public const PIREP_LIST_REFRESH = 300;
    public const PIREP_LIST_MAX_AGE = 1800;
    private const PIREP_LIST_MANUAL_REFRESH = 30;
    private const BASE_URL = 'https://vamsys.io';
    private const PILOT_DIRECTORY_MAX_AGE = 86400;
    private const FLEET_MAX_AGE = 86400;
    private const FLEET_COOLDOWN = 60;
    private const FLEET_REFRESH_LEASE = 600;
    private ?array $pirepPilotDirectory = null;

    public function __construct(
        private Http $http,
        private Cache $cache,
        private string $clientId,
        private string $secret,
        private string $scope
    ) {
    }

    public function flights(): array
    {
        $response = $this->get('vAMSYS flight map', '/flight-map');
        if (!is_array($response['data'] ?? null) || !array_is_list($response['data'])) {
            throw new ApiFailure('vAMSYS flight map: missing flight list.', service: 'vAMSYS flight map');
        }
        $observedAt = time();
        return array_map(static fn (array $flight): array => ['observed_at' => $observedAt] + $flight,
            array_filter($response['data'], 'is_array'));
    }

    /** @return array{checked: int, bookings: array}|null */
    public function currentBookings(int $now, \Closure $report): ?array
    {
        $key = 'vamsys-current-bookings:' . $this->clientId;
        $cached = $this->cache->cached($key);
        if ($cached !== null && $cached['checked'] > $now - 120) {
            return $cached;
        }
        try {
            $bookings = iterator_to_array($this->pages('vAMSYS current bookings', '/bookings', ['filter[status]' => 'current']), false);
            $snapshot = ['checked' => $now, 'bookings' => $bookings];
            $this->cache->store($key, $snapshot, 300);
            return $snapshot;
        } catch (ApiFailure $error) {
            $report($error->getMessage(), $error);
            return $cached;
        }
    }

    public function booking(string $id): array
    {
        $response = $this->get('vAMSYS NEXT source booking', '/bookings/' . $id);
        return $response['data'] ?? $response;
    }

    public function bookingAircraft(string $fleetId, string $aircraftId): array
    {
        $response = $this->get('vAMSYS NEXT aircraft', "/fleet/{$fleetId}/aircraft/{$aircraftId}");
        return $response['data'] ?? $response;
    }

    public function nextRoutes(string $origin, string $destination, string $fleet, int $departure): array
    {
        $query = [
            'filter[departure_id]' => $origin,
            'filter[arrival_id]' => $destination,
            'filter[fleet_id]' => $fleet,
            'filter[service_day]' => strtolower(gmdate('l', $departure)),
            'filter[hidden]' => 'false',
            'page[size]' => 50,
        ];
        $routes = [];
        foreach ($this->pages('vAMSYS NEXT routes', '/routes', $query) as $route) {
            if (count($routes) >= 100) {
                throw new ApiFailure('vAMSYS NEXT routes: too many matches.');
            }
            $routes[] = $route;
        }
        return $routes;
    }

    public function nextBookingCandidates(string $pilot, array $request, int $requestedAt): array
    {
        $response = $this->get('vAMSYS NEXT booking lookup', '/bookings', [
            'filter[status]' => 'current',
            'filter[pilot_id]' => $pilot,
            'filter[aircraft_id]' => $request['aircraft_id'],
            'filter[created_at][gte]' => gmdate(DATE_ATOM, $requestedAt - 60),
            'page[size]' => 50,
        ]);
        if (!is_array($response['data'] ?? null) || !empty($response['meta']['next_cursor'])) {
            throw new ApiFailure('vAMSYS NEXT booking lookup: incomplete results.');
        }
        return $response['data'];
    }

    /** @param 'pilot'|'airport'|'fleet' $kind */
    public function bookingReference(string $kind, string $id): array
    {
        if ($kind === 'pilot') {
            return $this->pilot($id) ?? [];
        }
        $endpoint = match ($kind) {
            'airport' => '/airports/' . $id,
            'fleet' => '/fleet/' . $id,
        };
        $data = $this->get('vAMSYS booking references', $endpoint)['data'] ?? null;
        return is_array($data) ? $data : [];
    }

    /** @param 'pilot'|'airport'|'fleet'|'aircraft' $kind */
    public function cachedBookingReference(string $kind, mixed $id, mixed $fleetId = null, ?int &$remaining = null): array
    {
        if (!validBookingId($id) || ($kind === 'aircraft' && !validBookingId($fleetId))) {
            return [];
        }
        $key = "vamsys-booking-reference:{$kind}:{$id}" . ($kind === 'aircraft' ? ':' . $fleetId : '');
        $cached = $this->cache->cached($key);
        if ($cached !== null) {
            return $cached;
        }
        if ($remaining !== null) {
            if ($remaining < 1) {
                return [];
            }
            --$remaining;
        }
        $data = $kind === 'aircraft' ? $this->bookingAircraft((string) $fleetId, (string) $id)
            : $this->bookingReference($kind, (string) $id);
        $fields = array_intersect_key($data, ['icao' => true, 'code' => true, 'username' => true, 'name' => true, 'registration' => true]);
        $this->cache->store($key, $fields, $fields === [] ? 300 : ($kind === 'aircraft' ? 3600 : 86400));
        return $fields;
    }

    public function airportId(string $icao): ?string
    {
        $response = $this->get('vAMSYS timetable airports', '/airports', ['filter[icao]' => $icao]);
        foreach ($response['data'] ?? [] as $row) {
            if (icaoCode($row['icao'] ?? null) === $icao && validBookingId($row['id'] ?? null)) {
                return (string) $row['id'];
            }
        }
        return null;
    }

    public function scheduledRoutes(string $id, ?string $cursor): array
    {
        $query = ['filter[departure_id]' => $id, 'filter[type]' => 'scheduled', 'filter[hidden]' => 'false', 'page[size]' => 50];
        if ($cursor !== null) {
            $query['page[cursor]'] = $cursor;
        }
        $service = 'vAMSYS timetable routes';
        $page = $this->get($service, '/routes', $query);
        $next = $page['meta']['next_cursor'] ?? null;
        if (!is_array($page['data'] ?? null) || !array_is_list($page['data'])
            || ($next !== null && (!is_string($next) || $next === '' || $next === $cursor))) {
            throw new ApiFailure("{$service}: invalid page.", service: $service);
        }
        return $page;
    }

    /** @param array<string, string> $filters
     *  @return array{data: list<array>, next: ?string, received: int, page_key: string, fallback?: true} */
    public function pireps(int $size, string $cursor, array $filters, bool $refresh = false): array
    {
        ksort($filters);
        $generation = $this->cache->cached('vamsys-pirep-generation:' . $this->clientId)['value'] ?? '';
        $pageKey = hash('sha256', json_encode([$this->clientId, $this->scope, $generation, $size, $cursor, $filters], JSON_THROW_ON_ERROR));
        $key = 'vamsys-pireps:' . $pageKey;
        $retryKey = $key . ':retry';
        $maxAge = $refresh ? self::PIREP_LIST_MANUAL_REFRESH : self::PIREP_LIST_REFRESH;
        $cached = $this->cache->cached($key);
        if ($cached !== null && $cached['received'] > time() - $maxAge) {
            return $cached + ['page_key' => $pageKey];
        }

        $service = 'vAMSYS PIREPs';
        try {
            // Share the refresh attempt across browser requests and the worker, even during an outage.
            if (!$this->cache->claim($retryKey, self::PIREP_LIST_REFRESH)) {
                throw new ApiFailure('The PIREP list is temporarily unavailable. Try again shortly.', 503, $service);
            }
            $cached = $this->cache->cached($key) ?? $cached;
            if ($cached === null || $cached['received'] <= time() - $maxAge) {
                $cached = $this->fetchPirepPage($service, $size, $cursor, $filters)
                    + ['received' => time(), 'generation' => $generation];
                $this->cache->store($key, $cached, self::PIREP_LIST_MAX_AGE);
            }
            $this->cache->expire($retryKey);
            return $cached + ['page_key' => $pageKey];
        } catch (ApiFailure $error) {
            if ($error->status !== 0 && $error->status !== 429 && $error->status < 500) {
                $this->cache->expire($key);
            } elseif ($cached !== null && $cached['received'] > time() - self::PIREP_LIST_MAX_AGE) {
                return $cached + ['page_key' => $pageKey, 'fallback' => true];
            }
            throw $error;
        }
    }

    /** @param array<string, string> $filters
     *  @return array{data: list<array>, next: ?string} */
    private function fetchPirepPage(string $service, int $size, string $cursor, array $filters): array
    {
        // Use the report ID to break ties between reports filed at the same time.
        $query = ['page[size]' => $size, 'sort' => '-created_at,-id'];
        foreach ($filters as $field => $value) {
            $query['filter[' . $field . ']'] = $value;
        }
        if ($cursor !== '') {
            $query['page[cursor]'] = $cursor;
        }
        $page = $this->get($service, '/pireps', $query);
        if (!is_array($page['data'] ?? null) || !array_is_list($page['data'])) {
            throw new ApiFailure("{$service}: missing list.", service: $service);
        }
        $next = $page['meta']['next_cursor'] ?? null;
        if ($next !== null && (!is_string($next) || $next === '' || strlen($next) > 1024 || $next === $cursor)) {
            throw new ApiFailure("{$service}: invalid paging cursor.", service: $service);
        }
        $fields = array_flip(['id', 'pilot_id', 'callsign', 'created_at', 'updated_at', 'type', 'status', 'need_reply', 'points', 'bonus_sum']);
        $reports = [];
        foreach ($page['data'] as $report) {
            if (is_array($report) && validBookingId($report['id'] ?? null)) {
                $reports[] = array_intersect_key($report, $fields);
            }
        }
        return ['data' => $reports, 'next' => $next];
    }

    public function invalidatePirepLists(): void
    {
        // An older request can finish after a review, but its cache key belongs to the previous generation.
        $this->cache->store('vamsys-pirep-generation:' . $this->clientId, ['value' => bin2hex(random_bytes(16))]);
    }

    public static function pirepListStatus(array $report): string
    {
        return json_encode([$report['status'] ?? null, $report['need_reply'] ?? null], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function invalidateChangedPirepLists(string $pageKey, array $report): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $pageKey)) {
            return;
        }
        // Compare provider results against the cached page, without trusting a status from the browser.
        $page = $this->cache->cached('vamsys-pireps:' . $pageKey);
        foreach ($page['data'] ?? [] as $listed) {
            if ((string) $listed['id'] !== (string) $report['id'] || self::pirepListStatus($listed) === self::pirepListStatus($report)) {
                continue;
            }
            $generation = $page['generation'] ?? '';
            $this->cache->update('vamsys-pirep-generation:' . $this->clientId,
                static fn (array $current): array => ($current['value'] ?? '') === $generation
                    ? ['value' => bin2hex(random_bytes(16))] : $current,
                static fn (): ?int => null);
            return;
        }
    }

    public function refreshPirepQueue(): array
    {
        $page = $this->pireps(Settings::DEFAULT_PAGE_SIZE, '', self::PIREP_REVIEW_FILTER);
        $remaining = $page['received'] + self::PIREP_LIST_MAX_AGE - time();
        if ($remaining > 0) {
            $this->cache->store('vamsys-pirep-review:' . $this->clientId, ['pending' => $page['data'] !== []], $remaining);
        }
        return $page;
    }

    public static function hasPendingPireps(Cache $cache, string $clientId): bool
    {
        return ($cache->cached('vamsys-pirep-review:' . $clientId)['pending'] ?? false) === true;
    }

    public function pirep(string $id): array
    {
        $service = 'vAMSYS PIREP';
        $report = $this->get($service, '/pireps/' . rawurlencode($id))['data'] ?? null;
        if (!is_array($report) || (string) ($report['id'] ?? '') !== $id) {
            throw new ApiFailure("{$service}: missing report.", service: $service);
        }
        return $report;
    }

    public function commentOnPirep(string $id, string $comment, bool $replyRequired): void
    {
        $this->authenticatedRequest('vAMSYS PIREP comment', '/pireps/' . rawurlencode($id) . '/comments',
            json: ['comment' => $comment, 'mark_required' => $replyRequired]);
    }

    /** @param array{hours: int, minutes: int, points: int}|null $award */
    public function decidePirep(string $id, bool $accept, bool $claim, ?array $award): void
    {
        $decision = $accept ? '/accept' : '/reject';
        $path = '/pireps/' . rawurlencode($id) . $decision . ($claim ? '-claim' : '');
        if ($claim && $accept) {
            if ($award === null) {
                throw new \LogicException('Accepting a claim requires an award.');
            }
            $this->authenticatedRequest('vAMSYS PIREP decision', $path, json: $award);
        } else {
            $this->authenticatedRequest('vAMSYS PIREP decision', $path, form: []);
        }
    }

    public function activities(): iterable
    {
        return $this->pages('vAMSYS activities', '/activities', ['filter[visible]' => 'true']);
    }

    public function pilot(string $id): ?array
    {
        try {
            $response = $this->get('vAMSYS Operations pilot', '/pilots/' . rawurlencode($id));
        } catch (ApiFailure $error) {
            if ($error->status === 404) {
                return null;
            }
            throw $error;
        }
        $pilot = $response['data'] ?? null;
        $returnedId = $pilot['id'] ?? $pilot['pilot_id'] ?? null;
        if (!is_array($pilot) || (!is_int($returnedId) && !is_string($returnedId)) || (string) $returnedId !== $id) {
            throw new ApiFailure('vAMSYS Operations pilot: invalid pilot record.');
        }
        return $pilot;
    }

    public static function validPilotUsername(string $username): bool
    {
        return preg_match('/^(?![0-9]+$)[A-Z0-9_-]{1,32}$/iD', $username) === 1;
    }

    /** @return array{name: string, username: string}|null */
    public function pilotDisplay(string $id, bool $load = false): ?array
    {
        $key = 'vamsys-pilot-display:' . $this->clientId . ':' . $id;
        $cached = $this->cache->cached($key) ?? ($this->pirepPilotDirectory()['pilots'][$id] ?? null);
        if ($cached !== null || !$load) {
            return $cached;
        }
        $pilot = $this->pilot($id);
        $display = self::pilotDisplayFields($pilot ?? []);
        $this->cache->store($key, $display, $pilot === null ? 900 : 86400);
        return $display;
    }

    /** Load one page per worker run and keep the last complete directory during refresh. */
    public function refreshPirepPilotDirectory(): void
    {
        $key = 'vamsys-pirep-pilots:' . $this->clientId;
        $directory = $this->cache->cached($key);
        if ($directory !== null && time() - $directory['checked'] < self::PILOT_DIRECTORY_MAX_AGE) {
            return;
        }

        $pendingKey = $key . ':pending';
        $pending = $this->cache->cached($pendingKey) ?? ['pilots' => [], 'cursor' => null, 'seen' => []];
        $query = ['page[size]' => 100];
        if ($pending['cursor'] !== null) {
            $query['page[cursor]'] = $pending['cursor'];
        }
        $service = 'vAMSYS PIREP pilot directory';
        $page = $this->get($service, '/pilots', $query);
        $next = $page['meta']['next_cursor'] ?? null;
        if (!is_array($page['data'] ?? null) || !array_is_list($page['data'])
            || !is_array($page['meta'] ?? null) || !array_key_exists('next_cursor', $page['meta'])
            || ($next !== null && (!is_string($next) || $next === ''))) {
            throw new ApiFailure("{$service}: invalid page.", service: $service);
        }
        if ($next !== null && isset($pending['seen'][$next])) {
            $this->cache->expire($pendingKey);
            throw new ApiFailure("{$service}: repeated paging cursor.", service: $service);
        }
        foreach ($page['data'] as $pilot) {
            if (is_array($pilot) && validBookingId($pilot['id'] ?? null)) {
                $pending['pilots'][$pilot['id']] = self::pilotDisplayFields($pilot);
            }
        }
        if ($next === null) {
            $this->pirepPilotDirectory = ['checked' => time(), 'pilots' => $pending['pilots']];
            $this->cache->store($key, $this->pirepPilotDirectory, self::PILOT_DIRECTORY_MAX_AGE * 2);
            $this->cache->expire($pendingKey);
        } else {
            $pending['cursor'] = $next;
            $pending['seen'][$next] = true;
            $this->cache->store($pendingKey, $pending, self::PILOT_DIRECTORY_MAX_AGE);
        }
    }

    /** @return array<int|string, array{name: string, username: string}>|null */
    public function pirepPilotsByName(string $name): ?array
    {
        $directory = $this->pirepPilotDirectory();
        if ($directory === []) {
            return null;
        }
        $pattern = '/' . preg_quote($name, '/') . '/iu';
        return array_filter($directory['pilots'], static fn (array $pilot): bool => preg_match($pattern, $pilot['name']) === 1);
    }

    private function pirepPilotDirectory(): array
    {
        return $this->pirepPilotDirectory ??= $this->cache->cached('vamsys-pirep-pilots:' . $this->clientId) ?? [];
    }

    /** @return array{name: string, username: string} */
    private static function pilotDisplayFields(array $pilot): array
    {
        return [
            'name' => is_string($pilot['name'] ?? null) ? trim($pilot['name']) : '',
            'username' => is_string($pilot['username'] ?? null) ? $pilot['username'] : '',
        ];
    }

    public function aircraft(bool $refresh = false, ?\Closure $report = null): array
    {
        $key = 'vamsys-fleet-catalog:' . $this->clientId;
        $cached = $this->cache->cached($key);
        if ($cached !== null) {
            $this->cache->retain($key);
        }
        if (!$refresh && $cached !== null && time() - $cached['loaded_at'] < self::FLEET_MAX_AGE) {
            return $cached['aircraft'];
        }
        $cooldown = $key . ':cooldown';
        if (!$this->cache->claim($cooldown, self::FLEET_REFRESH_LEASE)) {
            if (!$refresh && $cached !== null) {
                return $cached['aircraft'];
            }
            throw new ApiFailure('The fleet was refreshed recently or a refresh is in progress. Try again shortly.', 429);
        }
        try {
            $aircraft = $this->fetchAircraft();
            $this->cache->store($key, ['loaded_at' => time(), 'aircraft' => $aircraft]);
            return $aircraft;
        } catch (ApiFailure $error) {
            if (!$refresh && $cached !== null) {
                if ($report !== null) {
                    $report($error->getMessage(), $error);
                }
                return $cached['aircraft'];
            }
            throw $error;
        } finally {
            $this->cache->store($cooldown, ['until' => time() + self::FLEET_COOLDOWN], self::FLEET_COOLDOWN);
        }
    }

    public function pilotName(string $username): string
    {
        if (!preg_match('/^[A-Z0-9_-]{1,32}$/D', $username)) {
            return '';
        }
        $key = 'vamsys-pilot-name-' . $username;
        $cached = $this->cache->cached($key);
        if ($cached !== null) {
            return $cached['name'];
        }
        $response = $this->get('vAMSYS Operations pilots', '/pilots', ['filter[username]' => $username]);
        $name = '';
        foreach ($response['data'] ?? [] as $pilot) {
            if (($pilot['username'] ?? null) === $username && is_string($pilot['name'] ?? null)) {
                $name = trim($pilot['name']);
                break;
            }
        }
        $this->cache->store($key, ['name' => $name], $name === '' ? 900 : 86400);
        return $name;
    }

    public function fleetStatus(): array
    {
        $key = 'vamsys-fleet-catalog:' . $this->clientId;
        $cached = $this->cache->cached($key);
        $cooldown = $this->cache->cached($key . ':cooldown');
        return [
            'loaded_at' => $cached['loaded_at'] ?? null,
            'retry_in' => max(0, ($cooldown['until'] ?? 0) - time()),
        ];
    }

    private function fetchAircraft(): array
    {
        $aircraft = [];
        foreach ($this->pages('vAMSYS fleet', '/fleet') as $fleet) {
            $id = $fleet['id'] ?? null;
            if (!is_int($id) || $id < 1) {
                throw new ApiFailure('vAMSYS fleet: invalid fleet ID.', service: 'vAMSYS fleet');
            }
            foreach ($this->pages('vAMSYS fleet', "/fleet/{$id}/aircraft") as $item) {
                $registration = strtoupper(trim((string) ($item['registration'] ?? '')));
                if (!preg_match('/^[A-Z0-9-]+$/D', $registration)) {
                    continue;
                }
                $aircraft[$registration] = [
                    'name' => (string) ($item['name'] ?? ''),
                    'type' => (string) ($fleet['name'] ?? $fleet['code'] ?? ''),
                    'code' => (string) ($fleet['code'] ?? ''),
                ];
            }
        }
        ksort($aircraft, SORT_NATURAL);
        return $aircraft;
    }

    private function pages(string $service, string $endpoint, array $query = []): iterable
    {
        $query['page[size]'] = 50;
        $seen = [];
        do {
            $page = $this->get($service, $endpoint, $query);
            if (!is_array($page['data'] ?? null) || !array_is_list($page['data'])) {
                throw new ApiFailure("{$service}: missing list.", service: $service);
            }
            yield from $page['data'];
            $cursor = $page['meta']['next_cursor'] ?? null;
            if ($cursor === null) {
                return;
            }
            if (!is_string($cursor) || $cursor === '' || isset($seen[$cursor])) {
                throw new ApiFailure("{$service}: invalid paging cursor.", service: $service);
            }
            $seen[$cursor] = true;
            $query['page[cursor]'] = $cursor;
        } while (true);
    }

    private function get(string $service, string $endpoint, array $query = []): array
    {
        return jsonResponse($this->authenticatedRequest($service, $endpoint, $query), $service);
    }

    private function authenticatedRequest(string $service, string $endpoint, array $query = [],
        ?array $form = null, ?array $json = null): string
    {
        $key = 'vamsys-oauth:' . hash('sha256', $this->clientId . "\0" . $this->secret . "\0" . $this->scope);
        $cached = $this->cache->cached($key);
        $token = $cached['token'] ?? $this->issueToken($key);
        try {
            return $this->request($service, $endpoint, $token, $query, $form, $json);
        } catch (ApiFailure $error) {
            if ($error->status !== 401) {
                throw $error;
            }
            $this->cache->expire($key);
            if ($cached === null) {
                throw $error;
            }
            return $this->request($service, $endpoint, $this->issueToken($key), $query, $form, $json);
        }
    }

    private function request(string $service, string $endpoint, string $token, array $query, ?array $form,
        ?array $json): string
    {
        return $this->http->request(
            $service,
            self::BASE_URL . '/api/v3/operations' . $endpoint,
            $query,
            form: $form,
            headers: ['Accept: application/json', 'Authorization: Bearer ' . $token],
            json: $json,
        );
    }

    private function issueToken(string $key): string
    {
        $form = [
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId,
            'client_secret' => $this->secret,
        ];
        if ($this->scope !== '') {
            $form['scope'] = $this->scope;
        }
        $body = $this->http->request(
            'vAMSYS OAuth',
            self::BASE_URL . '/oauth/token',
            form: $form,
            headers: ['Accept: application/json']
        );
        $data = jsonResponse($body, 'vAMSYS OAuth');
        $token = $data['access_token'] ?? null;
        $expiresIn = filter_var($data['expires_in'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9._~+\/-]+=*$/D', $token) || $expiresIn < 1) {
            throw new ApiFailure('vAMSYS OAuth: invalid token response.', service: 'vAMSYS OAuth');
        }
        $this->cache->store($key, ['token' => $token], max(0, $expiresIn - 60));
        return $token;
    }
}

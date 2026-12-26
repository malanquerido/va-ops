<?php

declare(strict_types=1);

namespace VaAcars;

final class Ukcp
{
    private ?array $catalog = null;
    private array|ApiFailure|null $assignments = null;

    public function __construct(private Http $http, private Cache $cache, private ?\Closure $report = null)
    {
    }

    public function stand(string $icao, string $callsign): string
    {
        return $this->lookup($icao, $callsign)['stand'] ?? 'BY ATC';
    }

    /** Null means unsupported. Only a successful lookup can report a missing assignment.
     * @return array{stand: ?string, source: ?string}|null
     */
    public function lookup(string $icao, string $callsign): ?array
    {
        $catalog = $this->catalog ??= $this->loadCatalog();
        $stands = $catalog[$icao] ?? [];
        if ($stands === []) {
            return null;
        }
        $assignments = $this->assignments ??= $this->loadAssignments();
        if ($assignments instanceof ApiFailure) {
            throw $assignments;
        }
        $assignment = $assignments[$callsign] ?? null;
        if ($assignment !== null) {
            foreach ($stands as $stand) {
                if ((string) $stand['id'] === $assignment['id']) {
                    $name = strtoupper(trim($stand['identifier']));
                    if (!preg_match('/^[A-Z0-9-]{1,12}$/D', $name)) {
                        throw new ApiFailure('UKCP: invalid stand identifier.', service: 'UKCP stand catalog');
                    }
                    return ['stand' => $name, 'source' => $assignment['source']];
                }
            }
        }
        return ['stand' => null, 'source' => null];
    }

    public function refreshIfKnown(bool $retry = false): void
    {
        if ($this->catalog === null && !$this->cache->has('ukcp-stands-daily-refresh')
            && ($retry || $this->cache->has('ukcp-stands'))) {
            $this->catalog ??= $this->loadCatalog();
        }
    }

    private function loadCatalog(): array
    {
        $catalog = $this->cache->cached('ukcp-stands');
        if ($catalog !== null) {
            $this->cache->retain('ukcp-stands');
        }
        if ($this->cache->cached('ukcp-stands-daily-refresh') !== null) {
            return $catalog ?? [];
        }

        try {
            $url = 'https://ukcp.vatsim.uk/api/stand/dependency';
            $fresh = jsonResponse($this->http->request('UKCP stand catalog', $url), 'UKCP stand catalog');
            $standCount = 0;
            foreach ($fresh as $icao => $stands) {
                if (!preg_match('/^[A-Z]{4}$/D', (string) $icao) || !is_array($stands) || !array_is_list($stands)) {
                    throw new ApiFailure('UKCP stand catalog: invalid airport or stand list.', service: 'UKCP stand catalog');
                }
                foreach ($stands as $stand) {
                    if (!is_int($stand['id'] ?? null) || $stand['id'] <= 0
                        || !is_string($stand['identifier'] ?? null) || trim($stand['identifier']) === '') {
                        throw new ApiFailure('UKCP stand catalog: invalid stand.', service: 'UKCP stand catalog');
                    }
                    $standCount++;
                }
            }
            if ($standCount === 0) {
                throw new ApiFailure('UKCP stand catalog: empty response.', service: 'UKCP stand catalog');
            }
        } catch (ApiFailure $error) {
            $this->catalog = $catalog ?? [];
            $this->cache->store('ukcp-stands-daily-refresh', [], 900);
            if ($catalog === null) {
                throw $error;
            }
            if ($this->report !== null) {
                ($this->report)($error->getMessage(), $error);
            }
            return $catalog;
        }

        $this->cache->store('ukcp-stands', $fresh);
        $this->cache->store('ukcp-stands-daily-refresh', [], 86400);
        return $fresh;
    }

    private function loadAssignments(): array|ApiFailure
    {
        try {
            $url = 'https://ukcp.vatsim.uk/api/stand/assignment';
            $body = $this->http->request('UKCP assignments', $url);
            $data = jsonResponse($body, 'UKCP assignments');
            if (!str_starts_with(ltrim($body), '[') || !array_is_list($data)) {
                throw new ApiFailure('UKCP assignments: invalid list.', service: 'UKCP assignments');
            }
            $map = [];
            foreach ($data as $entry) {
                $callsign = $entry['callsign'] ?? null;
                $id = $entry['stand_id'] ?? null;
                if (!is_string($callsign) || trim($callsign) === '' || !(is_int($id) || is_string($id))
                    || !ctype_digit((string) $id) || (int) $id <= 0 || isset($map[strtoupper($callsign)])) {
                    throw new ApiFailure('UKCP assignments: invalid or duplicate entry.', service: 'UKCP assignments');
                }
                $map[strtoupper($callsign)] = ['id' => (string) $id, 'source' => match ($entry['assignment_source'] ?? null) {
                    'user' => 'USER',
                    'system_auto' => 'AUTO',
                    'reservation_allocator' => 'RESERVATION',
                    'vaa_allocator' => 'VAA',
                    default => null,
                }];
            }
            return $map;
        } catch (ApiFailure $error) {
            return $error;
        }
    }
}

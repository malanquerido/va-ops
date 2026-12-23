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
        $catalog = $this->catalog ??= $this->loadCatalog();
        $stands = $catalog[$icao] ?? [];
        if ($stands === []) {
            return 'BY ATC';
        }
        $assignments = $this->assignments ??= $this->loadAssignments();
        if ($assignments instanceof ApiFailure) {
            throw $assignments;
        }
        foreach ($stands as $stand) {
            if (isset($stand['id'], $stand['identifier'], $assignments[$callsign])
                && (string) $stand['id'] === $assignments[$callsign]
                && is_string($stand['identifier'])) {
                return $stand['identifier'];
            }
        }
        return 'BY ATC';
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
            $data = jsonResponse($this->http->request('UKCP assignments', $url), 'UKCP assignments');
            if (!array_is_list($data)) {
                throw new ApiFailure('UKCP assignments: invalid list.', service: 'UKCP assignments');
            }
            $map = [];
            foreach ($data as $entry) {
                if (is_string($entry['callsign'] ?? null) && is_numeric($entry['stand_id'] ?? null)) {
                    $map[strtoupper($entry['callsign'])] = (string) $entry['stand_id'];
                }
            }
            return $map;
        } catch (ApiFailure $error) {
            return $error;
        }
    }
}

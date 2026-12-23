<?php

declare(strict_types=1);

namespace VaAcars;

final class Airports
{
    private const MAX_DISTANCE_NM = 3;
    private const MAX_HEIGHT_FT = 150;
    private ?array $locations = null;
    private ?ApiFailure $failure = null;

    public function __construct(private Http $http, private Cache $cache, private ?\Closure $report = null)
    {
    }

    public function onGround(string $icao, mixed $latitude, mixed $longitude, mixed $altitude): bool
    {
        $position = $this->relativePosition($icao, $latitude, $longitude, $altitude);
        return $position !== null && $position['distance'] <= self::MAX_DISTANCE_NM
            && abs($position['height']) <= self::MAX_HEIGHT_FT;
    }

    public function refreshIfKnown(bool $retry = false): void
    {
        if ($this->locations === null && !$this->cache->has('airport-catalogue-fresh')
            && ($retry || $this->cache->has('airport-catalogue') || $this->cache->has('airport-locations-daily')
                || $this->cache->has('airport-locations'))) {
            $this->locations();
        }
    }

    public function relativePosition(string $icao, mixed $latitude, mixed $longitude, mixed $altitude): ?array
    {
        if (!is_numeric($latitude) || abs((float) $latitude) > 90 || !is_numeric($longitude)
            || abs((float) $longitude) > 180 || !is_numeric($altitude)) {
            return null;
        }
        $airport = $this->locations()[$icao] ?? null;
        if ($airport === null) {
            return null;
        }
        $latitude = deg2rad((float) $latitude);
        $airportLatitude = deg2rad($airport[0]);
        $arc = sin(($latitude - $airportLatitude) / 2) ** 2
            + cos($latitude) * cos($airportLatitude) * sin(deg2rad((float) $longitude - $airport[1]) / 2) ** 2;
        return ['distance' => 2 * 3440.065 * asin(sqrt(min(1, $arc))), 'height' => (float) $altitude - $airport[2]];
    }

    private function locations(): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->locations !== null) {
            return $this->locations;
        }
        $snapshot = $this->cache->cached('airport-catalogue');
        if ($snapshot === null) {
            $previous = $this->cache->cached('airport-locations-daily') ?? $this->cache->cached('airport-locations');
            if ($previous !== null) {
                $snapshot = ['loaded_at' => 0, 'locations' => $previous];
                $this->cache->store('airport-catalogue', $snapshot);
            }
        }
        if (($snapshot['loaded_at'] ?? 0) > time() - 86400 || $this->cache->cached('airport-catalogue-retry') !== null) {
            return $this->locations = $snapshot['locations'] ?? [];
        }
        try {
            $locations = $this->fetch();
            $this->cache->store('airport-catalogue', ['loaded_at' => time(), 'locations' => $locations]);
            $this->cache->store('airport-catalogue-fresh', [], 86400);
            return $this->locations = $locations;
        } catch (ApiFailure $error) {
            $this->cache->store('airport-catalogue-retry', [], 300);
            if ($snapshot !== null) {
                if ($this->report !== null) {
                    ($this->report)($error->getMessage(), $error);
                }
                return $this->locations = $snapshot['locations'];
            }
            $this->failure = $error;
            throw $error;
        }
    }

    private function fetch(): array
    {
        $csv = $this->http->request('OurAirports catalogue', 'https://davidmegginson.github.io/ourairports-data/airports.csv');
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $csv);
        unset($csv);
        rewind($stream);
        try {
            $header = fgetcsv($stream, escape: '');
            $columns = array_flip($header ?: []);
            $fields = ['icao_code', 'latitude_deg', 'longitude_deg', 'elevation_ft'];
            if (array_diff($fields, array_keys($columns)) !== []) {
                throw new ApiFailure('OurAirports catalogue: invalid CSV header.', service: 'OurAirports catalogue');
            }
            $locations = [];
            $indexes = array_map(static fn (string $field): int => $columns[$field], $fields);
            while (($row = fgetcsv($stream, escape: '')) !== false) {
                [$icao, $lat, $lon, $alt] = array_map(static fn (int $index): ?string => $row[$index] ?? null, $indexes);
                if (icaoCode($icao) !== null && is_numeric($lat) && is_numeric($lon) && is_numeric($alt)) {
                    $locations[$icao] = [(float) $lat, (float) $lon, (float) $alt];
                }
            }
            if ($locations === []) {
                throw new ApiFailure('OurAirports catalogue: no airport coordinates.', service: 'OurAirports catalogue');
            }
        } finally {
            fclose($stream);
        }
        return $locations;
    }
}

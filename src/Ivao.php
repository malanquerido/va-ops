<?php

declare(strict_types=1);

namespace VaAcars;

final class Ivao
{
    private array|ApiFailure|null $snapshot = null;
    private array $controllerAtis = [];

    public function __construct(private Http $http, private ?Cache $cache = null,
        private int $liveDataMaxAgeSeconds = Config::DEFAULT_LIVE_DATA_MAX_AGE_SECONDS)
    {
    }

    public static function trackingUrl(string $callsign): string
    {
        return 'https://webeye.ivao.aero/?callsign=' . rawurlencode($callsign);
    }

    public function runways(string $icao, string $direction): string
    {
        return $this->atisInfo($icao, $direction)['runways'];
    }

    public function atisInfo(string $icao, string $direction): array
    {
        $this->flights();
        return self::selectAtis($this->controllerAtis, $icao, $direction);
    }

    public static function cachedDepartureAtis(Cache $cache, string $icao, int $now, int $maxAge): array
    {
        $snapshot = $cache->cached('ivao-atis');
        if (($snapshot['received_at'] ?? 0) <= $now - $maxAge) {
            return [];
        }
        $info = self::selectAtis($snapshot['texts'], $icao, 'dep');
        return array_filter(['runway' => $info['runways'] === 'BY ATC' ? null : $info['runways'],
            'atis' => $info['atis'], 'atis_weather' => $info['atis_weather']]);
    }

    /** @return array{runways: string, transitionLevel: ?string, atis: ?string, atis_weather: ?string} */
    private static function selectAtis(array $texts, string $icao, string $direction): array
    {
        $positions = match ($direction) {
            'arr' => ['A_ATIS', 'ATIS', 'TWR', 'APP'],
            'dep' => ['D_ATIS', 'ATIS', 'TWR', 'DEP', 'GND', 'DEL'],
            default => throw new \InvalidArgumentException('ATIS direction must be arr or dep.'),
        };
        $available = [];
        foreach ($texts as $callsign => $text) {
            if (!str_starts_with($callsign, $icao . '_')) {
                continue;
            }
            $position = substr($callsign, strlen($icao) + 1);
            if (!in_array($position, ['A_ATIS', 'D_ATIS', 'ATIS'], true) && ($suffix = strrchr($position, '_')) !== false) {
                $position = substr($suffix, 1);
            }
            if (!in_array($position, $positions, true)) {
                continue;
            }
            $departure = $direction === 'dep' ? departureAtisDetails($text) : [];
            $runways = $direction === 'dep' ? ($departure['runway'] ?? 'BY ATC') : atisRunways($text, $direction);
            if ($runways !== 'BY ATC') {
                $available['runways'][$position][$runways] = true;
            }
            if ($direction === 'dep') {
                foreach (array_intersect_key($departure, ['atis' => true, 'atis_weather' => true]) as $field => $value) {
                    $available[$field][$position][$value] = true;
                }
            }
            if ($direction === 'arr' && ($level = atisTransitionLevel($text)) !== null) {
                $available['transitionLevel'][$position][$level] = true;
            }
        }
        $info = ['runways' => 'BY ATC', 'transitionLevel' => null, 'atis' => null, 'atis_weather' => null];
        foreach (array_keys($info) as $field) {
            foreach ($positions as $position) {
                if (!isset($available[$field][$position])) {
                    continue;
                }
                // Leave conflicts between controllers of the same priority to ATC.
                if (count($available[$field][$position]) === 1) {
                    $info[$field] = (string) array_key_first($available[$field][$position]);
                }
                break;
            }
        }
        return $info;
    }

    public function flights(): array
    {
        if ($this->snapshot instanceof ApiFailure) {
            throw $this->snapshot;
        }
        if ($this->snapshot !== null) {
            return $this->snapshot;
        }
        $service = 'IVAO feed';
        try {
            $data = jsonResponse($this->http->request($service, 'https://api.ivao.aero/v2/tracker/whazzup'), $service);
            $observedAt = time();
            $pilots = $data['clients']['pilots'] ?? null;
            if (!is_array($pilots) || !array_is_list($pilots)) {
                throw new ApiFailure('IVAO feed: missing pilot list.', service: $service);
            }
            $controllers = $data['clients']['atcs'] ?? null;
            foreach (is_array($controllers) ? $controllers : [] as $controller) {
                $callsign = $controller['callsign'] ?? null;
                $lines = $controller['atis']['lines'] ?? null;
                if (is_string($callsign) && is_array($lines)) {
                    $this->controllerAtis[strtoupper($callsign)] = implode("\n", array_filter($lines, 'is_string'));
                }
            }
            $flights = [];
            foreach ($pilots as $pilot) {
                if (!is_array($pilot) || !is_string($pilot['callsign'] ?? null)) {
                    continue;
                }
                $plan = is_array($pilot['flightPlan'] ?? null) ? $pilot['flightPlan'] : [];
                $track = is_array($pilot['lastTrack'] ?? null) ? $pilot['lastTrack'] : [];
                $eobt = $plan['departureTime'] ?? null;
                $enroute = $plan['eet'] ?? null;
                $flights[] = [
                    'callsign' => $pilot['callsign'],
                    'pilot_id' => $pilot['userId'] ?? null,
                    'has_flight_plan' => $plan !== [],
                    'departure' => icaoCode($plan['departureId'] ?? null),
                    'arrival' => icaoCode($plan['arrivalId'] ?? null),
                    'aircraft' => is_string($plan['aircraftId'] ?? null) ? $plan['aircraftId'] : null,
                    'alternate' => icaoCode($plan['alternativeId'] ?? null),
                    'flight_rules' => is_string($plan['flightRules'] ?? null) ? $plan['flightRules'] : null,
                    'route' => is_string($plan['route'] ?? null) ? $plan['route'] : null,
                    'remarks' => is_string($plan['remarks'] ?? null) ? $plan['remarks'] : null,
                    'altitude' => $track['altitude'] ?? null,
                    'groundspeed' => $track['groundSpeed'] ?? null,
                    'on_ground' => $track['onGround'] ?? null,
                    'heading' => $track['heading'] ?? null,
                    'squawk' => $track['transponder'] ?? null,
                    'latitude' => $track['latitude'] ?? null,
                    'longitude' => $track['longitude'] ?? null,
                    'logon_time' => is_int($pilot['id'] ?? null) || is_string($pilot['id'] ?? null) ? (string) $pilot['id'] : '',
                    'last_updated' => $track['timestamp'] ?? null,
                    'observed_at' => $observedAt,
                    'eobt' => is_int($eobt) && $eobt >= 0 && $eobt < 86400 ? gmdate('Hi', $eobt) : null,
                    'enroute_time' => is_int($enroute) && $enroute > 0 && $enroute < 86400 ? gmdate('Hi', $enroute) : null,
                ];
            }
            $this->cache?->store('ivao-atis', ['received_at' => $observedAt, 'texts' => $this->controllerAtis], $this->liveDataMaxAgeSeconds);
            return $this->snapshot = $flights;
        } catch (ApiFailure $error) {
            $this->snapshot = $error;
            throw $error;
        }
    }
}

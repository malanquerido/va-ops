<?php

declare(strict_types=1);

namespace VaAcars;

final class Ivao
{
    private array|ApiFailure|null $snapshot = null;

    public function __construct(private Http $http)
    {
    }

    public static function trackingUrl(string $callsign): string
    {
        return 'https://webeye.ivao.aero/?callsign=' . rawurlencode($callsign);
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
            $pilots = $data['clients']['pilots'] ?? null;
            if (!is_array($pilots) || !array_is_list($pilots)) {
                throw new ApiFailure('IVAO feed: missing pilot list.', service: $service);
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
                    'eobt' => is_int($eobt) && $eobt >= 0 && $eobt < 86400 ? gmdate('Hi', $eobt) : null,
                    'enroute_time' => is_int($enroute) && $enroute > 0 && $enroute < 86400 ? gmdate('Hi', $enroute) : null,
                ];
            }
            return $this->snapshot = $flights;
        } catch (ApiFailure $error) {
            $this->snapshot = $error;
            throw $error;
        }
    }
}

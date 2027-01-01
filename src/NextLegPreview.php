<?php

declare(strict_types=1);

namespace VaAcars;

/** Read the next current booking using the connected pilot's read scope. */
final class NextLegPreview
{
    public function __construct(
        private Http $http,
        private Cache $cache,
        private Vamsys $operations,
        private NextLeg $next,
        private Config $config,
    ) {
    }

    public function flight(array $connection, int $now): ?array
    {
        $token = $this->next->bookingToken($connection, $now);
        if ($token === null) {
            throw new ApiFailure('vAMSYS pilot booking access is unavailable.');
        }
        try {
            $bookings = $this->bookings($token);
        } catch (ApiFailure $error) {
            if ($error->status !== 401) {
                throw $error;
            }
            $token = $this->next->bookingToken(['token' => $token] + $connection, $now, force: true);
            if ($token === null) {
                throw new ApiFailure('vAMSYS pilot booking access is unavailable.');
            }
            $bookings = $this->bookings($token);
        }

        $progress = BookingBoard::progress($this->cache);
        $candidates = [];
        foreach ($bookings as $booking) {
            $departure = FlightPhase::timestamp($booking['departure_time'] ?? null);
            if (!validBookingId($booking['id'] ?? null) || (string) ($booking['pilot_id'] ?? '') !== $connection['pilot']
                || (string) ($booking['airline_id'] ?? '') !== $connection['airline'] || !empty($booking['deleted_at'])
                || !empty($booking['pirep_id']) || $departure === null
                || (FlightPhase::timestamp($booking['valid_to'] ?? null) ?? PHP_INT_MAX) <= $now) {
                continue;
            }
            $observed = $progress[(string) $booking['id']] ?? [];
            if (BookingBoard::takenOff($observed)) {
                continue;
            }
            $active = ($observed['live_at'] ?? 0) > $now - $this->config->liveDataMaxAgeSeconds();
            if (!$active && FlightPhase::scheduledExpired($departure, $now)) {
                continue;
            }
            $candidates[(string) $booking['id']] = ['time' => $departure, 'booking' => $booking, 'active' => $active];
        }

        // Keep the tracked ground leg first, then the earliest eligible departure, even if delayed.
        uasort($candidates, static fn (array $a, array $b): int =>
            [!$a['active'], $a['time']] <=> [!$b['active'], $b['time']]);
        $next = reset($candidates);
        if ($next === false) {
            return null;
        }
        $booking = $next['booking'];
        $id = (string) $booking['id'];
        $details = $this->details($booking);
        $ofp = $this->next->ofp($id, $token);
        return $details + $this->departureBriefing($id, $details, $now) + [
            'booking_url' => 'https://vamsys.io/phoenix/flight-center/booking/' . $id,
            'has_ofp' => $ofp !== null, 'pdf_url' => $ofp['pdf_url'] ?? null,
        ];
    }

    private function departureBriefing(string $id, array $details, int $now): array
    {
        $airport = $details['origin'];
        if (!Vatsim::weatherStation($airport)) {
            return [];
        }
        $networks = $this->config->flightNetworks();
        $network = $details['network'];
        $age = $this->config->liveDataMaxAgeSeconds();
        $briefing = match (true) {
            $network === 'vatsim' && $networks['vatsim'] => Vatsim::cachedDepartureAtis($this->cache, $airport, $now, $age),
            $network === 'ivao' && $networks['ivao'] => Ivao::cachedDepartureAtis($this->cache, $airport, $now, $age),
            default => [],
        };
        if (isset($briefing['runway'])) {
            $briefing['runway'] .= ' (ATIS)';
        }
        if ($network === 'vatsim' && $networks['vatsim']) {
            $snapshot = (new ActiveFlights($this->cache, $age))->snapshot($now, $networks);
            if (!empty($snapshot['sources']['vamsys']) && !empty($snapshot['sources']['vatsim'])) {
                foreach ($snapshot['flights'] as $row) {
                    $leg = $row['vamsys'] ?? [];
                    $track = $row['vatsim'] ?? [];
                    if (($leg['session'] ?? null) !== $id || empty($track['viff_session']) || !empty($track['provisional'])
                        || ($track['observed_at'] ?? 0) <= $now - $age || ($track['departure'] ?? null) !== $airport
                        || ($track['arrival'] ?? null) !== $details['destination']) {
                        continue;
                    }
                    $times = (new DeliveryState($this->config->dataDirectory()))->viffTimings($track['viff_session'], $now, $row);
                    foreach (['tobt', 'tsat', 'ctot', 'runway', 'sid'] as $field) {
                        if (isset($times[$field]) && ($field !== 'tsat' || $times['is_cdm'] !== false)) {
                            $briefing[$field] = $times[$field] . (in_array($field, ['tobt', 'tsat', 'ctot'], true) ? 'Z' : '');
                        }
                    }
                    break;
                }
            }
        }
        try {
            $weather = (new Vatsim($this->http, $this->cache, $age, enabled: $networks['vatsim']))->briefingMetar($airport);
            $briefing['metar'] = $weather['text'];
            $briefing['weather'] = compactWeather($weather['text']);
            $briefing['metar_cached'] = !empty($weather['fallback']);
        } catch (ApiFailure) {
            // Weather is optional and cannot prevent a pilot from opening the booking.
        }
        return $briefing;
    }

    private function bookings(string $token): array
    {
        $service = 'vAMSYS NEXT pilot bookings';
        $body = $this->http->request($service, NextLeg::BOOKING_URL,
            ['filter[status]' => 'current', 'sort' => 'departure_time', 'page[size]' => 50],
            headers: ['Accept: application/json', 'Authorization: Bearer ' . $token]);
        $data = jsonResponse($body, $service);
        if (!is_array($data['data'] ?? null) || !array_is_list($data['data'])) {
            throw new ApiFailure('vAMSYS NEXT: invalid pilot bookings response.');
        }
        return $data['data'];
    }

    private function details(array $booking): array
    {
        $origin = $this->reference('airport', $booking['departure_id'] ?? null);
        $destination = $this->reference('airport', $booking['arrival_id'] ?? null);
        $fleetId = $booking['fleet_id'] ?? null;
        $aircraft = $this->reference('aircraft', $booking['aircraft_id'] ?? null, $fleetId);
        $fleet = $this->reference('fleet', $fleetId);
        return [
            'callsign' => (string) ($booking['callsign'] ?? ''),
            'origin' => icaoCode($origin['icao'] ?? null),
            'destination' => icaoCode($destination['icao'] ?? null),
            'registration' => (string) ($aircraft['registration'] ?? ''),
            'type' => (string) ($fleet['code'] ?? ''),
            'departure' => FlightPhase::utcTime($booking['departure_time'] ?? null),
            'arrival' => FlightPhase::utcTime($booking['arrival_time'] ?? null),
            'network' => strtolower((string) ($booking['network'] ?? '')),
        ];
    }

    /** @param 'aircraft'|'airport'|'fleet' $kind */
    private function reference(string $kind, mixed $id, mixed $fleetId = null): array
    {
        try {
            return $this->operations->cachedBookingReference($kind, $id, $fleetId);
        } catch (ApiFailure) {
            return [];
        }
    }
}

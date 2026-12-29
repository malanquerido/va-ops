<?php

declare(strict_types=1);

namespace VaAcars;

/** Read the next confirmed NEXT booking using the connected pilot's read scope. */
final class NextLegPreview
{
    public function __construct(
        private Http $http,
        private Cache $cache,
        private Vamsys $operations,
        private NextLegStore $store,
        private NextLeg $next,
    ) {
    }

    public function flight(array $connection, int $now): ?array
    {
        $token = $this->next->bookingToken($connection, $now);
        if ($token === null || !$this->store->hasConfirmedBookings($now)) {
            return null;
        }
        try {
            $bookings = $this->bookings($token);
        } catch (ApiFailure $error) {
            if ($error->status !== 401) {
                throw $error;
            }
            $token = $this->next->bookingToken(['token' => $token] + $connection, $now, force: true);
            if ($token === null) {
                return null;
            }
            $bookings = $this->bookings($token);
        }

        $candidates = [];
        foreach ($bookings as $booking) {
            $departure = FlightPhase::timestamp($booking['departure_time'] ?? null);
            if (!validBookingId($booking['id'] ?? null) || (string) ($booking['pilot_id'] ?? '') !== $connection['pilot']
                || (string) ($booking['airline_id'] ?? '') !== $connection['airline'] || !empty($booking['deleted_at'])
                || !empty($booking['pirep_id']) || $departure === null || $departure < $now
                || (FlightPhase::timestamp($booking['valid_to'] ?? null) ?? PHP_INT_MAX) <= $now) {
                continue;
            }
            $candidates[(string) $booking['id']] = ['time' => $departure, 'booking' => $booking];
        }

        $confirmed = $this->store->confirmedBookings(array_map('strval', array_keys($candidates)), $now);
        $upcoming = array_intersect_key($candidates, $confirmed);
        uasort($upcoming, static fn (array $a, array $b): int => $a['time'] <=> $b['time']);
        $next = reset($upcoming);
        if ($next === false) {
            return null;
        }
        $booking = $next['booking'];
        $id = (string) $booking['id'];
        return $this->details($booking, $next['time']) + [
            'booking_url' => 'https://vamsys.io/phoenix/flight-center/booking/' . $id,
        ];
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

    private function details(array $booking, int $departure): array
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
            'departure' => gmdate('d M · H:i', $departure) . 'Z',
            'network' => strtolower((string) ($booking['network'] ?? '')),
        ];
    }

    private function reference(string $kind, mixed $id, mixed $fleetId = null): array
    {
        if (!validBookingId($id) || ($kind === 'aircraft' && !validBookingId($fleetId))) {
            return [];
        }
        $key = "vamsys-booking-reference:{$kind}:{$id}" . ($kind === 'aircraft' ? ':' . $fleetId : '');
        $cached = $this->cache->cached($key);
        if ($cached !== null) {
            return $cached;
        }
        try {
            $record = match ($kind) {
                'aircraft' => $this->operations->bookingAircraft((string) $fleetId, (string) $id),
                'airport' => $this->operations->bookingReference('airport', (string) $id),
                'fleet' => $this->operations->bookingReference('fleet', (string) $id),
                default => [],
            };
        } catch (ApiFailure) {
            return [];
        }
        $fields = array_intersect_key($record, ['icao' => true, 'registration' => true, 'code' => true, 'name' => true]);
        $this->cache->store($key, $fields, $fields === [] ? 300 : 3600);
        return $fields;
    }
}

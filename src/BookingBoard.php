<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class BookingBoard
{
    private const OBSERVATIONS = 'ops-booking-progress';
    private const PROGRESS_FIELDS = [
        'callsign' => true, 'departure' => true, 'arrival' => true, 'aircraft' => true, 'registration' => true,
        'name' => true, 'username' => true, 'std' => true, 'sta' => true, 'atd' => true, 'ata' => true,
        'off_blocks_at' => true, 'off_source' => true, 'off_blocks_confirmed' => true, 'vamsys_off_blocks_at' => true,
        'takeoff_at' => true, 'takeoff_source' => true,
        'landing_at' => true, 'landing_source' => true, 'assigned_ctot' => true,
        'landed' => true, 'session' => true, 'network' => true, 'flight_id' => true,
    ];
    private int $remainingReferences = 4;
    public ?int $checked = null;
    public bool $partial = false;

    public function __construct(private Cache $cache, private Vamsys $vamsys)
    {
    }

    public static function progress(Cache $cache): array
    {
        return $cache->cached(self::OBSERVATIONS) ?? [];
    }

    public static function takenOff(array $observation): bool
    {
        return !empty($observation['taken_off']) || FlightPhase::takeoffConfirmed($observation['flight'] ?? []);
    }

    public function publish(array $flights, array $prefixes, Closure $report, int $now, array $networkLandings): array
    {
        $observations = self::progress($this->cache);
        $live = [];
        foreach ($flights as $flight) {
            $details = $flight['vamsys'] ?? [];
            $id = $details['session'] ?? '';
            if ($id === '' || !empty($details['booking_only'])) {
                continue;
            }
            $live[$id] = true;
            if (isset($details['crew']['session'])) {
                $live[$details['crew']['session']] = true;
            }
            if (empty($details['landed']) && !empty($observations[$id]['flight']['landed'])) {
                continue;
            }
            $takenOff = self::takenOff($observations[$id] ?? []) || FlightPhase::takeoffConfirmed($details);
            $observations[$id] = ['flight' => array_intersect_key($details, self::PROGRESS_FIELDS), 'seen' => $now,
                'live_at' => $details['stamp'] ?? null, 'taken_off' => $takenOff];
            if (isset($details['crew']['session'])) {
                $crew = $details['crew']['session'];
                $observations[$crew]['taken_off'] = $takenOff || self::takenOff($observations[$crew] ?? []);
                $observations[$crew]['live_at'] = $details['stamp'] ?? null;
                $observations[$crew]['seen'] = $now;
            }
        }
        foreach ($networkLandings as $id => $event) {
            if (isset($observations[$id]['flight']) && empty($observations[$id]['flight']['landed'])) {
                $observations[$id]['flight']['landed'] = true;
                $observations[$id]['flight'] += $event;
                $observations[$id]['seen'] = $now;
            }
        }
        $rows = [];
        $current = [];
        $snapshot = $this->vamsys->currentBookings($now, $report);
        $this->checked = $snapshot['checked'] ?? null;
        $this->partial = $snapshot === null || $snapshot['checked'] <= $now - 120;
        foreach ($snapshot['bookings'] ?? [] as $booking) {
            $id = $booking['id'] ?? null;
            $callsign = is_string($booking['callsign'] ?? null) ? strtoupper($booking['callsign']) : '';
            if (!validBookingId($id) || !preg_match(Hoppie::STATION_PATTERN, $callsign)) {
                continue;
            }
            $current[$id] = true;
            if (isset($live[$id]) || !array_filter($prefixes, static fn (string $prefix): bool => str_starts_with($callsign, $prefix))) {
                continue;
            }
            $details = $observations[$id]['flight'] ?? null;
            if ($details !== null && empty($details['landed'])) {
                continue;
            }
            if ($details === null) {
                $departure = $this->reference('airport', $booking['departure_id'] ?? null, $report);
                $arrival = $this->reference('airport', $booking['arrival_id'] ?? null, $report);
                $fleet = $this->reference('fleet', $booking['fleet_id'] ?? null, $report);
                $pilot = $this->reference('pilot', $booking['pilot_id'] ?? null, $report);
                $offBlocks = $booking['departure_time'] ?? null;
                $eobt = FlightPhase::utcTime($offBlocks);
                $scheduledAt = FlightPhase::timestamp($offBlocks);
                if ($scheduledAt === null && $eobt !== null) {
                    // Anchor a UTC clock time once so expired bookings cannot reappear the next day.
                    $reference = FlightPhase::timestamp($booking['created_at'] ?? null) ?? ($observations[$id]['seen'] ?? $now);
                    $observations[$id] ??= ['seen' => $reference];
                    $day = intdiv($reference, 86400) * 86400;
                    $secondOfDay = (int) substr($eobt, 0, 2) * 3600 + (int) substr($eobt, 2, 2) * 60;
                    $scheduledAt = $reference + (($day + $secondOfDay - $reference + 129600) % 86400) - 43200;
                }
                $details = [
                    'callsign' => $callsign, 'departure' => icaoCode($departure['icao'] ?? null),
                    'arrival' => icaoCode($arrival['icao'] ?? null), 'aircraft' => $fleet['code'] ?? null,
                    'registration' => $booking['registration'] ?? null,
                    'name' => $pilot['name'] ?? '', 'username' => $pilot['username'] ?? '',
                    'std' => $eobt, 'eobt' => $eobt, 'scheduled_off_blocks_at' => $scheduledAt,
                    'sta' => FlightPhase::utcTime($booking['arrival_time'] ?? null),
                    'network' => strtoupper((string) ($booking['network'] ?? '')), 'session' => (string) $id,
                ];
            }
            if (empty($details['landed']) && !isset($details['departure'], $details['arrival'], $details['scheduled_off_blocks_at'])) {
                $this->partial = true;
            }
            $details['phase'] = !empty($details['landed']) ? 'Arrived' : 'Scheduled';
            $rows[$callsign . ':booking-' . $id] = ['vamsys' => $details + [
                'booking_only' => true, 'no_live_telex' => $details['phase'] === 'Scheduled',
            ]];
        }
        $cutoff = $snapshot['checked'] ?? $now - 86400;
        $observations = array_filter($observations, static fn (array $observation, int|string $id): bool =>
            isset($current[$id]) || isset($live[$id]) || $observation['seen'] >= $cutoff, ARRAY_FILTER_USE_BOTH);
        $this->cache->store(self::OBSERVATIONS, $observations, 2 * 86400);
        return $rows;
    }

    /** @param 'pilot'|'airport'|'fleet' $kind */
    private function reference(string $kind, mixed $id, Closure $report): array
    {
        if (!validBookingId($id)) {
            return [];
        }
        $key = 'vamsys-booking-reference:' . $kind . ':' . $id;
        $cached = $this->cache->cached($key);
        if ($cached !== null) {
            return $cached;
        }
        if ($this->remainingReferences < 1) {
            return [];
        }
        $this->remainingReferences--;
        try {
            $data = $this->vamsys->bookingReference($kind, (string) $id);
            $fields = array_intersect_key($data, ['icao' => true, 'code' => true, 'username' => true, 'name' => true]);
            $this->cache->store($key, $fields, $fields === [] ? 300 : 86400);
            return $fields;
        } catch (ApiFailure $error) {
            $this->remainingReferences = 0;
            $report($error->getMessage(), $error);
            return [];
        }
    }
}

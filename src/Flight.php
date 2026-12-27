<?php

declare(strict_types=1);

namespace VaAcars;

/** One projected flight. Keep provider arrays at the cache boundary, without copying telemetry into storage. */
final readonly class Flight
{
    public array $booking;
    public array $atc;
    public array $si;
    public ?string $departure;
    public ?string $arrival;
    public ?string $estimatedPhase;
    public ?string $phase;
    public ?string $aircraft;

    public function __construct(public array $row)
    {
        $this->booking = $row['vamsys'] ?? [];
        $this->atc = $row['vatsim'] ?? $row['ivao'] ?? [];
        $this->si = $row['sayintentions'] ?? [];
        $this->departure = $this->airport('departure');
        $this->arrival = $this->airport('arrival');
        $this->estimatedPhase = $this->atc['sample']['phase'] ?? $this->si['sample']['phase'] ?? null;
        $this->phase = $this->booking['phase'] ?? $this->estimatedPhase;
        $this->aircraft = $this->aircraftCode();
    }

    public static function fresh(array $row, array $sources): self
    {
        return new self(array_intersect_key($row, array_filter($sources)));
    }

    private function airport(string $field): ?string
    {
        $value = $this->atc[$field] ?? null;
        if ($field === 'arrival' && ($value === 'ZZZZ' || isset($this->booking['original_arrival']))) {
            return $this->booking['arrival'] ?? $value;
        }
        return $value ?? $this->booking[$field] ?? $this->si[$field] ?? null;
    }

    private function aircraftCode(): ?string
    {
        foreach ([$this->booking, $this->atc, $this->si] as $entry) {
            $code = $entry['aircraft'] ?? null;
            if (is_string($code) && preg_match('~^[A-Z0-9][A-Z0-9/-]{0,15}$~iD', $code)) {
                return $code;
            }
        }
        return null;
    }

    public function designator(): ?string
    {
        return preg_match('~^([A-Z0-9]{2,6})(?:/|$)~D', strtoupper($this->aircraft ?? ''), $match) ? $match[1] : null;
    }

    /** @return array{label: string, value: string, estimated: bool, description: string, basis?: ?string, forecast?: array}|null */
    public function timing(): ?array
    {
        $flight = $this->row;
        $vamsys = $this->booking;
        $network = $this->atc;
        $sample = $network['sample'] ?? [];
        $landingAt = $sample['landing_at'] ?? $flight['sayintentions']['sample']['landing_at'] ?? null;
        if (!empty($vamsys['landed']) || $landingAt !== null) {
            $ata = $vamsys['ata'] ?? null;
            $observed = $ata === null && $landingAt !== null;
            return ['label' => $observed ? 'ALDT' : 'ATA', 'value' => $ata ?? ($landingAt === null ? '—' : gmdate('Hi', $landingAt) . 'Z'),
                'estimated' => $observed, 'description' => $observed
                    ? 'Actual landing time (ALDT), approximated from the first ground observation.' : 'Actual time of arrival (ATA).'];
        }
        $forecast = FlightForecast::arrival($flight);
        if (!empty($vamsys['airborne']) || !empty($sample['airborne']) || !empty($flight['sayintentions']['sample']['airborne'])) {
            $label = $vamsys === [] && isset($forecast['eldt']) ? 'ELDT' : 'ETA';
            return ['label' => $label, 'value' => $label === 'ELDT' ? $forecast['eldt'] : ($forecast['value'] ?? '—'),
                'estimated' => false, 'forecast' => $forecast,
                'basis' => $forecast['basis'] ?? null,
                'description' => ($label === 'ELDT' ? 'Estimated landing time (ELDT).' : 'Estimated time of arrival (ETA).')
                    . ($forecast ? ' Based on ' . $forecast['basis'] . '.' : '')];
        }
        $departure = FlightForecast::departure($flight);
        $basis = $departure['label'] ?? null;
        if ($departure === null && !isset($vamsys['sta'])) {
            return null;
        }
        $timing = [
            'label' => match ($basis) {
                'TSAT', 'ATD', 'AOBT', 'CTOT' => $basis,
                null => 'STD',
                default => 'OBT',
            },
            'value' => $departure['value'] ?? $vamsys['std'] ?? '—', 'estimated' => false,
            'description' => match ($basis) {
                'TOBT' => 'Target off-block time (TOBT) from vIFF.',
                'TSAT' => 'Target start-up approval time (TSAT) from vIFF.',
                'ATD' => 'Actual departure time (ATD) from vAMSYS.',
                'AOBT' => 'Actual off-block time (AOBT), approximated from first observed movement.',
                'CTOT' => 'Calculated take-off time (CTOT) from vIFF.',
                'EOBT' => 'Estimated off-block time (EOBT) from the flight plan.',
                default => 'Scheduled departure time (STD).',
            },
        ];
        if ($forecast !== null && (isset($vamsys['sta']) || in_array($basis, ['CTOT', 'AOBT'], true))) {
            $timing['forecast'] = $forecast;
        }
        return $timing;
    }

    /** Use the matched booking ID even when ATC and Hoppie use different callsigns. */
    public function briefing(array $map): array
    {
        $booking = [];
        $id = (string) ($this->booking['session'] ?? '');
        if ($id !== '') {
            foreach ($map as $candidate) {
                if ((string) ($candidate['bookingId'] ?? '') === $id) {
                    $booking = self::operationalBooking($candidate, $this->booking);
                    break;
                }
            }
            $booking += ['bookingId' => $id, 'aircraft' => [
                'code' => $this->aircraft, 'registration' => $this->booking['registration'] ?? null,
            ]];
        }
        return ['departure' => $this->departure, 'arrival' => $this->arrival, 'aircraft' => $this->aircraft,
            'network_session' => $this->atc['session'] ?? null, 'eobt' => $this->atc['eobt'] ?? null,
            'booking' => $booking, 'source' => isset($this->row['ivao']) ? 'IVAO' : 'VATSIM'];
    }

    private static function operationalBooking(array $flight, array $leg): array
    {
        if (!empty($leg['network'])) {
            $flight['booking']['network'] = $leg['network'];
        }
        if (!empty($leg['original_arrival'])) {
            $flight['arrivalAirport'] = ['icao' => $leg['arrival']];
            $flight['progress']['distanceRemaining'] = $leg['distance'] ?? null;
            unset($flight['progress']['eta'], $flight['progress']['sta']);
        }
        return $flight;
    }

    /** Apply the same confirmed leg to the vAMSYS input used by all automatic notices. */
    public static function operationalMap(array $map, array $rows): array
    {
        $legs = $secondary = [];
        foreach ($rows as $row) {
            $leg = $row['vamsys'] ?? [];
            if (!empty($leg['session'])) {
                $legs[$leg['session']] = $leg;
            }
            if (isset($leg['crew']['session'])) {
                $secondary[$leg['crew']['session']] = true;
            }
        }
        foreach ($map as $index => $flight) {
            $id = $flight['bookingId'] ?? '';
            if (isset($secondary[$id])) {
                unset($map[$index]);
                continue;
            }
            $map[$index] = self::operationalBooking($flight, $legs[$id] ?? []);
        }
        return $map;
    }
}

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
    public ?string $actualPhase;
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
        $actualPhase = $this->booking['phase'] ?? null;
        // A recorded gate departure outranks a stale pre-departure phase.
        if (empty($this->booking['booking_only']) && FlightPhase::beforeOffBlocks($actualPhase ?? $this->estimatedPhase)
            && FlightForecast::actualDeparture($row) !== null) {
            $actualPhase = FlightPhase::offBlocks($this->estimatedPhase) ? null : 'Off blocks';
        }
        $this->actualPhase = $actualPhase;
        $this->phase = $actualPhase ?? $this->estimatedPhase;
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
            'booking' => $booking, 'source' => ActiveFlights::hoppieRoute($this->row) === Hoppie::IVAO ? 'IVAO' : 'VATSIM'];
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

function validBookingId(mixed $id): bool
{
    return (is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $id) === 1;
}

function icaoCode(mixed $value): ?string
{
    return is_string($value) && preg_match('/^[A-Z]{4}$/D', $value) ? $value : null;
}

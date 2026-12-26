<?php

declare(strict_types=1);

namespace VaAcars;

/** Company departures only. A booking says nothing about individual passengers. */
final class Connections
{
    private int $minimum;

    public function __construct(Config $config, private ?DeliveryState $delivery = null, private ?Timetable $timetable = null)
    {
        $this->minimum = $config->number('CONX_MIN_TRANSFER_MIN', 45, 1, 180);
    }

    private static function clock(?string $utc, int $now): ?int
    {
        if ($utc === null || !preg_match('/^([01]\d|2[0-3])([0-5]\d)Z$/D', $utc, $m)) {
            return null;
        }
        // A live clock with no date refers to the nearest UTC day.
        $seconds = (int) $m[1] * 3600 + (int) $m[2] * 60;
        return $now + (($seconds - $now % 86400 + 129600) % 86400) - 43200;
    }

    public function attach(array &$rows, array $scheduled, int $now, bool $partial, array $links = []): void
    {
        $departures = [];
        $booked = [];
        foreach ([$rows, $scheduled] as $set) {
            foreach ($set as $key => $flight) {
                foreach ($links[$key] ?? [] as $source => $track) {
                    if (!isset($rows[$track][$source])) {
                        $track = ActiveFlights::callsign($track);
                    }
                    if (isset($rows[$track][$source])) {
                        $flight[$source] = $rows[$track][$source];
                    }
                }
                $leg = $flight['vamsys'] ?? [];
                $live = $flight['vatsim'] ?? $flight['ivao'] ?? [];
                $off = $leg['scheduled_off_blocks_at'] ?? null;
                if ($off === null && empty($leg['booking_only'])) {
                    $off = self::clock($leg['eobt'] ?? $leg['std'] ?? null, $now);
                }
                if ($off !== null && isset($leg['departure'], $leg['callsign'])) {
                    $booked[$leg['departure']][$leg['callsign']][] = $off;
                }
                if (empty($leg['departure']) || empty($leg['arrival']) || !empty($leg['landed']) || !empty($leg['airborne'])
                    || !empty($leg['atd']) || !empty($live['sample']['airborne']) || !empty($flight['sayintentions']['sample']['airborne'])
                    || !in_array(strtolower($leg['phase'] ?? ''), ['scheduled', 'preflight', 'parked', 'on ground', 'boarding'], true)) {
                    continue;
                }
                $target = $live['tobt'] ?? $live['eobt'] ?? null;
                if (isset($flight['vatsim']['viff_session']) && $this->delivery !== null) {
                    $times = $this->delivery->viffTimings($flight['vatsim']['viff_session']);
                    if ($times['airborne']) {
                        continue;
                    }
                    if (isset($times['tobt'])) {
                        $target = $times['tobt'] . 'Z';
                    }
                }
                if ($target !== null) {
                    $off = self::clock($target, $off ?? $now);
                    if ($off !== null) {
                        $booked[$leg['departure']][$leg['callsign']][] = $off;
                    }
                }
                if ($off !== null && $off > $now) {
                    $departures[$leg['departure']][] = ['at' => $off, 'callsign' => $leg['callsign'], 'to' => $leg['arrival']];
                }
            }
        }
        foreach ($rows as $key => &$flight) {
            unset($flight['vamsys']['connections']);
            $leg = $flight['vamsys'] ?? [];
            $airport = $leg['arrival'] ?? null;
            $live = $flight['vatsim'] ?? $flight['ivao'] ?? [];
            if (!$airport || !empty($leg['diversion_pending']) || empty($leg['airborne']) || !empty($leg['landed']) || !empty($live['sample']['landing_at'])
                || !empty($live['sample']['ground_at_destination']) || (isset($live['arrival']) && $live['arrival'] !== $airport)) {
                continue;
            }
            $forecast = FlightForecast::arrival($flight);
            $eta = $forecast['at'] ?? self::clock($forecast['value'] ?? null, $now);
            if ($eta === null || $eta < $now - 59 || $eta > $now + 86400) {
                continue;
            }
            $eta -= $eta % 60;
            $options = [];
            $seen = [];
            $list = $departures[$airport] ?? [];
            $table = $this->timetable?->onward($airport, $eta);
            foreach ($table['options'] ?? [] as $out) {
                // A booking (even an already departed one) supersedes its timetable occurrence.
                foreach ($booked[$airport][$out['callsign']] ?? [] as $scheduledAt) {
                    if (abs($scheduledAt - $out['at']) < 43200) {
                        continue 2;
                    }
                }
                $list[] = $out;
            }
            usort($list, static fn (array $a, array $b): int => $a['at'] <=> $b['at'] ?: strcmp($a['callsign'], $b['callsign']));
            foreach ($list as $out) {
                $minutes = intdiv($out['at'] - $eta, 60);
                if ($minutes > 180) {
                    break;
                }
                if ($minutes < 1 || $out['callsign'] === $leg['callsign'] || $out['callsign'] === ActiveFlights::callsign($key)
                    || isset($seen[$out['callsign']])) {
                    continue;
                }
                $seen[$out['callsign']] = true;
                $options[] = $out + ['minutes' => $minutes, 'tight' => $minutes < $this->minimum];
                if (count($options) === 5) {
                    break;
                }
            }
            $flight['vamsys']['connections'] = ['airport' => $airport, 'eta' => $eta, 'minimum' => $this->minimum,
                'partial' => $partial || !empty($table['partial']), 'options' => $options];
        }
    }

    public static function reply(string $station, string $callsign, string $network, ?array $board): string
    {
        $result = null;
        $source = $network === Hoppie::IVAO ? 'ivao' : 'vatsim';
        foreach ($board['flights'] ?? [] as $key => $flight) {
            $leg = $flight['vamsys'] ?? [];
            if (($leg['hoppie_callsign'] ?? ActiveFlights::callsign($key)) !== $callsign || ($leg['network'] ?? '') !== strtoupper($source)
                || ActiveFlights::hoppieRoute($flight) !== $network || !isset($leg['connections']) || !empty($leg['no_live_telex'])) {
                continue;
            }
            if ($result !== null || isset($board['previous_legs'][$source][$callsign])) {
                return frameTelex($station, 'CHECK ACTIVE FLIGHT', 'CONX');
            }
            $result = $leg['connections'];
        }
        if ($result === null || empty($board['sources']['vamsys'])) {
            return frameTelex($station, "CONX NOT AVAILABLE\nCHECK FLIGHT AND EIBT", 'CONX');
        }
        $lines = [$result['airport'] . ' EIBT ' . gmdate('Hi', $result['eta']) . 'Z'];
        $footer = [];
        if (!$result['options']) {
            $footer[] = 'NONE FOUND WITHIN 3H';
        } elseif ($result['options'][0]['tight']) {
            $footer[] = '! TIGHT';
        }
        if ($result['partial']) {
            $footer[] = 'PARTIAL DATA';
        }
        foreach ($result['options'] as $out) {
            $line = $out['callsign'] . ' ' . $out['to'] . ' ' . gmdate('Hi', $out['at']) . 'Z ' . $out['minutes'] . 'M'
                . ($out['tight'] ? '!' : '');
            if (strlen($line) > 24) {
                $line = $out['callsign'] . "\n" . substr($line, strlen($out['callsign']) + 1);
            }
            $packet = frameTelex($station, implode("\n", [...$lines, $line, ...$footer]), 'CONX');
            if (strlen($packet) > Hoppie::TELEX_MAX_LENGTH) {
                break;
            }
            $lines[] = $line;
        }
        return frameTelex($station, implode("\n", [...$lines, ...$footer]), 'CONX');
    }
}

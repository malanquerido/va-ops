<?php

declare(strict_types=1);

namespace VaAcars;

/** Company departures only. A booking says nothing about individual passengers. */
final class Connections
{
    private int $minimum;

    public function __construct(Config $config, private ?DeliveryState $delivery = null, private ?Timetable $timetable = null)
    {
        $this->minimum = $config->minimumTransferMinutes();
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
                    $off = FlightForecast::nearestUtcClock($leg['eobt'] ?? $leg['std'] ?? null, $now);
                }
                if ($off !== null && isset($leg['departure'], $leg['callsign'])) {
                    $booked[$leg['departure']][$leg['callsign']][] = $off;
                }
                if (empty($leg['departure']) || empty($leg['arrival']) || !empty($leg['landed']) || !empty($leg['airborne'])
                    || !empty($leg['atd']) || !empty($live['sample']['off_blocks']) || FlightPhase::offBlocks($live['sample']['phase'] ?? null)
                    || !empty($live['sample']['airborne']) || !empty($flight['sayintentions']['sample']['airborne'])
                    || !in_array(strtolower($leg['phase'] ?? ''), ['scheduled', 'preflight', 'parked', 'on ground', 'boarding'], true)) {
                    continue;
                }
                $target = $live['tobt'] ?? $live['eobt'] ?? null;
                if (isset($flight['vatsim']['viff_session']) && $this->delivery !== null) {
                    $times = $this->delivery->viffTimings($flight['vatsim']['viff_session'], $now, $flight);
                    if ($times['airborne']) {
                        continue;
                    }
                    if (isset($times['tobt'])) {
                        $target = $times['tobt'] . 'Z';
                    }
                }
                if ($target !== null) {
                    $off = FlightForecast::nearestUtcClock($target, $off ?? $now);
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
            $eta = $forecast['at'] ?? FlightForecast::nearestUtcClock($forecast['value'] ?? null, $now);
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
        $target = RecipientResolver::inbound($board, $network, $callsign);
        if ($target === false) {
            return frameTelex($station, 'CHECK ACTIVE FLIGHT.', 'CONX');
        }
        $leg = $target['flight']->booking ?? [];
        $expected = $network === Hoppie::IVAO ? 'IVAO' : 'VATSIM';
        $result = ($leg['network'] ?? '') === $expected && empty($leg['diversion_pending']) ? ($leg['connections'] ?? null) : null;
        if ($result === null || empty($board['sources']['vamsys'])) {
            return frameTelex($station, "CONX NOT AVAILABLE\nCHECK FLIGHT AND EIBT.", 'CONX');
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
            if (strlen($line) > Hoppie::TELEX_LINE_WIDTH) {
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

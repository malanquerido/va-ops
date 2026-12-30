<?php

declare(strict_types=1);

namespace VaAcars;

/** Hoppie addresses are scoped to one subnetwork. The ATC flight key never changes for delivery. */
final class RecipientResolver
{
    public static function address(string $key, array $row): string
    {
        return $row['vamsys']['hoppie_callsign'] ?? ActiveFlights::callsign($key);
    }

    /** Null allows a standalone provider lookup. False forbids fallback on conflicting evidence. */
    public static function inbound(?array $board, string $network, string $from): array|false|null
    {
        $source = $network === Hoppie::IVAO ? 'ivao' : 'vatsim';
        $blocked = $board['previous_legs'][$source] ?? [];
        if (isset($blocked[$from])) {
            return false;
        }
        $result = null;
        $reserved = false;
        foreach ($board['flights'] ?? [] as $key => $row) {
            if (ActiveFlights::hoppieRoute($row) !== $network) {
                continue;
            }
            $live = ActiveFlights::callsign($key);
            if (self::address($key, $row) !== $from) {
                // A known but unselected alias cannot fall through to a raw callsign lookup.
                $reserved = $reserved || in_array($from, [$live, $row['vamsys']['callsign'] ?? null,
                    $row['vamsys']['former_callsign'] ?? null, $row['vamsys']['crew']['callsign'] ?? null], true);
                continue;
            }
            if ($result !== null || isset($blocked[$live]) || !empty($row['vamsys']['no_live_telex'])) {
                return false;
            }
            $fresh = array_intersect_key($row, array_filter($board['sources'] ?? []));
            if (!$fresh || (isset($row['vamsys']['hoppie_callsign'])
                && (!isset($fresh['vamsys']) || (!isset($fresh[$source]) && empty($fresh['vamsys']['hoppie_continuing']))))) {
                return false;
            }
            $result = ['live' => $live, 'flight' => new Flight($fresh)];
        }
        return $result ?? ($reserved ? false : null);
    }

    public static function knownCallsigns(array $rows, array $matches, string $network): array
    {
        $known = [];
        foreach ($rows as $key => $row) {
            $route = ActiveFlights::hoppieRoute($row);
            if ($route === null || $route === $network) {
                $known[ActiveFlights::callsign($key)] = true;
            }
        }
        foreach ($matches as $match) {
            foreach ($match['candidates'] ?? [$match['key']] as $key) {
                $known[ActiveFlights::callsign($key)] = true;
            }
            $known[$match['booked']] = true;
            if (isset($match['former'])) {
                $known[$match['former']] = true;
            }
        }
        return array_keys($known);
    }

    /** Decide from the worker's batch ping. Never probe a second network for an alias. */
    public static function resolve(array $matches, array $rows, Hoppie $client, array $routes, array $previous = [], array $presence = []): array
    {
        $source = $client->network() === Hoppie::IVAO ? 'ivao' : 'vatsim';
        $owners = $legs = $held = $display = $conflicts = [];
        foreach ($rows as $row) {
            $leg = $row['vamsys'] ?? [];
            $id = $leg['session'] ?? '';
            if ($id !== '') {
                $legs[$id] = $leg;
                if (($leg['network'] ?? '') === strtoupper($source)) {
                    $owners[$leg['callsign']][$id] = true;
                }
            }
            if (isset($row[$source]['callsign'])) {
                $owners[$row[$source]['callsign']][$id] = true;
            }
        }
        // A held address must still belong to this booking and this ATC session.
        foreach ($matches as $id => $match) {
            if ($match['ready'] && isset($match['former'])) {
                $owners[$match['former']][$id] = true;
            }
            $prior = $previous[$id] ?? [];
            $contact = $prior['contact'] ?? null;
            if (isset($legs[$id]['hoppie_hold'], $contact['recipient']) && $legs[$id]['hoppie_hold'] === $contact['session']
                && ($legs[$id]['flight_id'] ?? null) === ($contact['flight_id'] ?? null)
                && ($prior['live'] ?? null) === ActiveFlights::callsign($match['key'])) {
                $held[$id] = $contact;
                $owners[$contact['recipient']][$id] = true;
            }
        }
        foreach ($matches as $id => $match) {
            $live = ActiveFlights::callsign($match['key']);
            $old = $match['former'] ?? $match['booked'];
            if (!$match['ready']) {
                $contact = $held[$id] ?? null;
                $recipient = $contact['recipient'] ?? null;
                if ($recipient !== null && ($presence[$recipient] ?? null) === 'online'
                    && !array_diff_key($owners[$recipient] ?? [], [$id => true])) {
                    $matches[$id]['recipient'] = $recipient;
                    $matches[$id]['hoppie_continuing'] = true;
                    $display[$id] = ['live' => $live, 'contact' => $contact, 'hoppie_callsign' => $recipient,
                        'hoppie_continuing' => true, 'no_live_telex' => false, 'stamp' => $legs[$id]['stamp']];
                }
                continue;
            }
            if ($live !== $old && empty($legs[$id]['crew'])) {
                $station = Config::stationForCallsign($live, $routes);
                $oldStation = Config::stationForCallsign($old, $routes);
                $liveStatus = $station ? $client->cachedPresence($station, $live, 60) : null;
                $oldStatus = $oldStation ? $client->cachedPresence($oldStation, $old, 60) : null;
                if ($liveStatus === 'offline' && $oldStatus === 'online' && !array_diff_key($owners[$old] ?? [], [$id => true])) {
                    $matches[$id]['recipient'] = $old;
                    $display[$id] = ['live' => $live, 'hoppie_callsign' => $old];
                } elseif ($liveStatus !== 'online') {
                    if ($liveStatus === 'offline' && $oldStatus === 'online') {
                        $conflicts[$id] = ['old' => $old, 'live' => $live, 'station' => $oldStation, 'leg' => $legs[$id] ?? []];
                    }
                    $matches[$id]['ready'] = false;
                    $display[$id] = ['live' => $live, 'callsign_conflict' => isset($conflicts[$id]), 'no_live_telex' => true];
                    continue;
                }
            }
            $recipient = $matches[$id]['recipient'] ?? $live;
            if (!empty($match['confirmed']) && isset($legs[$id]) && empty($legs[$id]['crew']) && empty($legs[$id]['landed'])
                && ($presence[$recipient] ?? null) === 'online' && !array_diff_key($owners[$recipient] ?? [], [$id => true])) {
                $display[$id] ??= ['live' => $live];
                $display[$id]['contact'] = ['recipient' => $recipient, 'session' => $match['session'],
                    'flight_id' => $legs[$id]['flight_id'] ?? null];
            }
        }
        return [$matches, $display, $conflicts];
    }

    public static function apply(array &$row, array $decisions): void
    {
        $decision = $decisions[$row['vamsys']['session'] ?? ''] ?? null;
        if ($decision === null) {
            return;
        }
        if (!empty($decision['hoppie_continuing'])) {
            if (($row['vamsys']['hoppie_hold'] ?? null) !== $decision['contact']['session']
                || ($row['vamsys']['flight_id'] ?? null) !== ($decision['contact']['flight_id'] ?? null)
                || ($row['vamsys']['stamp'] ?? null) !== $decision['stamp']) {
                return;
            }
        } elseif ($decision['live'] !== ($row['vatsim']['callsign'] ?? $row['ivao']['callsign'] ?? null)) {
            return;
        }
        unset($decision['live'], $decision['contact'], $decision['stamp']);
        $row['vamsys'] = $decision + $row['vamsys'];
    }

    public static function requestBoard(?array $board, string $source, array $decisions): ?array
    {
        if ($board === null) {
            return null;
        }
        foreach ($board['flights'] as &$row) {
            if (($row['vamsys']['network'] ?? '') !== strtoupper($source)) {
                continue;
            }
            self::apply($row, $decisions);
            if (!empty($row['vamsys']['no_live_telex'])) {
                $board['previous_legs'][$source][$row['vamsys']['callsign']] = true;
            }
        }
        unset($row);
        return $board;
    }
}

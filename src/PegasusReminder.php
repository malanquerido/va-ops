<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class PegasusReminder
{
    private const GRACE = 120;
    private const SPACING = 60;
    private array $scheduled = [];
    private ?int $bookingsChecked;

    public function __construct(
        private Cache $cache,
        private Hoppie $hoppie,
        private OpsLog $log,
        private Closure $report,
        array $board,
        private ?int $mapChecked,
    ) {
        $this->bookingsChecked = $board['bookings_checked'] ?? null;
        // Only scheduledLinks has checked uniqueness across live and scheduled bookings.
        $source = $hoppie->network() === Hoppie::IVAO ? 'ivao' : 'vatsim';
        foreach ($board['bookings'] ?? [] as $key => $row) {
            $b = $row['vamsys'];
            $call = $b['callsign'];
            $track = $board['flights'][$call][$source] ?? null;
            if ($b['phase'] !== 'Scheduled' || empty($b['booking_only']) || empty($b['session'])
                || !isset($board['booking_links'][$key][$source]) || empty($track['has_flight_plan'])
                || !empty($track['session_moved']) || ($b['network'] !== '' && $b['network'] !== strtoupper($source))
                || isset($board['flights'][$call]['vamsys']) || isset($board['flights'][$call . ':ivao'])
                || empty($b['aircraft']) || $b['aircraft'] === 'ZZZZ' || $b['aircraft'] !== $track['aircraft']
                || $b['departure'] === 'ZZZZ' || $b['arrival'] === 'ZZZZ'
                || $b['departure'] !== $track['departure'] || $b['arrival'] !== $track['arrival']) {
                continue;
            }
            $this->scheduled[$call] = [$b, $track];
        }
    }

    /** Called only for a waiting, unmoved departure on the receiving Hoppie route. */
    public function holdDeparture(string $station, string $call, array $candidate, array $policy, int $now): bool
    {
        $key = 'pegasus:' . $candidate['session'];
        $state = $this->cache->cached($key);
        if (isset($state['sent'])) {
            return $now < $state['sent'] + self::SPACING;
        }
        if (isset($state['moved'])) {
            return false;
        }
        [$booking, $track] = $this->scheduled[$call] ?? [null, null];
        $sample = $track['sample'] ?? [];
        $options = $policy['aircraft'][strtoupper($booking['registration'] ?? '')] ?? [];
        if ($booking === null || ($this->mapChecked ?? 0) <= $now - 120 || ($this->bookingsChecked ?? 0) <= $now - 120
            || !$policy['active'] || ($policy['enabled'] && empty($options['selected']))
            || !isset($booking['scheduled_off_blocks_at']) || abs($now - $booking['scheduled_off_blocks_at']) > 7200
            || $candidate['logon'] !== $track['session'] || $candidate['moving']
            || empty($sample['ground_at_origin']) || !empty($sample['airborne']) || !empty($sample['off_blocks'])
            || $sample['stamp'] <= $now - 120 || $this->hoppie->cachedPresence($station, $call, 75) !== 'online') {
            if ($state !== null) {
                $this->cache->expire($key);
            }
            return false;
        }
        if ($state === null || $state['booking'] !== $booking['session'] || $now - $state['seen'] > 90) {
            $state = ['first' => $now, 'stamp' => $sample['stamp'], 'booking' => $booking['session'],
                'position' => $candidate['position']];
        }
        if (!FlightPhase::withinMetres($state['position'], $candidate['position'], 3)) {
            $this->cache->store($key, ['moved' => true], FlightMatching::RECONNECT_SECONDS);
            return false;
        }
        if ($now - $state['first'] < self::GRACE || $sample['stamp'] <= $state['stamp']) {
            $this->cache->store($key, ['seen' => $now] + $state, 150);
            return true;
        }

        // The worker is locked. Reserve before sending, including for uncertain delivery.
        $this->cache->store($key, ['sent' => $now], FlightMatching::RECONNECT_SECONDS);
        $text = frameTelex($station, "PEGASUS TRACKING\nNOT DETECTED. PLEASE\nSTART TRACKING BEFORE\nPUSHBACK OR TAXI.", 'SYSINFO');
        try {
            $sent = $this->hoppie->send($station, $call, $text, automatic: true);
            $this->log->record($station, $call, 'automatic_out', $text, $sent ? 'sent' : 'rejected',
                network: $this->hoppie->network(), error: $this->hoppie->rejection());
        } catch (ApiFailure $error) {
            $this->log->record($station, $call, 'automatic_out', $text, 'unknown',
                network: $this->hoppie->network(), error: $error->getMessage());
            ($this->report)($error->getMessage(), $error);
        }
        // Throttling and the network request can consume part of the worker interval.
        if (time() > $now) {
            $this->cache->store($key, ['sent' => time()], FlightMatching::RECONNECT_SECONDS);
        }
        return true;
    }
}

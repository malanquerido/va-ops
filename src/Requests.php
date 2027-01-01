<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class Requests
{
    private const CPDLC_LOGON_NOTICE = "CPDLC LOGON TO COMPANY\nNOT POSSIBLE. INSTEAD\nSEND *START* VIA TELEX.";
    private const CPDLC_LOGON_COOLDOWN = 900;
    private const INVALID_COMMAND_NOTICE = "YOUR LAST MESSAGE COULD\nNOT BE AUTO-PROCESSED.\nPLS RESEND OR WAIT FOR\nMANUAL RPLY BY DISPATCH.";

    private TelexLimits $limits;
    private ?array $board = null;
    private array $confirmedMatches = [];

    public function __construct(
        private Hoppie $hoppie,
        private Vatsim $vatsim,
        private array $prefixes,
        private Closure $report,
        private Settings $settings,
        private Cache $cache,
        private ?OpsLog $ops = null,
        private ?Closure $vamsysFlights = null,
        private ?Closure $sayFlights = null,
        private ?Arrivals $arrivals = null,
        private ?Departures $departures = null,
        private ?Ivao $ivao = null,
        ?TelexLimits $limits = null,
        private ?NextLeg $nextLeg = null,
    ) {
        $this->limits = $limits ?? new TelexLimits($cache);
    }

    public function poll(string $station): bool
    {
        $messages = $this->receive($station);
        if ($messages === null) {
            return false;
        }
        $this->respond([$station => $messages]);
        return true;
    }

    public function receive(string $station): ?array
    {
        try {
            $messages = $this->hoppie->poll($station);
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return null;
        }
        $receivedAt = time();
        $requests = [];
        $company = array_filter($messages, fn (array $message) =>
            $message['from'] !== 'ACARS' && $this->isCompanyCallsign($message['from'])
            && ($message['type'] !== 'telex' || trim($message['text']) !== ''));
        foreach ($this->limits->incoming(array_map(self::classify(...), $company), $receivedAt) as $message) {
            $from = $message['from'];
            $command = $message['command'];
            $delay = $message['delay'];
            $formatIssue = $message['format_issue'];
            $argument = $delay === null ? ($message['airport'] ?? '') : strtoupper(trim($message['text']));
            $enabled = isset(Settings::TELEX_REPLIES[$command]) && $this->settings->telexEnabled($command)
                && ($command !== 'NEXT' || $this->nextLeg !== null)
                && ($command !== 'DLY' || $this->ops !== null);
            if (($enabled || $delay !== null) && !$this->limits->claimCommand($from, $command, $argument, $formatIssue)) {
                if ($formatIssue === null) {
                    continue;
                }
                $enabled = false;
            }
            $this->ops?->record($station, $from, $message['automatic'] ? 'automatic_in' : 'manual_in', $message['text'], 'received',
                type: $message['type'], network: $this->hoppie->network(), stamp: $receivedAt,
                expiresAt: $command === 'NEXT' ? $receivedAt + NextLegStore::BOOKING_TTL : null);
            $requests[] = $message + ['enabled' => $enabled,
                'logon_reply' => $enabled && $command === 'LOGON',
                'already_online' => $enabled && $command === 'LOGON'
                    && $this->hoppie->cachedPresence($station, $from) === 'online'];
        }
        return $requests;
    }

    /** Classify before limiting, without settings reads or provider calls. */
    private static function classify(array $message): array
    {
        $command = $message['type'] === 'telex' ? strtoupper(trim($message['text'])) : '';
        if ($command === 'LOGIN' || $command === 'START') {
            $command = 'LOGON';
        }
        $airport = $delay = $formatIssue = null;
        if (preg_match('/\A(NEXT|METAR)[ \t]+([A-Z]{4})\z/', $command, $match)) {
            [, $command, $airport] = $match;
            if ($airport === 'ICAO') {
                $formatIssue = 'placeholder';
                $airport = null;
            }
        } elseif (preg_match('/\A(?:METAR|DLY)\b/', $command, $match)) {
            $delay = $match[0] === 'DLY' ? OpsLog::delayMinutes($command) : null;
            $command = $match[0];
            $formatIssue = $delay === null ? 'syntax' : null;
        } elseif ($command === 'NEXT') {
            $command = '';
        }
        // Delay reports and malformed commands remain available to dispatch.
        $automatic = $message['type'] !== 'telex'
            || ($formatIssue === null && $command !== 'DLY' && isset(Settings::TELEX_REPLIES[$command]));
        return $message + compact('command', 'airport', 'delay', 'automatic') + ['format_issue' => $formatIssue];
    }

    /**
     * @param array<string, array> $batches Messages from each successfully polled station on this network.
     * @param (Closure(Closure): array<string, true>)|null $sendDepartures Run departures with a callback for pending DEPINFO.
     * @return array<string, true>|null Departure notifications if the worker has already run departures.
     */
    public function respond(array $batches, ?array $board = null, array $confirmedMatches = [], ?Closure $sendDepartures = null): ?array
    {
        $this->board = $board;
        $this->confirmedMatches = $confirmedMatches;
        $pending = $logons = [];
        foreach (array_keys($batches) as $station) {
            foreach ($this->ops?->pendingAutomaticReplies($station, $this->hoppie->network()) ?? [] as $message) {
                if ($message['logon_reply']) {
                    $this->hoppie->waitForLogonReply($message['aircraft'], $message['stamp'] + OpsLog::AUTOMATIC_WAIT_SECONDS);
                    $logons[$message['aircraft']] = $message;
                } else {
                    $pending[] = $message;
                }
            }
        }
        foreach ($batches as $station => $messages) {
            foreach ($messages as $message) {
                if ($message['logon_reply'] && !$this->hoppie->awaitingContact($message['from'])) {
                    $logons[$message['from']] ??= ['station' => $station, 'aircraft' => $message['from'],
                        'already_online' => $message['already_online'] ?? false];
                }
            }
        }
        $notices = $this->respondToLogons($logons, $sendDepartures);
        foreach ($pending as $message) {
            if ($this->ops !== null && $this->limits->reserve($message['aircraft'], 1, time())) {
                retryAutomaticTelex($this->ops, $this->hoppie, $message, $this->report, isReply: true);
            }
        }
        foreach ($batches as $station => $messages) {
            foreach ($messages as $message) {
                $this->reply($station, $message);
            }
        }
        return $notices;
    }

    /** @return array<string, true>|null */
    private function respondToLogons(array $logons, ?Closure $sendDepartures): ?array
    {
        $ops = $this->ops;
        $eligible = $sendDepartures !== null && $logons !== [] && $ops !== null
            ? $ops->pendingDepartureRecipients($this->hoppie->network()) : [];
        $waiting = [];
        foreach ($logons as $aircraft => $logon) {
            if (!$this->limits->reserve($aircraft, 1, time())) {
                continue;
            }
            $station = $logon['station'];
            if ($ops !== null && isset($eligible[$station][$aircraft]) && (!isset($logon['id'])
                || ($logon['stamp'] + OpsLog::AUTOMATIC_WAIT_SECONDS > time() && !$ops->belongsToAnotherFlight($logon)))) {
                $waiting[$aircraft] = $logon;
                if (!isset($logon['id'])) {
                    $this->hoppie->waitForLogonReply($aircraft, time() + OpsLog::AUTOMATIC_WAIT_SECONDS);
                }
            } else {
                $this->sendLogon($logon);
            }
        }
        if ($waiting === [] || $sendDepartures === null || $ops === null) {
            return null;
        }
        $text = $this->settings->telexText('LOGON');
        $notices = $sendDepartures(function (array $departure, Closure $buildBody, bool $singleLine) use ($ops, &$waiting, $text): ?string {
            $aircraft = $departure['aircraft'];
            $station = $departure['station'];
            $logon = $waiting[$aircraft] ?? null;
            if (($logon['station'] ?? null) !== $station) {
                return null;
            }
            $body = $buildBody();
            $separator = $singleLine ? Hoppie::SINGLE_LINE_SEPARATOR : "\n\n";
            $offset = strlen(telexHeading($station, 'DEPINFO') . $separator);
            $combined = substr_replace($body, $text . $separator, $offset, 0);
            if (strlen($combined) > Hoppie::TELEX_MAX_LENGTH) {
                $this->sendLogon($logon);
                unset($waiting[$aircraft]);
                return retryAutomaticTelex($ops, $this->hoppie, $departure, $this->report, refreshBody: static fn () => $body);
            }
            $status = retryAutomaticTelex($ops, $this->hoppie, ['logon_reply' => true] + $departure, $this->report,
                isReply: true, refreshBody: static fn () => $combined);
            if (in_array($status, ['sent', 'unknown'], true)) {
                // The departure record contains the actual packet, including the confirmation.
                if (isset($logon['id'])) {
                    $ops->deleteMessage($logon['id']);
                }
                unset($waiting[$aircraft]);
            }
            return $status;
        });
        foreach ($waiting as $logon) {
            $this->sendLogon($logon);
        }
        return $notices;
    }

    private function sendLogon(array $logon): void
    {
        $station = $logon['station'];
        $aircraft = $logon['aircraft'];
        $onlineText = 'LINK ACTIVE.';
        $alreadyOnline = $logon['already_online'] ?? str_starts_with($logon['body'] ?? '',
            telexHeading($station, 'SYSINFO') . "\n\n" . $onlineText);
        $text = $alreadyOnline ? $onlineText : $this->settings->telexText('LOGON');
        if ($this->settings->telexEnabled('HELP')) {
            $hint = 'SEND *HELP*';
            $text .= (strlen($text . ' ' . $hint) <= Hoppie::TELEX_LINE_WIDTH ? ' ' : "\n") . $hint . "\nFOR AVAIL COMMANDS.";
        }
        $body = frameTelex($station, $text, 'SYSINFO');
        if (isset($logon['id'])) {
            if ($this->ops !== null) {
                retryAutomaticTelex($this->ops, $this->hoppie, $logon, $this->report, isReply: true, refreshBody: static fn () => $body);
            }
            return;
        }
        $unavailable = $this->replyUnavailableReason($station, $aircraft);
        if ($unavailable !== null && $this->ops === null) {
            return;
        }
        $this->sendReplies($station, $aircraft, [$body], $unavailable, logonReply: true);
    }

    private function reply(string $station, array $message): void
    {
        $from = $message['from'];
        $network = $this->hoppie->network();
        $command = $message['command'];
        if ($command === 'LOGON' || $this->hoppie->awaitingContact($from)) {
            return;
        }
        if ($message['type'] !== 'telex') {
            if ($message['type'] === 'cpdlc'
                && preg_match('~\A/data2/[0-9]+//Y/REQUEST LOGON\z~i', trim($message['text']))
                && $this->settings->telexEnabled('LOGON')
                && $this->cache->claim("cpdlc-logon-notice:{$network}:{$station}:{$from}", self::CPDLC_LOGON_COOLDOWN)
                && $this->limits->canReply($from, time())) {
                $this->sendReplies($station, $from, [frameTelex($station, self::CPDLC_LOGON_NOTICE, 'SYSINFO')],
                    $this->replyUnavailableReason($station, $from));
            }
            return;
        }

        $airport = $message['airport'];
        $delay = $message['delay'];
        if (!$message['enabled'] || !isset(Settings::TELEX_REPLIES[$command])) {
            return;
        }
        if (!$this->limits->canReply($from, time())) {
            return;
        }
        if ($message['format_issue'] !== null) {
            $hint = $message['format_issue'] === 'placeholder'
                ? "TO USE *{$command} ICAO*\nPLS REPLACE ICAO WITH\nYOUR DESIRED ICAO CODE\nAND RESEND."
                : self::INVALID_COMMAND_NOTICE;
            $this->sendReplies($station, $from, [frameTelex($station, $hint, 'SYSINFO')],
                $this->replyUnavailableReason($station, $from), defer: false,
                expiresAt: $command === 'NEXT' ? time() + NextLegStore::BOOKING_TTL : null);
            return;
        }
        if ($command === 'NEXT') {
            if ($airport === null || $this->nextLeg === null
                || !$this->nextLeg->acceptsStation($station, $from)) {
                return;
            }
            $target = RecipientResolver::inbound($this->board, $network, $from);
            $flight = is_array($target) ? $target['flight'] : null;
            $match = $this->confirmedMatches[$flight?->booking['session'] ?? ''] ?? [];
            if ($flight !== null && !empty($match['confirmed']) && (!empty($match['ready']) || !empty($match['hoppie_continuing']))
                && ($match['recipient'] ?? $target['live']) === $from
                && $this->replyUnavailableReason($station, $from) === null) {
                $reply = $this->nextLeg->reply($station, $network, $airport, $flight, time(), $match);
                if ($reply !== null) {
                    $this->sendReplies($station, $from, [$reply], null, defer: false, expiresAt: time() + NextLegStore::BOOKING_TTL);
                }
            }
            return;
        }
        $unavailable = $this->replyUnavailableReason($station, $from);
        if ($unavailable !== null && $this->ops === null) {
            return;
        }
        $target = in_array($command, ['ARRINFO', 'DEPINFO', 'STANDINFO'], true)
            ? RecipientResolver::inbound($this->board, $network, $from) : null;
        if ($target === false) {
            $this->sendReplies($station, $from, [frameTelex($station, 'CHECK ACTIVE FLIGHT.', $command)], $unavailable, defer: false);
            return;
        }
        $live = $target['live'] ?? $from;
        $reply = match ($command) {
            'CONX' => [Connections::reply($station, $from, $network, $this->board)],
            'DLY' => [frameTelex($station, telexSentence("DLY {$delay} MIN RECEIVED"), 'SYSINFO')],
            'HELP' => $this->help($station),
            'VATSIM', 'IVAO', 'FRIENDS' => $this->flightList($station, $command),
            'STANDINFO' => [$this->standInfo($station, $live)],
            'ARRINFO', 'DEPINFO' => [$this->flightInfo($station, $command, $live, $target['flight'] ?? null)],
            'METAR' => $this->weather($station, $airport),
            'TEST' => [frameTelex($station, "ACARS TEST OK.\nMESSAGE RECEIVED.", 'SYSINFO')],
        };
        $this->sendReplies($station, $from, $reply, $unavailable, defer: !in_array($command, ['DLY', 'CONX'], true));
    }

    private function replyUnavailableReason(string $station, string $recipient): ?string
    {
        try {
            return $this->hoppie->unavailableReason($station, $recipient, receivedFromRecipient: true);
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return $error->getMessage();
        }
    }

    private function sendReplies(string $station, string $recipient, array $parts, ?string $unavailable,
        bool $logonReply = false, bool $defer = true, ?int $expiresAt = null): void
    {
        if (($unavailable !== null && !$defer) || (!$logonReply && !$this->limits->reserve($recipient, count($parts), time()))) {
            return;
        }
        if ($logonReply) {
            $this->hoppie->waitForLogonReply($recipient, time() + OpsLog::AUTOMATIC_WAIT_SECONDS);
        }
        $key = $logonReply ? OpsLog::LOGON_KEY_PREFIX . $this->hoppie->network() . ':' . $recipient : null;
        foreach ($parts as $part) {
            if ($unavailable !== null) {
                if (!$defer) {
                    return;
                }
                $this->ops?->deferAutomatic($key, $station, $recipient, 'automatic_reply_out', $part, $unavailable, $this->hoppie->network());
                continue;
            }
            try {
                $sent = $this->hoppie->send($station, $recipient, $part, automatic: true, logonReply: $logonReply);
                if (!$sent && $this->hoppie->wasBlockedBeforeSend() && $this->ops !== null) {
                    if (!$defer) {
                        return;
                    }
                    $unavailable = $this->hoppie->rejection();
                    $this->ops->deferAutomatic($key, $station, $recipient, 'automatic_reply_out', $part, $unavailable, $this->hoppie->network());
                    continue;
                }
                $this->ops?->record($station, $recipient, 'automatic_reply_out', $part, $sent ? 'sent' : 'rejected',
                    network: $this->hoppie->network(), error: $this->hoppie->rejection(), expiresAt: $expiresAt);
                if (!$sent) {
                    ($this->report)("Hoppie reply from {$station}: TELEX rejected.", null, 'Hoppie telex ' . $station);
                    break;
                }
            } catch (ApiFailure $error) {
                $this->ops?->record($station, $recipient, 'automatic_reply_out', $part, 'unknown', network: $this->hoppie->network(), error: $error->getMessage(), expiresAt: $expiresAt);
                ($this->report)($error->getMessage(), $error);
                break;
            }
        }
    }

    private function help(string $station): array
    {
        $intro = $this->settings->telexText('HELP');
        $lines = $intro === '' ? [] : [$intro];
        $commands = [
            'ARRINFO' => 'ARRINFO - ARRIVAL INFO',
            'CONX' => 'CONX - ONWARD FLIGHTS',
            'DEPINFO' => 'DEPINFO - DEPARTURE INFO',
            'DLY' => 'DLY 20 WX - DELAY MIN',
            'FRIENDS' => 'FRIENDS - ALL FLIGHTS',
            'HELP' => 'HELP - COMMANDS',
            'IVAO' => 'IVAO - IVAO FLIGHTS',
            'LOGON' => 'LOGON/START - SIGN-IN',
            'METAR' => 'METAR ICAO - WEATHER',
            'NEXT' => 'NEXT ICAO - BOOK FLIGHT',
            'STANDINFO' => 'STANDINFO - UK ARR STAND',
            'TEST' => 'TEST - ACARS LINK',
            'VATSIM' => 'VATSIM - VATSIM FLIGHTS',
        ];
        ksort($commands);
        foreach ($commands as $command => $line) {
            if (!$this->settings->telexEnabled($command) || !$this->flightFeedAvailable($command)) {
                continue;
            }
            $lines[] = $line;
        }
        return self::pages($station, 'SYSINFO', 'ACARS COMMANDS', $lines, inlinePageNumber: true);
    }

    private function weather(string $station, string $icao): array
    {
        try {
            return self::pages($station, 'METAR', 'METAR ' . $icao,
                explode("\n", wrapTelexText($this->vatsim->metar($icao), Hoppie::TELEX_LINE_WIDTH)));
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return [frameTelex($station, "METAR NOT AVAILABLE\nFOR {$icao}.", 'METAR')];
        }
    }

    private function flightFeedAvailable(string $command): bool
    {
        return match ($command) {
            'CONX' => $this->board !== null,
            'NEXT' => $this->nextLeg !== null,
            'DLY' => $this->ops !== null,
            'STANDINFO' => $this->hoppie->network() === Hoppie::VATSIM && $this->vatsim->enabled() && $this->arrivals !== null,
            'VATSIM' => $this->vatsim->enabled(),
            'IVAO' => $this->ivao !== null,
            default => true,
        };
    }

    private function flightList(string $station, string $command): array
    {
        if (!$this->flightFeedAvailable($command)) {
            return [frameTelex($station, "{$command} FEED DISABLED.", 'FLTINFO')];
        }
        [$flights, $failed] = $this->flights($command);
        $columns = match ($command) {
            'VATSIM' => 'FLIGHT  DEP  ARR  NAME',
            'FRIENDS' => 'FLIGHT  DEP  ARR  NETW',
            default => 'FLIGHT  DEP  ARR',
        };
        $rows = $failed ? ['SOME DATA UNAVAILABLE.'] : [];
        if ($flights === []) {
            $rows[] = $failed ? 'TRY AGAIN LATER.' : 'NO COMPANY FLIGHTS.';
        }
        foreach ($flights as $callsign => $flight) {
            $route = ($flight['departure'] ?? '----') . ' ' . ($flight['arrival'] ?? '----');
            $label = $command === 'FRIENDS' ? $flight['source'] : ($flight['name'] ?? '');
            $suffix = $label === '' ? '' : ' ' . $label;
            if (strlen($callsign) <= 7) {
                $rows[] = str_pad($callsign, 7) . ' ' . $route . $suffix;
            } else {
                $rows[] = $callsign . "\n        " . $route . $suffix;
            }
        }
        return self::pages($station, 'FLTINFO', $columns, $rows);
    }

    private function standInfo(string $station, string $callsign): string
    {
        if (!$this->flightFeedAvailable('STANDINFO')) {
            return frameTelex($station, 'VATSIM UK ONLY.', 'STANDINFO');
        }
        // Never resolve a UKCP assignment against a booking or another network.
        [$flights, $failed] = $this->flights('VATSIM');
        $airport = $flights[$callsign]['arrival'] ?? null;
        if ($airport === null) {
            return frameTelex($station, $failed ? 'DATA UNAVAILABLE.' : 'NO ACTIVE FLIGHT PLAN.', 'STANDINFO');
        }
        $details = $this->arrivals->standDetails($airport, $callsign);
        $stand = $details['stand'] ?? null;
        $body = telexSentence($stand === null ? "{$airport} NO STAND INFO" : "{$airport} EXPECT {$stand}");
        if (isset($details['source'])) {
            $body .= "\nUKCP " . $details['source'];
        }
        return frameTelex($station, $body . "\nSUBJECT TO ATC.", 'STANDINFO');
    }

    /** @param 'ARRINFO'|'DEPINFO' $command */
    private function flightInfo(string $station, string $command, string $callsign, ?Flight $flight): string
    {
        if ($flight !== null) {
            if ($command === 'ARRINFO' && !empty($flight->booking['diversion_pending'])) {
                return frameTelex($station, 'DESTINATION PENDING.', 'ARRINFO');
            }
            $map = [];
            if (!empty($flight->booking['session']) && $this->vamsysFlights !== null) {
                try {
                    $map = ($this->vamsysFlights)();
                } catch (ApiFailure $error) {
                    ($this->report)($error->getMessage(), $error);
                }
            }
            $data = $flight->briefing($map);
        } else {
            $data = $this->standalonePlan($callsign);
        }
        $airport = $data[$command === 'ARRINFO' ? 'arrival' : 'departure'] ?? null;
        if ($airport === null || ($command === 'DEPINFO' && !isset($data['arrival']))) {
            return frameTelex($station, "{$command} NOT AVAILABLE\nNO ACTIVE FLIGHT PLAN.", $command);
        }
        $booking = $data['booking'] ?? [];
        $registration = strtoupper(telexField($booking['aircraft']['registration'] ?? null, ''));
        $singleLine = !empty($this->settings->aircraftPolicy()['aircraft'][$registration]['single_line']);
        return match ($command) {
            'ARRINFO' => $this->arrivals?->message($station, $callsign, $airport,
                $booking + ['aircraft' => ['code' => $data['aircraft'] ?? null], 'network_session' => $data['network_session'] ?? null], $singleLine)
                ?? frameTelex($station, 'ARRINFO NOT AVAILABLE.', $command),
            'DEPINFO' => $this->departures?->message($station, $callsign, $airport, $data, $booking, $singleLine)
                ?? frameTelex($station, 'DEPINFO NOT AVAILABLE.', $command),
        };
    }

    private function standalonePlan(string $callsign): array
    {
        [$flights] = $this->flights($this->hoppie->network() === Hoppie::IVAO ? 'IVAO' : null);
        $data = $flights[$callsign] ?? [];
        if ($this->hoppie->network() === Hoppie::IVAO && $this->vamsysFlights !== null) {
            try {
                $booking = departureBooking(($this->vamsysFlights)(), $callsign, $data['departure'] ?? null, 'IVAO', $data['arrival'] ?? null);
                $data['booking'] = $booking;
                $data['departure'] ??= icaoCode($booking['departureAirport']['icao'] ?? null);
                $data['arrival'] ??= icaoCode($booking['arrivalAirport']['icao'] ?? null);
                $data['aircraft'] ??= $booking['aircraft']['code'] ?? null;
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error);
            }
        }
        return $data;
    }

    private function flights(?string $command = null): array
    {
        $sources = [];
        if ($command !== 'IVAO' && $this->vatsim->enabled()
            && ($command !== 'FRIENDS' || $this->settings->telexEnabled('VATSIM'))) {
            $sources['VATSIM'] = fn (): array => $this->vatsim->data()['pilots'];
        }
        if ($this->ivao !== null && ($command === 'IVAO' || ($command === 'FRIENDS' && $this->settings->telexEnabled('IVAO')))) {
            $sources['IVAO'] = $this->ivao->flights(...);
        }
        $allSources = $command === null || $command === 'FRIENDS';
        if ($allSources && $this->sayFlights !== null) {
            $sources['SI'] = $this->sayFlights;
        }
        if ($allSources && $this->vamsysFlights !== null) {
            $sources['VAMSYS'] = $this->vamsysFlights;
        }
        $flights = [];
        $failed = false;
        foreach ($sources as $source => $load) {
            try {
                $rows = $load();
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error, $source === 'IVAO' ? 'IVAO feed' : null);
                $failed = true;
                continue;
            }
            foreach ($rows as $row) {
                // The default standalone lookup is for a VATSIM request. FRIENDS still lists both networks.
                if ($command === null && $source === 'VAMSYS' && strtoupper((string) ($row['booking']['network'] ?? '')) === 'IVAO') {
                    continue;
                }
                [$callsign, $departure, $arrival, $aircraft] = match ($source) {
                    'VATSIM', 'IVAO' => [$row['callsign'] ?? '', $row['departure'] ?? null, $row['arrival'] ?? null, $row['aircraft'] ?? null],
                    'SI' => [$row['flight_icao'] ?? '', ...SayIntentions::trackerAirports($row), $row['aircraft_icao'] ?? null],
                    'VAMSYS' => [$row['booking']['callsign'] ?? '', $row['departureAirport']['icao'] ?? null,
                        $row['arrivalAirport']['icao'] ?? null, $row['aircraft']['code'] ?? null],
                };
                $callsign = is_string($callsign) ? strtoupper($callsign) : '';
                if (!$this->isCompanyCallsign($callsign)) {
                    continue;
                }
                if ($source === 'IVAO' && isset($flights[$callsign])) {
                    continue;
                }
                $entry = $flights[$callsign] ?? ['source' => $source];
                if ($source === 'VATSIM' || $source === 'IVAO') {
                    $entry['network_session'] = $row['logon_time'] ?? null;
                }
                $departure = icaoCode($departure);
                $arrival = icaoCode($arrival);
                $entry['departure'] ??= $departure;
                if ($departure === $entry['departure']) {
                    $entry['arrival'] ??= $arrival;
                }
                $entry['aircraft'] ??= telexField($aircraft, '') ?: null;
                if ($source === 'IVAO') {
                    $entry['eobt'] ??= $row['eobt'] ?? null;
                }
                if ($source === 'VATSIM') {
                    $entry['eobt'] ??= $row['eobt'] ?? null;
                    $name = telexField(normalizeTelex($row['name'] ?? ''), '');
                    if ($name !== '' && !preg_match('/^[0-9]+$/D', $name)) {
                        $entry['name'] ??= rtrim(substr($name, 0, 6));
                    }
                }
                if ($source === 'VAMSYS' && $entry['departure'] === $departure && $entry['arrival'] === $arrival) {
                    $entry['booking'] ??= $row;
                }
                $flights[$callsign] = $entry;
            }
        }
        ksort($flights, SORT_NATURAL);
        return [$flights, $failed];
    }

    private function isCompanyCallsign(string $callsign): bool
    {
        if (!preg_match(Hoppie::STATION_PATTERN, $callsign)) {
            return false;
        }
        foreach ($this->prefixes as $prefix) {
            if (str_starts_with($callsign, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function pages(string $station, string $type, string $title, array $lines, bool $inlinePageNumber = false): array
    {
        $single = frameTelex($station, implode("\n", [$title, ...$lines]), $type);
        if (strlen($single) <= Hoppie::TELEX_MAX_LENGTH) {
            return [$single];
        }
        $pages = [];
        $page = [];
        $pageTitle = static fn (int $number, int $total): string => match (true) {
            $inlinePageNumber => "{$title} {$number}/{$total}",
            $type === 'FLTINFO' => "PAGE {$number}/{$total}\n{$title}",
            default => "{$title}\nPAGE {$number}/{$total}",
        };
        $maxPages = count($lines);
        $pageOverhead = $inlinePageNumber ? strlen(frameTelex($station, $pageTitle($maxPages, $maxPages), $type))
            : strlen(frameTelex($station, $title, $type)) + Hoppie::TELEX_LINE_WIDTH;
        $size = $pageOverhead;
        foreach ($lines as $line) {
            $length = strlen($line) + 1;
            if ($size + $length > Hoppie::TELEX_MAX_LENGTH) {
                $pages[] = $page;
                $page = [];
                $size = $pageOverhead;
            }
            $page[] = $line;
            $size += $length;
        }
        $pages[] = $page;
        return array_map(static fn (array $page, int $index): string =>
            frameTelex($station, implode("\n", [$pageTitle($index + 1, count($pages)), ...$page]), $type),
            $pages, array_keys($pages));
    }
}

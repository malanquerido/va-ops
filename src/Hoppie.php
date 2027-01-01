<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

function telexHeading(string $station, string $type = 'COMPANY MSG'): string
{
    $heading = "{$type} FROM {$station}";
    return in_array($type, ['COMPANY MSG', 'SYSINFO'], true) && strlen($heading) > Hoppie::TELEX_LINE_WIDTH ? "{$type} FROM\n{$station}" : $heading;
}

function frameTelex(string $station, string $body, string $type = 'COMPANY MSG', bool $singleLine = false): string
{
    return implode($singleLine ? Hoppie::SINGLE_LINE_SEPARATOR : "\n\n",
        [telexHeading($station, $type), $singleLine ? $body : wrapTelexText($body), 'END']);
}

function telexSentence(string $text, int $width = Hoppie::TELEX_LINE_WIDTH): string
{
    $text = rtrim($text);
    $last = substr(strrchr("\n" . $text, "\n"), 1);
    if ($last === '') {
        return $text;
    }
    if (str_ends_with($last, '.')) {
        return strlen($last) <= $width ? $text : substr($text, 0, -1);
    }
    return strlen($last) < $width && !preg_match('/[!?]$/D', $last) ? $text . '.' : $text;
}

/** Preserve report data and omit a period when wrapping would leave it on its own line. */
function wrapTelexText(string $text, int $width = Hoppie::TELEX_LINE_WIDTH): string
{
    return implode("\n", array_map(static function (string $line) use ($width): string {
        if (strlen($line) <= $width) {
            return $line;
        }
        $parts = explode("\n", wordwrap($line, $width, "\n", true));
        return implode("\n", array_filter($parts, static fn (string $part): bool => trim($part) !== '.'));
    }, explode("\n", $text)));
}

function normalizeTelex(string $text): string
{
    return strtoupper(strtr($text, [
        'ä' => 'AE', 'Ä' => 'AE', "a\u{0308}" => 'AE', "A\u{0308}" => 'AE',
        'ö' => 'OE', 'Ö' => 'OE', "o\u{0308}" => 'OE', "O\u{0308}" => 'OE',
        'ü' => 'UE', 'Ü' => 'UE', "u\u{0308}" => 'UE', "U\u{0308}" => 'UE',
        'ß' => 'SS', 'ẞ' => 'SS',
    ]));
}

final class Hoppie
{
    private const URL = 'https://www.hoppie.nl/acars/system/connect.html';
    public const STATION_PATTERN = '/^[A-Z0-9][A-Z0-9_-]{0,15}$/D';
    public const GROUND_STATION_PATTERN = '/^[A-Z0-9][A-Z0-9_-]{2,5}$/D';
    public const TELEX_MAX_LENGTH = 220;
    public const TELEX_LINE_WIDTH = 24;
    public const SINGLE_LINE_SEPARATOR = ' / ';
    public const VATSIM = 'hoppie';
    public const IVAO = 'hoppie-ivao';
    public const LOGON_SETTINGS = [self::VATSIM => 'HOPPIE_LOGON_VATSIM', self::IVAO => 'HOPPIE_LOGON_IVAO'];
    public const LABELS = [self::VATSIM => 'Hoppie (VATSIM)', self::IVAO => 'Hoppie (IVAO)'];
    public const MISSING_LOGON = 'Set a Hoppie logon in .env to enable TELEX.';
    private const SEND_PRESENCE_MAX_AGE = 75;
    private ?string $rejection = null;
    private bool $blockedBeforeSend = false;
    private array $presence = [];
    private array $logonReplyDeadlines = [];
    private array $awaitingContact = [];
    private ?OpsLog $contacts = null;

    public function useContacts(OpsLog $contacts, array $newLandings): void
    {
        $this->contacts = $contacts;
        $this->awaitingContact = [];
        foreach ($newLandings as $callsign) {
            unset($this->logonReplyDeadlines[$callsign]);
            if ($this->cache?->has($this->logonReplyKey($callsign))) {
                $this->cache->expire($this->logonReplyKey($callsign));
            }
            foreach ($this->stations as $station) {
                $key = $this->presenceKey($station, $callsign);
                unset($this->presence[$key]);
                if ($this->cache?->has($key)) {
                    $this->cache->expire($key);
                }
            }
        }
    }

    public function awaitingContact(string $callsign): bool
    {
        return $this->awaitingContact[$callsign] ??= $this->contacts?->awaitingContact($this->network, $callsign) ?? false;
    }

    public function __construct(
        private Http $http,
        private string $logon,
        private array $stations,
        private ?Cache $cache = null,
        private int $presenceTtl = Config::DEFAULT_LIVE_DATA_MAX_AGE_SECONDS,
        private string $network = self::VATSIM,
        private ?HoppieThrottle $throttle = null,
    ) {
    }

    /** @return array<string, self> Configured Hoppie subnetworks. */
    public static function configured(Config $config, Http $http, array $stations, Cache $cache): array
    {
        $clients = [];
        $throttle = new HoppieThrottle($cache);
        $seen = [];
        foreach (self::LOGON_SETTINGS as $network => $setting) {
            $logon = $config->get($setting);
            if ($logon !== '' && $stations !== []) {
                if (in_array($logon, $seen, true)) {
                    throw new RuntimeException('Hoppie VATSIM and IVAO require separate logon codes.');
                }
                $seen[] = $logon;
                $clients[$network] = new self($http, $logon, $stations, $cache, $config->liveDataMaxAgeSeconds(), $network, $throttle);
            }
        }
        return $clients;
    }

    public function network(): string
    {
        return $this->network;
    }

    public static function forRoute(array $clients, ?string $route): array
    {
        return $route === null ? $clients : array_intersect_key($clients, [$route => true]);
    }

    public function pauseReason(): ?string
    {
        return $this->throttle?->pauseReason();
    }

    public function poll(string $station): array
    {
        $body = $this->exchange($station, 'SERVER', 'poll');
        if ($body === 'ok') {
            return [];
        }
        if (!preg_match('/^ok\s+\{/', $body)) {
            throw new ApiFailure("Hoppie poll at {$station}: rejected or malformed response.", service: $this->service('poll') . ' ' . $station);
        }

        $pattern = '/\G\s*\{(?:\d+\s+)?([A-Za-z0-9_-]+)\s+([a-z]+)\s+(?<packet>\{(?:[^{}]++|(?&packet))*\})\s*\}/i';
        $messages = [];
        $offset = 2;
        $skipped = 0;
        $length = strlen($body);
        while ($offset < $length) {
            if (preg_match($pattern, $body, $match, 0, $offset) === 1) {
                $offset += strlen($match[0]);
                $messages[] = [
                    'from' => strtoupper($match[1]),
                    'type' => strtolower($match[2]),
                    'text' => substr($match['packet'], 1, -1),
                ];
                continue;
            }

            // Only resume at a proven outer boundary. A payload can itself look like a command.
            $next = self::afterMalformedFrame($body, $offset);
            if ($next === null) {
                break;
            }
            ++$skipped;
            $offset = $next;
        }
        if (!$messages) {
            throw new ApiFailure("Hoppie poll at {$station}: invalid message framing.", service: $this->service('poll') . ' ' . $station);
        }
        if ($skipped || $offset < $length) {
            error_log(sprintf('%s at %s: kept %d messages, skipped %d malformed frames%s.',
                $this->service('poll'), $station, count($messages), $skipped,
                $offset < $length ? ', discarded ambiguous remainder' : ''));
        }
        return $messages;
    }

    private static function afterMalformedFrame(string $body, int $offset): ?int
    {
        $offset += strspn($body, " \t\n\r\v\f", $offset);
        if (($body[$offset] ?? null) !== '{') {
            return null;
        }
        $depth = 1;
        $length = strlen($body);
        while (++$offset < $length) {
            if ($body[$offset] === '{') {
                ++$depth;
            } elseif ($body[$offset] === '}') {
                --$depth;
                if ($depth === 0) {
                    return $offset + 1;
                }
            }
        }
        return null;
    }

    /**
     * False means that sending was blocked locally or rejected by Hoppie.
     * Transport or protocol failures leave acceptance unknown.
     */
    public function send(string $station, string $recipient, string $text, bool $automatic = false, bool $logonReply = false): bool
    {
        $this->rejection = null;
        $this->blockedBeforeSend = false;
        if (!preg_match(self::STATION_PATTERN, $recipient) || trim($text) === '') {
            throw new RuntimeException('Invalid TELEX recipient or empty message.');
        }
        if ($automatic && $this->awaitingContact($recipient)) {
            $this->blockedBeforeSend = true;
            $this->rejection = 'Waiting for fresh aircraft contact after landing.';
            return false;
        }
        if ($automatic && !$logonReply && $this->isWaitingForLogonReply($recipient)) {
            $this->blockedBeforeSend = true;
            $this->rejection = 'Waiting for OPS to acknowledge the ACARS logon.';
            return false;
        }
        if (!$automatic && strlen($text) > self::TELEX_MAX_LENGTH) {
            $this->rejection = 'TELEX exceeds the ' . self::TELEX_MAX_LENGTH . '-character limit.';
            return false;
        }
        try {
            $unavailable = match ($this->presenceForSend($station, $recipient)) {
                'online' => null,
                'offline' => "Could not send TELEX to {$recipient}. Callsign no longer online.",
                'station_offline' => "Could not send TELEX to {$recipient}. Ground station {$station} is offline.",
                default => "Could not verify Hoppie status for {$recipient}. Try again shortly.",
            };
        } catch (ApiFailure $error) {
            $unavailable = $error->status === 429 ? $error->getMessage()
                : "Could not check Hoppie status for {$recipient}.\n" . $error->getMessage();
        }
        if ($unavailable !== null) {
            $this->blockedBeforeSend = true;
            $this->rejection = $unavailable;
            return false;
        }
        try {
            $body = $this->exchange($station, $recipient, 'telex', $text);
        } catch (ApiFailure $error) {
            if ($error->status !== 429) {
                throw $error;
            }
            $this->blockedBeforeSend = true;
            $this->rejection = $error->getMessage();
            return false;
        }
        if ($body === 'ok') {
            if ($logonReply) {
                unset($this->logonReplyDeadlines[$recipient]);
                $this->cache?->expire($this->logonReplyKey($recipient));
            }
            return true;
        }
        if (preg_match('/^error(?:\s|$)/i', $body)) {
            $reason = str_ireplace($this->logon, '[redacted]', $body);
            $this->rejection = "Hoppie rejected the TELEX to {$recipient}.\n"
                . substr(preg_replace('/[^\x20-\x7e]/', ' ', $reason), 0, 250);
            return false;
        }
        throw new ApiFailure("Hoppie send from {$station}: unexpected acknowledgement.", service: $this->service('telex') . ' ' . $station);
    }

    public function waitForLogonReply(string $recipient, int $until): void
    {
        $seconds = $until - time();
        if ($seconds > 0) {
            $this->logonReplyDeadlines[$recipient] = $until;
            $this->cache?->store($this->logonReplyKey($recipient), ['pending' => true], $seconds);
        }
    }

    private function isWaitingForLogonReply(string $recipient): bool
    {
        return ($this->logonReplyDeadlines[$recipient] ?? 0) > time()
            || ($this->cache?->has($this->logonReplyKey($recipient)) ?? false);
    }

    private function logonReplyKey(string $recipient): string
    {
        return 'hoppie-logon-reply:' . $this->network . ':' . $recipient;
    }

    public function rejection(): ?string
    {
        return $this->rejection;
    }

    public function wasBlockedBeforeSend(): bool
    {
        return $this->blockedBeforeSend;
    }

    public function recordPresenceRefresh(string $station, array $online): void
    {
        $this->cache?->store($this->presenceKey($station, ''), [
            'checked_at' => time(),
            'online' => $online,
        ], 2 * $this->presenceTtl);
    }

    public function presenceIsFresh(): bool
    {
        foreach ($this->stations as $station) {
            $last = $this->cache?->cached($this->presenceKey($station, ''));
            if (($last['checked_at'] ?? 0) <= time() - $this->presenceTtl) {
                return false;
            }
        }
        return true;
    }

    public function recentOnline(): array
    {
        $online = [];
        foreach ($this->stations as $station) {
            $last = $this->cache?->cached($this->presenceKey($station, ''));
            foreach ($last['online'] ?? [] as $callsign) {
                $online[$callsign] = $station;
            }
        }
        return $online;
    }

    public function cachedPresence(string $station, string $recipient, ?int $maxAge = null): ?string
    {
        return $this->cachedPresenceObservation($station, $recipient, $maxAge)['status'] ?? null;
    }

    public function cachedPresenceObservation(string $station, string $recipient, ?int $maxAge = null): ?array
    {
        $key = $this->presenceKey($station, $recipient);
        $local = $this->presence[$key] ?? null;
        $now = time();
        $presence = ($local['expires'] ?? 0) > $now ? $local : $this->cache?->cached($key);
        if ($maxAge !== null && ($presence['checked_at'] ?? 0) <= $now - $maxAge) {
            return null;
        }
        return $presence;
    }

    public function unavailableReason(string $station, string $recipient, bool $receivedFromRecipient = false): ?string
    {
        return self::presenceMessage($this->presenceForSend($station, $recipient, $receivedFromRecipient), $station, $recipient);
    }

    private function presenceForSend(string $station, string $recipient, bool $receivedFromRecipient = false): ?string
    {
        $status = $this->cachedPresence($station, $recipient, self::SEND_PRESENCE_MAX_AGE);
        if ($status === null || ($receivedFromRecipient && $status !== 'online')) {
            $status = $this->refreshPresence($station, [$recipient => $station])[$recipient];
        }
        return $status;
    }

    public static function presenceMessage(?string $status, string $station, string $recipient): ?string
    {
        return match ($status) {
            'online' => null,
            'station_offline' => "Ground station {$station} is not online on Hoppie.",
            'offline' => "{$recipient} is not online on Hoppie.",
            default => 'Hoppie status is awaiting the next worker check.',
        };
    }

    /** @param array<string, string> $routes Aircraft callsigns and their sending stations. */
    public function refreshPresence(string $from, array $routes): array
    {
        if ($routes === []) {
            return [];
        }
        $requested = array_values(array_unique([...array_values($routes), ...array_keys($routes)]));
        $online = array_fill_keys($this->online($from, $requested), true);
        $now = time();
        $statuses = [];
        foreach ($routes as $callsign => $station) {
            $callsign = (string) $callsign;
            $status = !isset($online[$station]) ? 'station_offline' : (isset($online[$callsign]) ? 'online' : 'offline');
            $key = $this->presenceKey($station, $callsign);
            $statuses[$callsign] = $status;
            if ($this->cache !== null || $status === 'online') {
                $presence = ['status' => $status, 'checked_at' => $now];
                $this->presence[$key] = $presence + ['expires' => $now + $this->presenceTtl];
                $this->cache?->store($key, $presence, $this->presenceTtl);
            }
        }
        return $statuses;
    }

    private function presenceKey(string $station, string $recipient): string
    {
        return 'hoppie-presence:' . hash('sha256', $this->logon) . ':' . $station . ':' . $recipient;
    }

    public function online(string $station, array $callsigns): array
    {
        $body = $this->exchange($station, 'SERVER', 'ping', implode(' ', $callsigns));
        if (!preg_match('/^ok(?:\s+(\{?[A-Z0-9_\-\s]+\}?))?$/iD', $body, $match)) {
            throw new ApiFailure('Hoppie presence check: rejected or malformed response.', service: $this->service('ping') . ' ' . $station);
        }
        $listed = preg_split('/\s+/', trim($match[1] ?? '', "{} \r\n\t"));
        return array_values(array_intersect($callsigns, array_map('strtoupper', $listed)));
    }

    public function ping(string $station): void
    {
        if ($this->exchange($station, 'SERVER', 'ping') !== 'ok') {
            throw new ApiFailure("Hoppie ping at {$station}: rejected or malformed response.");
        }
    }

    private function exchange(string $from, string $to, string $type, string $packet = ''): string
    {
        if ($this->logon === '' || !in_array($from, $this->stations, true)) {
            throw new RuntimeException('Hoppie requires a logon and a configured ground station.');
        }
        $request = fn (): string => $this->http->request($this->service($type), self::URL, form: [
            'logon' => $this->logon,
            'from' => $from,
            'to' => $to,
            'type' => $type,
            'packet' => $packet,
        ]);
        return trim($this->throttle === null ? $request() : $this->throttle->request($request));
    }

    private function service(string $type): string
    {
        return ($this->network === self::IVAO ? 'Hoppie IVAO ' : 'Hoppie ') . $type;
    }
}

final class HoppieThrottle
{
    public const SERVICE = 'Hoppie rate limit';
    private const KEY = 'hoppie:backoff';

    public function __construct(private Cache $cache)
    {
    }

    public function request(\Closure $request): string
    {
        $now = time();
        $previous = $this->cache->cached(self::KEY) ?? [];
        if (($previous['until'] ?? 0) > $now) {
            throw self::paused($previous['until']);
        }
        try {
            $body = $request();
        } catch (ApiFailure $error) {
            if ($error->status !== 429) {
                throw $error;
            }
            $now = time();
            $retry = $error->retryAfter ?? '';
            $deadline = ctype_digit($retry) ? $now + min((int) $retry, PHP_INT_MAX - $now - 3600)
                : (strtotime($retry, $now) ?: 0);
            $state = $this->cache->update(self::KEY, static function (array $state) use ($now, $deadline): array {
                $failures = min(5, ($state['failures'] ?? 0) + 1);
                $until = $deadline > $now ? $deadline : $now + min(900, 60 * (2 ** ($failures - 1)));
                return ['until' => max($until, $state['until'] ?? 0), 'failures' => $failures];
            }, static fn (array $state): int => max(3600, $state['until'] - time() + 3600));
            throw self::paused($state['until']);
        }
        if ($previous !== []) {
            $this->cache->update(self::KEY, static fn (array $current): array => $current === $previous ? [] : $current,
                static fn (): int => 0);
        }
        return $body;
    }

    public function pauseReason(): ?string
    {
        $until = $this->cache->cached(self::KEY)['until'] ?? 0;
        return $until > time() ? self::paused($until)->getMessage() : null;
    }

    private static function paused(int $until): ApiFailure
    {
        return new ApiFailure('Hoppie is rate-limiting requests. Try again after ' . gmdate('H:i:s', $until) . ' UTC.', 429, self::SERVICE);
    }
}

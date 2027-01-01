<?php

declare(strict_types=1);

namespace VaAcars;

final class Vatsim
{
    private array|ApiFailure|null $snapshot = null;
    private const METAR_REFRESH = 300;
    private const METAR_MAX_AGE = 1800;

    public function __construct(
        private Http $http,
        private Cache $cache,
        private int $liveDataMaxAgeSeconds = Config::DEFAULT_LIVE_DATA_MAX_AGE_SECONDS,
        private bool $useStoredSnapshot = true,
        private bool $enabled = true,
    ) {
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function data(bool $refresh = false): array
    {
        if (!$this->enabled) {
            return ['pilots' => [], 'atis' => []];
        }
        if (!$refresh) {
            if ($this->snapshot instanceof ApiFailure) {
                throw $this->snapshot;
            }
            if ($this->snapshot !== null) {
                return $this->snapshot;
            }
        }
        try {
            $data = $refresh || !$this->useStoredSnapshot ? null : $this->cache->cached('vatsim');
            if ($data === null) {
                $url = 'https://data.vatsim.net/v3/vatsim-data.json';
                $raw = jsonResponse($this->http->request('VATSIM feed', $url), 'VATSIM feed');
                if (!is_array($raw['pilots'] ?? null) || !array_is_list($raw['pilots'])
                    || !is_array($raw['atis'] ?? null) || !array_is_list($raw['atis'])) {
                    throw new ApiFailure('VATSIM feed: pilots or ATIS missing.', service: 'VATSIM feed');
                }
                $data = [
                    'updated_at' => FlightPhase::timestamp($raw['general']['update_timestamp'] ?? null),
                    'received_at' => time(),
                    'pilots' => array_map(static fn (array $pilot): array => [
                        'callsign' => $pilot['callsign'] ?? '',
                        'cid' => (int) ($pilot['cid'] ?? 0),
                        'name' => is_string($pilot['name'] ?? null) ? $pilot['name'] : '',
                        'has_flight_plan' => !empty($pilot['flight_plan']),
                        'departure' => $pilot['flight_plan']['departure'] ?? '',
                        'arrival' => $pilot['flight_plan']['arrival'] ?? '',
                        'aircraft' => ($pilot['flight_plan']['aircraft_short'] ?? '') ?: ($pilot['flight_plan']['aircraft'] ?? ''),
                        'alternate' => $pilot['flight_plan']['alternate'] ?? '',
                        'flight_rules' => $pilot['flight_plan']['flight_rules'] ?? '',
                        'route' => $pilot['flight_plan']['route'] ?? '',
                        'remarks' => $pilot['flight_plan']['remarks'] ?? null,
                        'assigned_squawk' => $pilot['flight_plan']['assigned_transponder'] ?? null,
                        'eobt' => $pilot['flight_plan']['deptime'] ?? '',
                        'enroute_time' => $pilot['flight_plan']['enroute_time'] ?? '',
                        'logon_time' => $pilot['logon_time'] ?? null,
                        'last_updated' => $pilot['last_updated'] ?? null,
                        'groundspeed' => $pilot['groundspeed'] ?? null,
                        'heading' => $pilot['heading'] ?? null,
                        'squawk' => $pilot['transponder'] ?? null,
                        'latitude' => $pilot['latitude'] ?? null,
                        'longitude' => $pilot['longitude'] ?? null,
                        'altitude' => $pilot['altitude'] ?? null,
                    ], array_filter($raw['pilots'], 'is_array')),
                    'atis' => array_map(static fn (array $atis): array => [
                        'callsign' => $atis['callsign'] ?? '',
                        'text_atis' => $atis['text_atis'] ?? [],
                        'atis_code' => $atis['atis_code'] ?? null,
                    ], array_filter($raw['atis'], 'is_array')),
                ];
                $this->cache->store('vatsim', $data, $this->liveDataMaxAgeSeconds);
            }
            return $this->snapshot = $data;
        } catch (ApiFailure $error) {
            $this->snapshot = $error;
            throw $error;
        }
    }

    /** @return array<string, list<string>> Frequencies in MHz by callsign */
    public function audioFrequencies(array $callsigns): array
    {
        if (!$this->enabled || $callsigns === []) {
            return [];
        }
        $service = 'VATSIM audio clients';
        $body = $this->http->request($service, 'https://data.vatsim.net/v3/transceivers-data.json');
        $clients = jsonResponse($body, $service);
        if (!str_starts_with(ltrim($body), '[')) {
            throw new ApiFailure('VATSIM audio clients: missing transceiver list.', service: $service);
        }

        $wanted = array_fill_keys($callsigns, true);
        $frequencies = [];
        foreach ($clients as $client) {
            $callsign = $client['callsign'] ?? null;
            if (!is_string($callsign) || !isset($wanted[$callsign]) || !is_array($client['transceivers'] ?? null)) {
                continue;
            }
            foreach ($client['transceivers'] as $radio) {
                $hz = $radio['frequency'] ?? null;
                if (is_int($hz) && $hz > 0) {
                    $mhz = number_format($hz / 1_000_000, 3, '.', '');
                    $frequencies[$callsign][$mhz] = $mhz;
                }
            }
        }
        return array_map('array_values', $frequencies);
    }

    public function atis(string $icao, string $direction): ?string
    {
        return self::atisEntry($this->data()['atis'], $icao, $direction)['text'] ?? null;
    }

    public static function cachedDepartureAtis(Cache $cache, string $icao, int $now, int $maxAge): array
    {
        $snapshot = $cache->cached('vatsim');
        if (($snapshot['received_at'] ?? 0) <= $now - $maxAge
            || ($snapshot['updated_at'] ?? $snapshot['received_at'] ?? 0) <= $now - $maxAge) {
            return [];
        }
        $entry = self::atisEntry($snapshot['atis'] ?? [], $icao, 'dep');
        return $entry === null ? [] : departureAtisDetails($entry['text'], $entry['code']);
    }

    private static function atisEntry(array $entries, string $icao, string $direction): ?array
    {
        $specific = $icao . match ($direction) {
            'arr' => '_A_ATIS',
            'dep' => '_D_ATIS',
            default => throw new \InvalidArgumentException('ATIS direction must be arr or dep.'),
        };
        $combined = $icao . '_ATIS';
        $texts = [];
        foreach ($entries as $entry) {
            if (!in_array($entry['callsign'], [$specific, $combined], true)) {
                continue;
            }
            $lines = $entry['text_atis'];
            $text = is_array($lines) ? implode("\n", array_filter($lines, 'is_string')) : '';
            if (trim($text) !== '') {
                $texts[$entry['callsign']] = ['text' => $text, 'code' => $entry['atis_code'] ?? null];
            }
        }
        return $texts[$specific] ?? $texts[$combined] ?? null;
    }

    public static function weatherStation(?string $icao): bool
    {
        return $icao !== null && $icao !== 'ZZZZ' && preg_match('/^[A-Z]{4}$/D', $icao) === 1;
    }

    /** The fallback lifetime starts at the last successful retrieval. Failures never extend it. */
    public function briefingMetar(string $icao): array
    {
        if (!self::weatherStation($icao)) {
            throw new ApiFailure('METAR unavailable for this station.');
        }
        $key = 'wx:metar:' . $icao;
        $cached = $this->cache->cached($key);
        if ($cached && $cached['received'] > time() - self::METAR_REFRESH) {
            return $cached;
        }
        try {
            // Reserve the attempt atomically across web and cron, even if the request fails.
            if (!$this->cache->claim($key . ':retry', self::METAR_REFRESH)) {
                throw new ApiFailure('METAR refresh pending.', 200, 'METAR ' . $icao);
            }
            $report = ['text' => $this->fetchMetar($icao), 'received' => time()];
            $this->cache->store($key, $report, self::METAR_MAX_AGE);
            return $report;
        } catch (ApiFailure $error) {
            $remaining = ($cached['received'] ?? 0) + self::METAR_MAX_AGE - time();
            if ($remaining > 0) {
                return $cached + ['fallback' => true, 'remaining' => $remaining];
            }
            throw $error;
        }
    }

    public function metar(string $icao): string
    {
        return $this->briefingMetar($icao)['text'];
    }

    private function fetchMetar(string $icao): string
    {
        $service = $this->enabled ? 'VATSIM METAR' : 'Aviation Weather Center METAR';
        $body = $this->enabled
            ? $this->http->request($service, 'https://metar.vatsim.net/metar.php', ['id' => $icao])
            : $this->http->request($service, 'https://aviationweather.gov/api/data/metar', ['ids' => $icao, 'format' => 'raw']);
        $body = trim($body);
        if (preg_match('/\bNIL\b/', $body) || !preg_match('/^(?:METAR\s+|SPECI\s+)?' . $icao . '\s+\d{6}Z\b/', $body)) {
            throw new ApiFailure("{$service}: no usable report.", 200, $service . ' ' . $icao);
        }
        return $body;
    }
}

/** Compact weather groups from a METAR or a METAR-style ATIS. */
function compactWeather(string $text): string
{
    $groups = [];
    if (preg_match('~\b(M?\d{2})/(M?\d{2})\b~', $text, $match)) {
        $groups = ['T' . str_replace('M', '-', $match[1]), 'D' . str_replace('M', '-', $match[2])];
    }
    if (preg_match('~\b([QA]\d{4})\b~', $text, $match)) {
        $groups[] = $match[1];
    }
    return implode(' ', $groups);
}

function departureAtisDetails(string $text, mixed $code = null): array
{
    $text = strtoupper($text);
    if (!is_string($code) || !preg_match('/^[A-Z]$/D', $code)) {
        $alphabet = explode(' ', 'ALPHA BRAVO CHARLIE DELTA ECHO FOXTROT GOLF HOTEL INDIA JULIETT KILO LIMA MIKE NOVEMBER OSCAR PAPA QUEBEC ROMEO SIERRA TANGO UNIFORM VICTOR WHISKEY XRAY YANKEE ZULU');
        preg_match_all('/\b(?:INFO(?:RMATION)?|ATIS(?:\s+INFO(?:RMATION)?)?)\s*[:=-]?\s*([A-Z]+)\b/', $text, $matches);
        $letters = [];
        foreach ($matches[1] as $word) {
            $word = ['ALFA' => 'ALPHA', 'JULIET' => 'JULIETT'][$word] ?? $word;
            if (strlen($word) === 1 || in_array($word, $alphabet, true)) {
                $letters[$word[0]] = true;
            }
        }
        $code = count($letters) === 1 ? array_key_first($letters) : null;
    }
    $runways = atisRunways($text, 'dep');
    $normalized = preg_replace(['~\bQNH\s*[:=]?\s*(\d{4})\b~', '~\bALTIMETER\s*[:=]?\s*(\d{2})\.?(\d{2})\b~'],
        ['Q$1', 'A$1$2'], $text) ?? $text;
    preg_match_all('/\b[QA]\d{4}\b/', $normalized, $pressures);
    $pressure = array_values(array_unique($pressures[0]));
    // Only decode a METAR-style temperature/dewpoint pair directly followed by pressure, never a runway pair.
    $weather = count($pressure) === 1
        ? (preg_match('~\bM?\d{2}/M?\d{2}\s+[QA]\d{4}\b~', $normalized, $match) ? compactWeather($match[0]) : $pressure[0])
        : '';
    return array_filter(['runway' => $runways === 'BY ATC' ? null : $runways,
        'atis' => $code === null ? null : 'INFO ' . $code, 'atis_weather' => $weather]);
}

function atisTransitionLevel(string $atis): ?string
{
    $flightLevel = '(?:(?:FL|FLIGHT[ \t]+LEVEL)[ \t]*)?';
    preg_match_all('~\b(?:TRL|TL|TRANS(?:ITION)?[ \t]+(?:LEVEL|LVL))\b[\s:=.]*(?:IS[ \t]+)?'
        . $flightLevel . '(\d{2,3})\b(?![ \t]*(?:FT\b|FEET\b|(?:[/\-]|OR\b)[ \t]*' . $flightLevel . '\d))~i',
        $atis, $matches);
    $levels = array_unique(array_map('intval', $matches[1]));
    if (count($levels) !== 1 || $levels[0] === 0) {
        return null;
    }
    return sprintf('FL%03d', $levels[0]);
}

function atisRunways(string $atis, string $direction): string
{
    $spoken = ['ZERO' => '0', 'ONE' => '1', 'TWO' => '2', 'THREE' => '3', 'TREE' => '3', 'FOUR' => '4',
        'FOWER' => '4', 'FIVE' => '5', 'FIFE' => '5', 'SIX' => '6', 'SEVEN' => '7', 'EIGHT' => '8',
        'NINE' => '9', 'NINER' => '9'];
    $word = '(?:' . implode('|', array_keys($spoken)) . ')';
    $label = '(?:RWYS?|RUNWAYS?)';
    $runway = '(?:0[1-9]|[12][0-9]|3[0-6]|' . $word . '[ -]+' . $word
        . ')(?:[LRC]|[ \t]+(?:LEFT|RIGHT|CENTRE|CENTER))?\b';
    $separator = '(?:[ \t]*[,/&+][ \t]*|\s+(?:AND|OR)\s+|[ \t]+)';
    $list = '(?<runways>' . $runway . '(?:' . $separator . '(?:' . $label . '\s*)?' . $runway . ')*)';
    $inUse = 'IN\s+USE';
    $labeled = '(?:' . $label . '\s*[:.]?\s*(?:' . $inUse . '\s*[:.]?\s*)?)?';
    $arrival = '(?:LDG|LANDING|ARRS?|ARRIVALS?)';
    $departure = '(?:DEPG?|DEPARTURES?|TKOF|TAKE[ -]?OFF|T/O)';
    [$selected, $opposite] = match ($direction) {
        'arr' => [$arrival, $departure],
        'dep' => [$departure, $arrival],
        default => throw new \InvalidArgumentException('ATIS direction must be arr or dep.'),
    };
    $shared = "(?:{$selected}\\s+AND\\s+{$opposite}|{$opposite}\\s+AND\\s+{$selected})";
    $approach = '(?:APP|APPR|APCH|APPROACH(?:ES)?)';
    $text = strtoupper(strtr($atis, ['[' => ' ', ']' => ' ']));
    // Drop advisory lines and runway assignments exclusive to the opposite direction.
    $text = preg_replace('~^[ \t]*(?:NOTAMS?|CAUTION|ATTENTION|DO NOT|AFTER (?:LDG|LANDING)|WHEN AIRBORNE|AIRCRAFT WITH)\b[^\r\n]*~m', '', $text);
    $text = preg_replace("~(?J)\b{$shared}\b(*SKIP)(*F)|\b{$opposite}\b\s*[:,]?\s*(?:ON\s+)?{$labeled}{$list}(?:\s+{$inUse})?"
        . "|\b{$label}\s*{$list}\s+(?:{$inUse}\s+)?FOR\s+{$opposite}\b(?!\s+AND\s+{$selected}\b)~",
        ' ', $text, -1, $oppositeCount);

    $patterns = [
        "\b(?:{$shared}|{$selected})\b[\s,:]+(?:ON\s+)?{$labeled}{$list}"
            . "|\b{$label}\s*{$list}\s+(?:{$inUse}\s+)?FOR\s+(?:{$shared}|{$selected})\b",
    ];
    $approachPattern = "\b(?:{$approach}[\s,:]+(?:TO\s+|FOR\s+|ON\s+)?"
        . "|(?:EXP(?:ECT|T)?)[ \t]+(?:ILS|GLS|RNAV|RNP|LOC|VOR|NDB)(?:[ \t]+[A-Z])?\s+(?={$label})){$labeled}{$list}";
    if ($direction === 'arr') {
        $patterns[] = $approachPattern;
    } else {
        // An approach-only mention cannot establish a departure runway.
        $text = preg_replace("~{$approachPattern}~", ' ', $text, -1, $approachCount);
        $oppositeCount += $approachCount;
    }
    array_push($patterns,
        "\b{$label}\s*{$inUse}\s*[:.]?\s*{$list}|\b{$label}\s*{$list}\s+(?:{$inUse}|TRL|TRANSITION LEVEL)\b",
        "(?:^|[.;\r\n])[ \t]*{$label}\s*:?\s*{$list}",
    );
    $unusable = '~^\s*[.;,:]?\s*(?:CLOSED|CLSD|UNAVAILABLE|OUT OF (?:OPERATION|SERVICE)|NOT (?:AVAILABLE|IN USE)'
        . '|(?:PROC(?:EDURE)?\s+)?(?:IS\s+)?SUSPENDED|RENAMED|CONDITION|BRAKING)\b~';
    foreach ($patterns as $priority => $pattern) {
        $unqualified = $priority === array_key_last($patterns);
        if ($unqualified && $oppositeCount > 0) {
            break;
        }
        preg_match_all("~(?J){$pattern}~", $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $groups = [];
        foreach ($matches as $match) {
            [$value, $offset] = $match['runways'];
            if (preg_match($unusable, substr($text, $offset + strlen($value)))) {
                continue;
            }
            preg_match_all("~{$runway}~", $value, $numbers);
            $group = [];
            foreach ($numbers[0] as $number) {
                $number = str_replace([' ', "\t", '-'], '',
                    strtr($number, $spoken + ['LEFT' => 'L', 'RIGHT' => 'R', 'CENTRE' => 'C', 'CENTER' => 'C']));
                if (preg_match('/^(?:0[1-9]|[12][0-9]|3[0-6])[LRC]?$/D', $number)) {
                    $group[] = $number;
                }
            }
            if ($group !== []) {
                $groups[] = $group;
            }
        }
        if ($groups !== []) {
            $numbers = array_values(array_unique(array_merge(...$groups)));
            // Unqualified runway lines may refer to different operations.
            if ($unqualified
                && count(array_filter($groups, static fn (array $group): bool => array_diff($numbers, $group) !== [])) > 0) {
                return 'BY ATC';
            }
            return implode(', ', $numbers);
        }
    }
    return 'BY ATC';
}

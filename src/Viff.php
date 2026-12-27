<?php

declare(strict_types=1);

namespace VaAcars;

final class Viff
{
    private const FLIGHT_URL = 'https://api.viffsys.com/ifps/callsign';
    private string $pauseKey;

    public function __construct(private Http $http, private Cache $cache, private string $key)
    {
        $this->pauseKey = 'viff-read-pause:' . hash('sha256', $key);
    }

    public function available(): bool
    {
        return $this->cache->cached($this->pauseKey) === null;
    }

    public static function flightSession(array $pilot): ?string
    {
        $airport = icaoCode($pilot['departure'] ?? null);
        $logon = is_string($pilot['logon_time'] ?? null) ? strtotime($pilot['logon_time']) : false;
        if ($airport === null || !$logon) {
            return null;
        }
        return implode(':', [strtoupper((string) $pilot['callsign']), (int) ($pilot['cid'] ?? 0), $logon, $airport, icaoCode($pilot['arrival'] ?? null) ?? 'ZZZZ']);
    }

    public function departure(string $callsign, string $airport, array $pilot): array
    {
        if (!$this->available()) {
            return [];
        }
        try {
            $headers = ['Accept: application/json'];
            if ($this->key !== '') {
                $headers[] = 'x-api-key: ' . $this->key;
            }
            $body = $this->http->request('vIFF flight lookup', self::FLIGHT_URL, ['callsign' => $callsign], headers: $headers);
        } catch (ApiFailure $error) {
            if ($error->status === 404) {
                return [];
            }
            if (in_array($error->status, [401, 403, 429], true)) {
                $this->cache->store($this->pauseKey, ['paused' => true], $error->status === 429 ? 120 : 1800);
            }
            throw $error;
        }
        if (trim($body) === 'null') {
            return [];
        }
        $flight = jsonResponse($body, 'vIFF flight lookup');
        if (($flight['departure'] ?? null) !== $airport
            || (isset($flight['callsign']) && $flight['callsign'] !== $callsign)
            || (isset($flight['cid']) && (string) $flight['cid'] !== (string) $pilot['cid'])
            || (isset($flight['arrival']) && ($pilot['arrival'] ?? '') !== '' && $flight['arrival'] !== $pilot['arrival'])) {
            return [];
        }
        $cdm = is_array($flight['cdmData'] ?? null) ? $flight['cdmData'] : [];
        if (($flight['landed'] ?? false) === true || self::utcMinute($flight['atot'] ?? null) !== null) {
            return ['airborne' => 1];
        }
        $values = [];
        // CDM TOBT is the published value. A pilot request, EOBT or OBT is a separate time.
        foreach (['tobt' => $cdm, 'ctot' => array_key_exists('ctot', $flight) ? $flight : $cdm, 'tsat' => $cdm] as $type => $source) {
            if (!array_key_exists($type, $source)) {
                continue;
            }
            $value = $source[$type];
            if ($value === null || $value === '') {
                $values[$type] = null;
            } elseif (($minute = self::utcMinute($value)) !== null) {
                $values[$type] = $minute;
            }
        }
        if (is_bool($flight['isCdm'] ?? null)) {
            $values['is_cdm'] = $flight['isCdm'];
            if (!$values['is_cdm']) {
                $values['tsat'] = null;
            }
        }
        return $values + self::departureDetails($cdm);
    }

    private static function utcMinute(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^((?:[01][0-9]|2[0-3])[0-5][0-9])(?:[0-5][0-9])?$/D', $value, $match)
            ? $match[1] : null;
    }

    private static function departureDetails(array $cdm): array
    {
        if (!array_key_exists('depInfo', $cdm)) {
            return [];
        }
        $details = $cdm['depInfo'];
        if ($details === null || $details === '') {
            return ['runway' => null, 'sid' => null];
        }
        if (!is_string($details) || substr_count($details, '/') !== 1) {
            return [];
        }
        [$runway, $sid] = array_map('trim', explode('/', strtoupper($details)));
        $values = [];
        if ($runway === '' || preg_match('/^(?:0[1-9]|[12][0-9]|3[0-6])[LRC]?$/D', $runway)) {
            $values['runway'] = $runway === '' ? null : $runway;
        }
        if ($sid === '' || preg_match('/^[A-Z0-9]{2,12}$/D', $sid)) {
            $values['sid'] = $sid === '' ? null : $sid;
        }
        return $values;
    }
}

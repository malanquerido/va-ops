<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

final class Config
{
    public const DEFAULT_TAXI_OUT = 10;
    public const DEFAULT_TAXI_IN = 8;

    private function __construct(private array $values, private string $root, private bool $useEnvironment)
    {
    }

    public static function load(string $root, bool $useEnvironment = true): self
    {
        $file = $root . '/.env';
        $values = is_file($file) ? @parse_ini_file($file, false, INI_SCANNER_RAW) : [];
        if ($values === false) {
            throw new RuntimeException('Invalid .env file.');
        }
        return new self($values, $root, $useEnvironment);
    }

    public function get(string $key, string $default = ''): string
    {
        $value = $this->useEnvironment ? getenv($key) : false;
        $value = $value === false ? ($this->values[$key] ?? $default) : $value;
        if (!is_string($value) || preg_match('/[\r\n\x00]/', $value)) {
            throw new RuntimeException("Invalid configuration value for {$key}.");
        }
        return trim($value);
    }

    public function list(string $key, string $pattern, string $default = ''): array
    {
        $value = $this->get($key, $default);
        $items = $value === '' ? [] : array_unique(array_map(
            static fn (string $item): string => strtoupper(trim($item)),
            explode(',', $value)
        ));
        foreach ($items as $item) {
            if (!preg_match($pattern, $item)) {
                throw new RuntimeException("Invalid list entry in {$key}.");
            }
        }
        return array_values($items);
    }

    public function number(string $key, int $default, int $min, int $max): int
    {
        return self::parseNumber($key, $this->get($key, (string) $default), $min, $max);
    }

    private static function parseNumber(string $key, string $raw, int $min, int $max): int
    {
        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if ($value === false || $value < $min || $value > $max) {
            throw new RuntimeException("Invalid number for {$key}.");
        }
        return $value;
    }

    public function taxiOutMinutes(): int
    {
        $value = $this->get('TAXI_OUT_MIN');
        return $value === '' ? self::DEFAULT_TAXI_OUT : self::parseNumber('TAXI_OUT_MIN', $value, 0, 120);
    }

    public function taxiInMinutes(): int
    {
        // Only consult the legacy value when the new setting is absent.
        $value = $this->get('TAXI_IN_MIN', $this->get('ARRIVAL_ETA_BUFFER_MIN'));
        return $value === '' ? self::DEFAULT_TAXI_IN : self::parseNumber('TAXI_IN_MIN', $value, 0, 120);
    }

    public function databaseDirectory(): string
    {
        return $this->root . '/db';
    }

    public function sessionDirectory(): string
    {
        return $this->root . '/sessions';
    }

    public function liveDataMaxAgeSeconds(): int
    {
        return $this->number('LIVE_DATA_MAX_AGE_SECONDS', 300, 150, intdiv(PHP_INT_MAX - time(), 2));
    }

    public function manualMaintenance(): bool
    {
        return $this->get('MAINTENANCE') === '1';
    }

    /** @return array<string, bool> Enabled live flight feeds. */
    public function flightNetworks(): array
    {
        return [
            'vatsim' => $this->number('VATSIM_ENABLED', 1, 0, 1) === 1,
            'ivao' => $this->number('IVAO_ENABLED', 0, 0, 1) === 1,
            'sayintentions' => $this->number('SAYINTENTIONS_ENABLED', 0, 0, 1) === 1 && $this->get('SAYINTENTIONS_API_KEY') !== '',
        ];
    }

    /** @return array<int|string, string> SayIntentions account ID to opted-in pilot API key. */
    public function sayIntentionsRecipients(): array
    {
        $value = $this->get('SAYINTENTIONS_TELEX_PILOTS');
        if ($value === '') {
            return [];
        }
        $recipients = [];
        foreach (explode(',', $value) as $entry) {
            [$account, $key] = array_pad(array_map('trim', explode('=', $entry, 2)), 2, '');
            if (!preg_match('/^[1-9][0-9]{0,17}$/D', $account) || !preg_match('/^[\x21-\x7e]{1,256}$/D', $key)
                || isset($recipients[$account]) || in_array($key, $recipients, true)) {
                throw new RuntimeException('Invalid or duplicate account or key in SAYINTENTIONS_TELEX_PILOTS.');
            }
            $recipients[$account] = $key;
        }
        return $recipients;
    }

    /** @return array<string, string> Airline prefix to Hoppie station, longest prefixes first. */
    public function routes(): array
    {
        $prefixes = $this->list('CALLSIGN_PREFIXES', '/^[A-Z][A-Z0-9]{0,14}$/D');
        $routes = [];
        foreach ($this->list('CALLSIGN_STATION_ROUTES', '/^[A-Z][A-Z0-9]{0,14}\s*=\s*[A-Z0-9][A-Z0-9_-]{0,15}$/D') as $pair) {
            [$prefix, $station] = array_map('trim', explode('=', $pair, 2));
            if (isset($routes[$prefix]) || !in_array($prefix, $prefixes, true)) {
                throw new RuntimeException('CALLSIGN_STATION_ROUTES must override each configured airline prefix at most once.');
            }
            $routes[$prefix] = $station;
        }
        foreach ($prefixes as $prefix) {
            $routes[$prefix] ??= $prefix . 'OPS';
            if (!preg_match(Hoppie::STATION_PATTERN, $routes[$prefix])) {
                throw new RuntimeException('An airline prefix requires a shorter Hoppie station in CALLSIGN_STATION_ROUTES.');
            }
        }
        uksort($routes, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        return $routes;
    }

    public function opsReady(): bool
    {
        return $this->get('OPS_ENABLED') === '1' && $this->opsMissingSettings() === [] && $this->routes() !== [];
    }

    /** Resolve a callsign using the ordered prefixes from routes(). */
    public static function stationForCallsign(string $callsign, array $routes): ?string
    {
        if (!preg_match(Hoppie::STATION_PATTERN, $callsign) || in_array($callsign, $routes, true)) {
            return null;
        }
        foreach ($routes as $prefix => $station) {
            if (str_starts_with($callsign, (string) $prefix)) {
                return $station;
            }
        }
        return null;
    }

    public function opsMissingSettings(): array
    {
        $missing = [];
        foreach (['VAMSYS_PILOT_CLIENT_ID', 'VAMSYS_PILOT_SCOPE', 'VAMSYS_CLIENT_ID', 'VAMSYS_CLIENT_SECRET',
            'OPS_REDIRECT_URI', 'CALLSIGN_PREFIXES'] as $key) {
            if ($this->get($key) === '') {
                $missing[] = $key;
            }
        }
        if ($this->get('OPS_ADMINS') === '' && $this->get('OPS_DISPATCHERS') === '') {
            $missing[] = 'OPS_ADMINS or OPS_DISPATCHERS';
        }
        return $missing;
    }

    public function opsBranding(): array
    {
        return [
            'logo' => $this->opsImage('OPS_LOGO_URL'),
            'icon' => $this->opsImage('OPS_ICON_URL'),
        ];
    }

    public function opsName(): string
    {
        $name = $this->get('OPS_NAME');
        return $name === '' ? 'ACARS & OPS' : $name;
    }

    /** @return array<string, string> Footer labels and URLs. */
    public function opsLegalLinks(): array
    {
        $links = [];
        foreach (['Terms' => 'OPS_TERMS_URL', 'Privacy' => 'OPS_PRIVACY_URL', 'Imprint' => 'OPS_IMPRINT_URL'] as $label => $key) {
            $url = $this->get($key, '#');
            if ($url === '#' || (filter_var($url, FILTER_VALIDATE_URL) !== false
                && in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['https', 'http'], true)
                && parse_url($url, PHP_URL_USER) === null)) {
                $links[$label] = $url;
            }
        }
        return $links;
    }

    private function opsImage(string $key): ?array
    {
        $url = $this->get($key);
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || isset($parts['user'])
            || !preg_match('/^[a-zA-Z0-9.-]+$/D', $parts['host'] ?? '')) {
            return null;
        }
        $origin = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return ['url' => $url, 'origin' => $origin];
    }
}

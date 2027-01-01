<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

final class Config
{
    private const OPS_PILOT_SCOPES = ['identity:basic', 'pilot:read'];
    private const BOOKING_PILOT_SCOPES = [...self::OPS_PILOT_SCOPES, 'flights:read', 'flights:write'];
    private const NEXT_PILOT_SCOPES = [...self::BOOKING_PILOT_SCOPES, 'identity:networks'];
    public const DEFAULT_LIVE_DATA_MAX_AGE_SECONDS = 300;
    public const DATA_DIRECTORY = 'data';
    public const VAMSYS_CONNECTION_PATH = '/vamsys';
    public const OPS_PILOT_PATTERN = '/^(?:[1-9][0-9]{0,19}|[A-Z][A-Z0-9_-]*)$/D';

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

    public function validate(): void
    {
        $this->manualMaintenance();
        $this->enabled('OPS_ENABLED');
        $this->routes();
        $this->liveDataMaxAgeSeconds();
        $this->opsName();
        $this->opsBranding();
        $this->opsLegalLinks();
        $this->list('OPS_ADMINS', self::OPS_PILOT_PATTERN);
        $this->list('OPS_DISPATCHERS', self::OPS_PILOT_PATTERN);
        $this->enabled('OPS_PUBLIC_FLIGHTS');
        $this->enabled('OPS_PUBLIC_EVENTS');
        $this->flightNetworks();
        $this->sayIntentionsRecipients();
        $this->operationsScope();
        $this->opsRedirectUri();
        $this->pilotScope();
        $this->arrivalMinAltitudeFt();
        $this->arrivalMaxDistanceNm();
        $this->taxiOutMinutes();
        $this->taxiInMinutes();
        $this->minimumTransferMinutes();
        foreach (['VAMSYS_CLIENT_ID', 'VAMSYS_CLIENT_SECRET', 'VAMSYS_PILOT_CLIENT_ID',
            'HOPPIE_LOGON_VATSIM', 'HOPPIE_LOGON_IVAO', 'VIFF_API_KEY',
            'SAYINTENTIONS_API_KEY', 'SAYINTENTIONS_DEVELOPER_KEY'] as $credential) {
            $this->get($credential);
        }
    }

    public function get(string $key, bool $required = false): string
    {
        $value = $this->useEnvironment ? getenv($key) : false;
        if ($value === false) {
            $value = $this->values[$key] ?? null;
        }
        if ($value === null) {
            if ($required) {
                throw new RuntimeException("Missing configuration value for {$key}.");
            }
            return '';
        }
        if (!is_string($value) || preg_match('/[\r\n\x00]/', $value)) {
            throw new RuntimeException("Invalid configuration value for {$key}.");
        }
        $value = trim($value);
        if ($required && $value === '') {
            throw new RuntimeException("Set {$key} to a non-empty value.");
        }
        return $value;
    }

    public function list(string $key, string $pattern, bool $required = false): array
    {
        $value = $this->get($key, $required);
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

    private function number(string $key, int $min, int $max): int
    {
        $value = filter_var($this->get($key, required: true), FILTER_VALIDATE_INT);
        if ($value === false || $value < $min || $value > $max) {
            throw new RuntimeException("Invalid number for {$key}. Set a whole number from {$min} to {$max}.");
        }
        return $value;
    }

    public function enabled(string $key): bool
    {
        return $this->number($key, 0, 1) === 1;
    }

    public function taxiOutMinutes(): int
    {
        return $this->number('TAXI_OUT_MIN', 0, 30);
    }

    public function taxiInMinutes(): int
    {
        return $this->number('TAXI_IN_MIN', 0, 30);
    }

    public function dataDirectory(): string
    {
        return $this->root . '/' . self::DATA_DIRECTORY;
    }

    public function sessionDirectory(): string
    {
        return $this->root . '/sessions';
    }

    public function liveDataMaxAgeSeconds(): int
    {
        return $this->number('LIVE_DATA_MAX_AGE_SECONDS', 150, intdiv(PHP_INT_MAX - time(), 2));
    }

    public function arrivalMinAltitudeFt(): int
    {
        return $this->number('ARRIVAL_MIN_ALTITUDE_FT', 0, 60000);
    }

    public function arrivalMaxDistanceNm(): int
    {
        return $this->number('ARRIVAL_MAX_DISTANCE_NM', 1, 2000);
    }

    public function minimumTransferMinutes(): int
    {
        return $this->number('CONX_MIN_TRANSFER_MIN', 1, 180);
    }

    public function manualMaintenance(): bool
    {
        return $this->enabled('MAINTENANCE');
    }

    /** @return array<string, bool> Enabled live flight feeds. */
    public function flightNetworks(): array
    {
        return [
            'vatsim' => $this->enabled('VATSIM_ENABLED'),
            'ivao' => $this->enabled('IVAO_ENABLED'),
            'sayintentions' => $this->enabled('SAYINTENTIONS_ENABLED') && $this->get('SAYINTENTIONS_API_KEY') !== '',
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
        $prefixes = $this->list('CALLSIGN_PREFIXES', '/^[A-Z][A-Z0-9]{0,14}$/D', required: true);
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
            if (!preg_match(Hoppie::GROUND_STATION_PATTERN, $routes[$prefix])) {
                throw new RuntimeException("Hoppie ground station for {$prefix} must have 3 to 6 characters. Set a valid CALLSIGN_STATION_ROUTES override.");
            }
        }
        uksort($routes, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        return $routes;
    }

    public function opsReady(): bool
    {
        return $this->enabled('OPS_ENABLED') && $this->opsMissingSettings() === [] && $this->routes() !== [];
    }

    public function opsOrigin(): string
    {
        $parts = parse_url($this->opsRedirectUri());
        return 'https://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public function vamsysConnectionUrl(): string
    {
        return $this->opsOrigin() . self::VAMSYS_CONNECTION_PATH;
    }

    public function opsRedirectUri(): string
    {
        $url = $this->get('OPS_REDIRECT_URI');
        if ($url !== '') {
            $parts = parse_url($url);
            if (filter_var($url, FILTER_VALIDATE_URL) === false
                || ($parts['scheme'] ?? null) !== 'https' || !isset($parts['host'])
                || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
                throw new RuntimeException('Invalid OPS_REDIRECT_URI. Use the exact HTTPS callback registered in Orwell.');
            }
        }
        return $url;
    }

    public static function hasNextPilotScopes(string $scope): bool
    {
        return self::missingScopes($scope, self::NEXT_PILOT_SCOPES) === [];
    }

    public static function hasBookingPilotScopes(string $scope): bool
    {
        return self::missingScopes($scope, self::BOOKING_PILOT_SCOPES) === [];
    }

    private static function missingScopes(string $scope, array $required): array
    {
        return array_diff($required, preg_split('/[ \t]+/', trim($scope)) ?: []);
    }

    public function pilotScope(): string
    {
        return $this->scope('VAMSYS_PILOT_SCOPE');
    }

    public static function nextPilotScope(): string
    {
        return implode(' ', self::NEXT_PILOT_SCOPES);
    }

    public function vamsysConnectionReady(): bool
    {
        return $this->vamsysConnectionBlocker() === null;
    }

    private function vamsysConnectionBlocker(): ?string
    {
        if (!$this->enabled('OPS_ENABLED')) {
            return 'Set OPS_ENABLED=1 in .env.';
        }
        $missing = $this->opsMissingSettings();
        if ($missing !== [] || $this->routes() === []) {
            return 'Set ' . implode(', ', $missing ?: ['CALLSIGN_PREFIXES']) . ' in .env.';
        }
        if (!extension_loaded('sodium')) {
            return 'Enable the PHP Sodium extension for the vAMSYS connection.';
        }
        return null;
    }

    public function operationsScope(): string
    {
        return $this->scope('VAMSYS_SCOPE');
    }

    private function scope(string $key): string
    {
        $scope = $this->get($key, required: true);
        if (!preg_match('/^[\x21\x23-\x5b\x5d-\x7e]+(?:[ \t]+[\x21\x23-\x5b\x5d-\x7e]+)*$/D', $scope)) {
            throw new RuntimeException("Invalid OAuth scope list for {$key}.");
        }
        return $scope;
    }

    public function operationsReadScope(): bool
    {
        return array_intersect(['ops:read', '*'], preg_split('/[ \t]+/', $this->operationsScope()) ?: []) !== [];
    }

    public function pirepReviewEnabled(): bool
    {
        $scope = $this->operationsScope();
        return in_array('*', preg_split('/[ \t]+/', $scope) ?: [], true)
            || self::missingScopes($scope, ['ops:flights:write', 'ops:moderation:write']) === [];
    }

    /** @return list<string> Configured Hoppie subnetworks. */
    public function hoppieNetworks(): array
    {
        return array_keys(array_filter(Hoppie::LOGON_SETTINGS, fn (string $setting): bool => $this->get($setting) !== ''));
    }

    public function nextLegCommandBlocker(): ?string
    {
        $blocker = $this->vamsysConnectionBlocker();
        if ($blocker !== null) {
            return $blocker;
        }
        if (!self::hasNextPilotScopes($this->pilotScope())) {
            return 'Include flights:read, flights:write and identity:networks in VAMSYS_PILOT_SCOPE and allow them on the Pilot OAuth client in Orwell.';
        }
        $feeds = $this->flightNetworks();
        $hoppie = $this->hoppieNetworks();
        if (($feeds['vatsim'] && in_array(Hoppie::VATSIM, $hoppie, true))
            || ($feeds['ivao'] && in_array(Hoppie::IVAO, $hoppie, true))) {
            return null;
        }
        return 'Enable VATSIM_ENABLED=1 and set HOPPIE_LOGON_VATSIM, or enable IVAO_ENABLED=1 and set HOPPIE_LOGON_IVAO in .env.';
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
        foreach (['VAMSYS_PILOT_CLIENT_ID', 'VAMSYS_CLIENT_ID', 'VAMSYS_CLIENT_SECRET'] as $key) {
            if ($this->get($key) === '') {
                $missing[] = $key;
            }
        }
        if ($this->opsRedirectUri() === '') {
            $missing[] = 'OPS_REDIRECT_URI';
        }
        if (!$this->operationsReadScope()) {
            $missing[] = 'VAMSYS_SCOPE (ops:read)';
        }
        $missingScopes = self::missingScopes($this->pilotScope(), self::OPS_PILOT_SCOPES);
        if ($missingScopes !== []) {
            $missing[] = 'VAMSYS_PILOT_SCOPE (' . implode(' ', $missingScopes) . ')';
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
        return $this->get('OPS_NAME', required: true);
    }

    /** @return array<string, string> Footer labels and URLs. */
    public function opsLegalLinks(): array
    {
        $links = [];
        foreach (['Terms' => 'OPS_TERMS_URL', 'Privacy' => 'OPS_PRIVACY_URL', 'Imprint' => 'OPS_IMPRINT_URL'] as $label => $key) {
            $url = $this->get($key);
            if ($url === '') {
                continue;
            }
            if ($url === '#' || (filter_var($url, FILTER_VALIDATE_URL) !== false
                && in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['https', 'http'], true)
                && parse_url($url, PHP_URL_USER) === null)) {
                $links[$label] = $url;
            } else {
                throw new RuntimeException("Invalid URL for {$key}. Use an HTTP or HTTPS URL, # or an empty value.");
            }
        }
        return $links;
    }

    private function opsImage(string $key): ?array
    {
        $url = $this->get($key);
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (filter_var($url, FILTER_VALIDATE_URL) === false || ($parts['scheme'] ?? null) !== 'https' || isset($parts['user'])
            || !preg_match('/^[a-zA-Z0-9.-]+$/D', $parts['host'] ?? '')) {
            throw new RuntimeException("Invalid image URL for {$key}. Use a direct HTTPS URL or an empty value.");
        }
        $origin = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return ['url' => $url, 'origin' => $origin];
    }
}

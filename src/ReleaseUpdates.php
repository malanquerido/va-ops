<?php

declare(strict_types=1);

namespace VaAcars;

final class ReleaseUpdates
{
    private const REPOSITORY = 'malanquerido/va-ops';
    private const CACHE_KEY = 'ops-latest-release';
    private const CHECK_INTERVAL = 6 * 3600;
    private const RETRY_INTERVAL = 3600;
    private const CACHE_LIFETIME = 48 * 3600;
    private const SNOOZE_SECONDS = 24 * 3600;

    public function __construct(private Cache $cache)
    {
    }

    public function refresh(Http $http): void
    {
        $lease = self::CACHE_KEY . ':refresh';
        if (!$this->cache->claim($lease, self::RETRY_INTERVAL)) {
            return;
        }
        try {
            $release = jsonResponse($http->request('GitHub releases',
                'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest',
                headers: ['Accept: application/vnd.github+json']), 'GitHub releases');
        } catch (ApiFailure) {
            // Release discovery is optional. Keep the last result and retry on the next interval.
            return;
        }

        $tag = $release['tag_name'] ?? '';
        if (($release['draft'] ?? true) || ($release['prerelease'] ?? true) || self::version($tag) === null) {
            return;
        }
        $this->cache->store(self::CACHE_KEY, ['tag' => $tag], self::CACHE_LIFETIME);
        $this->cache->store($lease, [], self::CHECK_INTERVAL);
    }

    public function available(string $installed, string $actor): ?string
    {
        $tag = $this->cache->cached(self::CACHE_KEY)['tag'] ?? '';
        $current = self::version($installed, allowAlpha: true);
        $latest = self::version($tag);
        if ($current === null || $latest === null || !version_compare($latest, $current, '>')) {
            return null;
        }
        return $this->cache->has($this->snoozeKey($actor, $tag)) ? null : $tag;
    }

    public function snooze(string $installed, string $actor, string $tag): void
    {
        if ($tag === $this->available($installed, $actor)) {
            $this->cache->store($this->snoozeKey($actor, $tag), [], self::SNOOZE_SECONDS);
        }
    }

    public static function url(string $tag): string
    {
        return 'https://github.com/' . self::REPOSITORY . '/releases/tag/' . rawurlencode($tag);
    }

    private function snoozeKey(string $actor, string $tag): string
    {
        return 'ops-release-snooze:' . hash('sha256', $actor) . ':' . $tag;
    }

    private static function version(mixed $tag, bool $allowAlpha = false): ?string
    {
        // Numbered hotfixes sort after their base release. Installed alpha builds sort before it.
        $number = '(?:0|[1-9][0-9]*)';
        $suffix = $allowAlpha ? '(?:-[1-9][0-9]*|a)?' : '(?:-[1-9][0-9]*)?';
        return is_string($tag) && preg_match("/^v{$number}\.{$number}\.{$number}{$suffix}$/D", $tag)
            ? str_replace('-', '.', substr($tag, 1)) : null;
    }
}

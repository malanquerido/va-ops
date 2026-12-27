<?php

declare(strict_types=1);

namespace VaAcars;

/** One budget across all stations and Hoppie networks, including worker restarts. */
final class TelexLimits
{
    public function __construct(private Cache $cache)
    {
    }

    /** Filter a whole poll in one transaction, before recording messages or running commands. */
    public function incoming(array $messages, int $now): array
    {
        if (!$messages) {
            return [];
        }
        $accepted = [];
        $this->cache->update('telex-in:' . intdiv($now, 60), static function (array $counts) use ($messages, &$accepted) {
            foreach ($messages as $message) {
                if (($counts['total'] ?? 0) >= 200) {
                    break;
                }
                $sender = $message['from'];
                $used = $counts['senders'][$sender] ?? 0;
                if ($used < 20) {
                    $accepted[] = $message;
                    $counts['senders'][$sender] = $used + 1;
                    $counts['total'] = ($counts['total'] ?? 0) + 1;
                }
            }
            return $counts;
        }, static fn () => 120);
        return $accepted;
    }

    /** Reserve all pages together so a limit cannot truncate a multipart answer. */
    public function reserve(string $sender, int $parts, int $now): bool
    {
        $allowed = false;
        $this->cache->update('telex-out:' . intdiv($now, 60), static function (array $counts) use ($sender, $parts, &$allowed) {
            $used = ($counts['senders'][$sender] ?? 0) + $parts;
            $total = ($counts['total'] ?? 0) + $parts;
            if ($parts > 0 && $used <= 16 && $total <= 160) {
                $counts['senders'][$sender] = $used;
                $counts['total'] = $total;
                $allowed = true;
            }
            return $counts;
        }, static fn () => 120);
        return $allowed;
    }
}

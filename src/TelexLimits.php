<?php

declare(strict_types=1);

namespace VaAcars;

/** One budget across all stations and Hoppie networks, including worker restarts. */
final class TelexLimits
{
    // Window in seconds => [per callsign, overall].
    private const WINDOWS = [60 => [15, 200], 600 => [40, 800], 3600 => [100, 3000]];
    private const REPLY_SENDER = 16;
    private const REPLY_TOTAL = 160;

    private int $dropped = 0;
    private int $duplicates = 0;
    private int $skipped = 0;

    public function __construct(private Cache $cache)
    {
    }

    /** One transaction per poll. Keep counts by polling time, never individual message bodies. */
    public function incoming(array $messages, int $now): array
    {
        if (!$messages) {
            return [];
        }
        $accepted = [];
        $this->cache->update('telex-incoming', static function (array $history) use ($messages, $now, &$accepted) {
            $totals = $senders = [];
            foreach ($history as $stamp => $batch) {
                if ($stamp <= $now - 3600) {
                    unset($history[$stamp]);
                    continue;
                }
                foreach (self::WINDOWS as $seconds => $_) {
                    if ($stamp <= $now - $seconds) {
                        continue;
                    }
                    foreach ($batch as $sender => $count) {
                        $totals[$seconds] = ($totals[$seconds] ?? 0) + $count;
                        $senders[$seconds][$sender] = ($senders[$seconds][$sender] ?? 0) + $count;
                    }
                }
            }
            foreach ($messages as $message) {
                $sender = $message['from'];
                foreach (self::WINDOWS as $seconds => [$perSender, $overall]) {
                    if (($totals[$seconds] ?? 0) >= $overall) {
                        break 2;
                    }
                    if (($senders[$seconds][$sender] ?? 0) >= $perSender) {
                        continue 2;
                    }
                }
                $accepted[] = $message;
                foreach (self::WINDOWS as $seconds => $_) {
                    $totals[$seconds] = ($totals[$seconds] ?? 0) + 1;
                    $senders[$seconds][$sender] = ($senders[$seconds][$sender] ?? 0) + 1;
                }
                $history[$now][$sender] = ($history[$now][$sender] ?? 0) + 1;
            }
            return $history;
        }, static fn () => 3600);
        $this->dropped += count($messages) - count($accepted);
        return $accepted;
    }

    /** Every enabled command gets a cooldown, including future commands. */
    public function claimCommand(string $sender, string $command, string $argument = ''): bool
    {
        $command = match ($command) {
            'START', 'LOGIN' => 'LOGON',
            default => $command,
        };
        $seconds = match ($command) {
            'LOGON', 'METAR', 'DLY', 'STAND', 'TEST' => 60,
            default => 120,
        };
        $scope = match ($command) {
            'METAR' => $argument,
            'DLY' => hash('sha256', preg_replace('/[ \t]+/', ' ', $argument)),
            default => '',
        };
        if ($this->cache->claim("telex-command:$sender:$command:$scope", $seconds)) {
            return true;
        }
        ++$this->duplicates;
        return false;
    }

    /** Avoid provider requests when even a single reply packet cannot be sent. */
    public function canReply(string $sender, int $now): bool
    {
        $counts = $this->cache->cached('telex-out:' . intdiv($now, 60));
        if (($counts['total'] ?? 0) < self::REPLY_TOTAL && ($counts['senders'][$sender] ?? 0) < self::REPLY_SENDER) {
            return true;
        }
        ++$this->skipped;
        return false;
    }

    public function summary(): ?string
    {
        if (!$this->dropped && !$this->duplicates && !$this->skipped) {
            return null;
        }
        return "Hoppie limits: $this->dropped incoming dropped, $this->duplicates repeated commands suppressed, $this->skipped replies limited.";
    }

    /** Reserve all pages together so a limit cannot truncate a multipart answer. */
    public function reserve(string $sender, int $parts, int $now): bool
    {
        $allowed = false;
        $this->cache->update('telex-out:' . intdiv($now, 60), static function (array $counts) use ($sender, $parts, &$allowed) {
            $used = ($counts['senders'][$sender] ?? 0) + $parts;
            $total = ($counts['total'] ?? 0) + $parts;
            if ($parts > 0 && $used <= self::REPLY_SENDER && $total <= self::REPLY_TOTAL) {
                $counts['senders'][$sender] = $used;
                $counts['total'] = $total;
                $allowed = true;
            }
            return $counts;
        }, static fn () => 120);
        if (!$allowed && $parts > 0) {
            ++$this->skipped;
        }
        return $allowed;
    }
}

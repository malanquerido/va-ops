<?php

declare(strict_types=1);

namespace VaAcars;

use JsonException;
use RuntimeException;

final class PublicEvents
{
    private const REFRESH_SECONDS = 900;
    private const STALE_SECONDS = 3600;
    private const FILE = '/events.json';
    private const PERSONAL_ROSTER_TYPE = 'PersonalRoster';

    public function __construct(private string $directory, private string $clientId)
    {
    }

    public function refresh(Vamsys $vamsys, ?int $now = null): void
    {
        $now ??= time();
        $snapshot = $this->read();
        if (($snapshot['attempted_at'] ?? 0) > $now - self::REFRESH_SECONDS) {
            return;
        }
        $snapshot['attempted_at'] = $now;
        $snapshot['client'] = $this->clientId;
        try {
            $events = [];
            foreach ($vamsys->activities() as $activity) {
                if (($activity['type'] ?? null) === self::PERSONAL_ROSTER_TYPE) {
                    continue;
                }
                $id = $activity['id'] ?? null;
                $title = $activity['name'] ?? null;
                if (!is_int($id) || $id < 1 || !is_string($title) || trim($title) === '') {
                    throw new ApiFailure('vAMSYS activities: invalid activity summary.', service: 'vAMSYS activities');
                }
                $events[$id] = [
                    'title' => trim($title),
                    'type' => is_string($activity['type'] ?? null) ? $activity['type'] : '',
                    'start' => FlightPhase::timestamp($activity['start'] ?? null),
                    'end' => FlightPhase::timestamp($activity['end'] ?? null),
                    'url' => 'https://vamsys.io/phoenix/events/' . $id,
                ];
            }
            $snapshot['updated_at'] = $now;
            $snapshot['events'] = array_values($events);
        } finally {
            $this->write($snapshot);
        }
    }

    public function response(bool $available, ?int $now = null): array
    {
        $now ??= time();
        $snapshot = $available ? $this->read() : [];
        $updated = $snapshot['updated_at'] ?? null;
        $activities = $snapshot['events'] ?? [];
        usort($activities, static fn (array $left, array $right): int =>
            (($left['end'] ?? PHP_INT_MAX) <=> ($right['end'] ?? PHP_INT_MAX))
            ?: (($left['start'] ?? PHP_INT_MAX) <=> ($right['start'] ?? PHP_INT_MAX)));
        $events = [];
        foreach ($activities as $event) {
            if (($event['type'] ?? null) === self::PERSONAL_ROSTER_TYPE || ($event['end'] !== null && $event['end'] < $now)) {
                continue;
            }
            $events[] = [
                'title' => $event['title'],
                'type' => $event['type'],
                'start' => self::utc($event['start']),
                'end' => self::utc($event['end']),
                'url' => $event['url'],
            ];
        }
        return [
            'status' => match (true) {
                $updated === null => 'unavailable',
                $updated <= $now - self::STALE_SECONDS => 'stale',
                default => 'live',
            },
            'updated_at' => self::utc($updated),
            'events' => $events,
        ];
    }

    private static function utc(?int $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    private function read(): array
    {
        $file = $this->directory . self::FILE;
        if (!is_file($file) || ($json = @file_get_contents($file)) === false) {
            return [];
        }
        try {
            $snapshot = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }
        return ($snapshot['client'] ?? null) === $this->clientId ? $snapshot : [];
    }

    private function write(array $snapshot): void
    {
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $temporary = tempnam($this->directory, 'events-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create the public events snapshot.');
        }
        try {
            if (file_put_contents($temporary, $json) !== strlen($json)
                || !rename($temporary, $this->directory . self::FILE)) {
                throw new RuntimeException('Could not save the public events snapshot.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}

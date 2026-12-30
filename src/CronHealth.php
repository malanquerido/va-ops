<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class CronHealth implements Http
{
    private array $outcomes = [];
    private array $messageErrors = [];

    public function __construct(private Http $http, private WorkerState $state)
    {
    }

    public function request(
        string $service,
        string $url,
        array $query = [],
        ?array $form = null,
        array $headers = [],
        ?array $json = null,
    ): string {
        $check = match ($service) {
            'Hoppie poll', 'Hoppie ping', 'Hoppie telex', 'Hoppie IVAO poll', 'Hoppie IVAO ping', 'Hoppie IVAO telex' =>
                $service . ' ' . ($form['from'] ?? ''),
            'VATSIM METAR' => $service . ' ' . ($query['id'] ?? ''),
            'Aviation Weather Center METAR' => $service . ' ' . ($query['ids'] ?? ''),
            default => $service,
        };
        $hoppie = str_starts_with($service, 'Hoppie ');
        if ($hoppie && str_ends_with($service, ' telex') && strlen($form['packet'] ?? '') > Hoppie::TELEX_MAX_LENGTH) {
            $this->messageErrors[] = sprintf('ERROR [%s] TELEX to %s exceeds %d characters (%d). Submitting to Hoppie.',
                $check, $form['to'] ?? '', Hoppie::TELEX_MAX_LENGTH, strlen($form['packet']));
        }
        try {
            $body = $this->http->request($service, $url, $query, $form, $headers, $json);
            $this->success($check);
            if ($hoppie) {
                $this->success(HoppieThrottle::SERVICE);
            }
            return $body;
        } catch (ApiFailure $error) {
            if (in_array($service, ['vIFF flight lookup', 'vAMSYS NEXT OFP'], true) && $error->status === 404) {
                $this->success($check);
            }
            if ($hoppie && $error->status === 429) {
                $this->report($error->getMessage(), service: HoppieThrottle::SERVICE);
            }
            throw new ApiFailure($error->getMessage(), $error->status, $check, $error->retryAfter, $error->providerCode);
        }
    }

    public function success(string $service): void
    {
        $this->outcomes[$service] ??= null;
    }

    public function report(string $message, ?ApiFailure $error = null, ?string $service = null): void
    {
        $key = $service ?? $error->service ?? 'Cron worker';
        if ($error?->providerCode !== null) {
            $message .= ' Provider code: ' . $error->providerCode . '.';
        }
        $this->outcomes[$key] ??= trim(preg_replace('/[\r\n\x00]+/', ' ', $message));
    }

    public function notify(Closure $write, int $now): int
    {
        $failureNotice = $this->messageErrors !== [];
        foreach ($this->messageErrors as $message) {
            $write($message);
        }
        $this->messageErrors = [];
        foreach ($this->outcomes as $service => $error) {
            $notice = $this->state->recordCronOutcome($service, $error !== null, $now);
            if ($notice === null) {
                continue;
            }
            $since = gmdate('c', $notice['started_at']);
            if ($error !== null) {
                $write($notice['event'] === 'reminder'
                    ? "OUTAGE ONGOING [{$service}] Unavailable since {$since}. {$error}"
                    : "OUTAGE [{$service}] {$error}");
                $failureNotice = true;
            } else {
                $write("RECOVERED [{$service}] Unavailable since {$since}.");
            }
        }
        $this->outcomes = [];
        return $failureNotice ? 1 : 0;
    }
}

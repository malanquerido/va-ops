<?php

declare(strict_types=1);

namespace VaAcars;

final class OpsDispatch
{
    public function __construct(private OpsLog $log, private array $hoppie, private ?SayIntentions $say = null)
    {
    }

    public function deliver(array $submission): array
    {
        $outcomes = [];
        foreach ($submission['messages'] as $message) {
            $isHoppie = isset(Hoppie::LABELS[$message['network']]);
            $network = Hoppie::LABELS[$message['network']] ?? 'SayIntentions';
            $status = $message['status'];
            $error = $message['error'];
            if ($submission['created']) {
                [$status, $error] = $isHoppie ? $this->sendHoppie($message) : $this->sendSayIntentions($message);
                $this->log->setStatus($message['id'], $status, $error);
            }
            $outcomes[] = [
                'status' => $status,
                'message' => match ($status) {
                    'sent' => "TELEX to {$message['aircraft']} accepted by {$network}.",
                    'rejected' => $isHoppie && $error !== null ? explode("\n", $error, 2)[0]
                        : "Could not send TELEX to {$message['aircraft']} via {$network}.",
                    default => "Delivery to {$message['aircraft']} unconfirmed on {$network}.",
                },
            ];
        }
        $statuses = array_unique(array_column($outcomes, 'status'));
        return [
            'success' => $statuses === ['sent'],
            'message' => $outcomes === [] ? 'Reload OPS before sending this TELEX.' : implode(' ', array_column($outcomes, 'message')),
            // Partial and uncertain deliveries cannot be retried under a fresh token from the same action.
            'submission' => in_array($statuses, [['sent'], ['rejected']], true) ? bin2hex(random_bytes(16)) : null,
        ];
    }

    private function sendHoppie(array $message): array
    {
        $hoppie = $this->hoppie[$message['network']] ?? null;
        if ($hoppie === null) {
            return ['rejected', 'Set the Hoppie logon for this TELEX route in .env.'];
        }
        try {
            if ($hoppie->send($message['station'], $message['aircraft'], $message['body'])) {
                return ['sent', null];
            }
            return ['rejected', $hoppie->rejection()];
        } catch (ApiFailure $error) {
            return ['unknown', $error->getMessage()];
        }
    }

    private function sendSayIntentions(array $message): array
    {
        try {
            if ($this->say === null || !$this->say->matchesSession((int) $message['flight_id'])) {
                return ['rejected', 'Dispatch access no longer matches this flight.'];
            }
        } catch (ApiFailure $error) {
            return ['rejected', $error->getMessage()];
        }
        try {
            $this->say->send($message['station'], $message['body']);
            return ['sent', null];
        } catch (ApiFailure $error) {
            $rejected = in_array($error->status, [400, 401, 403, 404, 422, 429], true);
            return [$rejected ? 'rejected' : 'unknown', $error->getMessage()];
        }
    }
}

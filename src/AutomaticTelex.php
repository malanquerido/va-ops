<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

function matchedTelexBlock(
    Hoppie $hoppie,
    array $routes,
    string $station,
    string $recipient,
    string $booked,
    bool $ready,
    Closure $report,
): ?string {
    if (!$ready) {
        return "Waiting to confirm the flight's live callsign.";
    }
    $bookedStation = Config::stationForCallsign($booked, $routes);
    if ($bookedStation === null) {
        return 'The booked callsign has no Hoppie station.';
    }
    try {
        // The resolver already chose one address. Recheck that exact station and recipient before sending.
        return $hoppie->unavailableReason($station, $recipient);
    } catch (ApiFailure $error) {
        $report($error->getMessage(), $error);
        return 'Waiting for Hoppie to confirm the recipient.';
    }
}

/** Recheck reachability. DEPINFO eligibility is checked by the departure worker. */
function retryAutomaticTelex(
    OpsLog $log,
    Hoppie $hoppie,
    array $message,
    Closure $report,
    bool $isReply = false,
    ?Closure $refreshBody = null,
    ?int $flightId = null,
): string {
    if (($message['network'] ?? Hoppie::VATSIM) !== $hoppie->network()) {
        return 'pending';
    }
    $id = (int) $message['id'];
    $now = time();
    if (empty($message['waits_at_gate']) && $message['stamp'] + OpsLog::AUTOMATIC_WAIT_SECONDS <= $now) {
        $log->expireAutomatic($now);
        return 'expired';
    }
    if ($log->belongsToAnotherFlight($message, $flightId)) {
        $log->setStatus($id, 'pending', 'Waiting for the original flight to be confirmed.');
        return 'pending';
    }
    $station = $message['station'];
    $aircraft = $message['aircraft'];
    try {
        $reason = $hoppie->unavailableReason($station, $aircraft, receivedFromRecipient: $isReply);
    } catch (ApiFailure $error) {
        $report($error->getMessage(), $error);
        $reason = $error->getMessage();
    }
    if ($reason !== null) {
        $log->setStatus($id, 'pending', $reason);
        return 'pending';
    }
    $body = $refreshBody === null ? $message['body'] : $refreshBody();
    if ($body !== $message['body']) {
        $log->refreshPendingBody($id, $body);
    }
    // A worker interruption after handing off to Hoppie must never repeat an unconfirmed send.
    $attempt = time();
    $log->setStatus($id, 'unknown', 'No acknowledgement was recorded.', $attempt);
    try {
        $sent = $hoppie->send($station, $aircraft, $body, automatic: true, logonReply: !empty($message['logon_reply']));
    } catch (ApiFailure $error) {
        $log->setStatus($id, 'unknown', $error->getMessage());
        $report($error->getMessage(), $error);
        return 'unknown';
    }
    $status = $sent ? 'sent' : ($hoppie->wasBlockedBeforeSend() ? 'pending' : 'rejected');
    $log->setStatus($id, $status, $hoppie->rejection(), $status === 'pending' ? $message['stamp'] : null);
    return $status;
}

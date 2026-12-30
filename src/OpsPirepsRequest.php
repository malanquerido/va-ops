<?php

declare(strict_types=1);

namespace VaAcars;

const PIREP_PILOT_QUERY_LIMIT = 120;
const PIREP_STATUSES = [
    '' => 'All statuses', 'pending' => 'Pending review', 'awaiting' => 'Awaiting pilot',
    'accepted' => 'Accepted', 'complete' => 'Complete', 'rejected' => 'Rejected',
];
const PIREP_CLAIM_MAX_HOURS = 24;
const PIREP_CLAIM_MAX_MINUTES = 60;

/** @return array{array<string, string>, array<string, string>} List query and provider filters. */
function pirepListQuery(): array
{
    $query = [];
    $id = trim(field($_GET, 'id'));
    if ($id !== '') {
        if (!validBookingId($id)) {
            page(422, 'Enter a valid PIREP ID.');
        }
        $query['id'] = $id;
    }
    $legacyPilotId = !isset($_GET['pilot']);
    $pilot = trim(field($_GET, $legacyPilotId ? 'pilot_id' : 'pilot'));
    if ($pilot !== '') {
        if (($legacyPilotId || ctype_digit($pilot)) && !validBookingId($pilot)) {
            page(422, 'Enter a valid pilot ID.');
        }
        if (!preg_match('/\A[^\p{Cc}]{1,' . PIREP_PILOT_QUERY_LIMIT . '}\z/u', $pilot)) {
            page(422, 'Enter a pilot name of up to ' . PIREP_PILOT_QUERY_LIMIT . ' characters.');
        }
        $query['pilot'] = $pilot;
    }
    $callsign = trim(field($_GET, 'callsign'));
    if ($callsign !== '') {
        if (!preg_match('/^[A-Za-z0-9_-]{1,16}$/D', $callsign)) {
            page(422, 'Enter up to 16 callsign characters.');
        }
        $query['callsign'] = strtoupper($callsign);
    }
    $filters = array_diff_key($query, ['pilot' => true]);
    if (validBookingId($pilot)) {
        $filters['pilot_id'] = $pilot;
    }
    $status = field($_GET, 'status');
    if ($status !== '' && isset(PIREP_STATUSES[$status])) {
        $query['status'] = $status;
        $filters += match ($status) {
            'pending' => Vamsys::PIREP_REVIEW_FILTER,
            'awaiting' => ['need_reply' => 'true'],
            default => ['status' => $status],
        };
    }
    return [$query, $filters];
}

function pirepReviewable(array $report): bool
{
    // Match the Orwell Pending Review queue.
    return ($report['status'] ?? null) === 'failed' && ($report['need_reply'] ?? null) === false;
}

function pirepApprovalBlocker(array $report, array $actor): ?string
{
    if ($actor['admin']) {
        return null;
    }
    $pilot = $report['pilot_id'] ?? null;
    if (!validBookingId($pilot)) {
        return 'OPS could not verify who filed this report. Ask an OPS admin to review it.';
    }
    return (string) $pilot === $actor['id'] ? 'Only OPS admins can accept their own PIREPs or claims.' : null;
}

function pirepRevision(array $report): string
{
    return hash('sha256', json_encode([
        $report['id'] ?? null, $report['status'] ?? null, $report['need_reply'] ?? null,
        $report['type'] ?? null, $report['updated_at'] ?? null,
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
}

function pirepProviderError(ApiFailure $error): string
{
    return match ($error->providerCode) {
        'landing_selection_required' => 'Select the landing in Orwell before accepting this PIREP.',
        'comments_disabled_rejected', 'comments_disabled_invalidated' => 'This PIREP no longer accepts comments.',
        default => match ($error->status) {
            403 => 'vAMSYS denied access. Check the Operations API client permissions in Orwell.',
            404 => 'This PIREP is no longer available.',
            409, 422 => 'vAMSYS declined the request. Check the current PIREP in Orwell.',
            default => 'OPS could not confirm the response from vAMSYS.',
        },
    };
}

function stopPirepReview(string $message, int $status): never
{
    http_response_code($status);
    if (!wantsJson()) {
        page($status, $message);
    }
    respond(['message' => $message, 'reviewStopped' => true]);
}

/** @return array{hours: int, minutes: int, points: int}|null */
function pirepClaimAward(array $input): ?array
{
    $hours = filter_var(field($input, 'hours'), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0, 'max_range' => PIREP_CLAIM_MAX_HOURS]]);
    $minutes = filter_var(field($input, 'minutes'), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0, 'max_range' => PIREP_CLAIM_MAX_MINUTES]]);
    $points = filter_var(field($input, 'points'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    return $hours === false || $minutes === false || $points === false
        ? null : ['hours' => $hours, 'minutes' => $minutes, 'points' => $points];
}

function handlePirepReview(Vamsys $vamsys, Cache $cache, array $actor, bool $enabled): never
{
    if (!$enabled) {
        page(403, 'PIREP review requires the Operations API write scopes.');
    }
    $id = field($_POST, 'id');
    $revision = field($_POST, 'revision');
    $decision = field($_POST, 'decision');
    $comment = trim(field($_POST, 'comment'));
    if (!preg_match('/^[1-9][0-9]{0,19}$/D', $id) || !preg_match('/^[a-f0-9]{64}$/D', $revision)
        || !in_array($decision, ['accept', 'reject', 'reply'], true)
        || $comment === '' || !preg_match('//u', $comment)) {
        page(422, 'Select a valid PIREP decision and enter a comment.');
    }

    $lock = 'pirep-review:' . $id;
    if (!$cache->claim($lock, 120)) {
        stopPirepReview('A review of this PIREP is already in progress. Refresh the list before trying again.', 409);
    }
    // A transport failure can occur after vAMSYS has saved a write. Keep the claim briefly in that case.
    $release = true;
    $commentSaved = false;
    $writeStarted = false;
    $reportChanged = false;
    $claim = $invalidAward = false;
    $problem = null;
    try {
        $report = $vamsys->pirep($id);
        $claim = ($report['type'] ?? null) === 'claim';
        $award = $claim && $decision === 'accept' ? pirepClaimAward($_POST) : null;
        $blocked = $decision === 'accept' ? pirepApprovalBlocker($report, $actor) : null;
        if ($blocked !== null) {
            $problem = [$blocked, 403];
        } elseif (!pirepReviewable($report) || !hash_equals(pirepRevision($report), $revision)) {
            $reportChanged = true;
            $problem = ['This PIREP changed. Refresh the list and review it again.', 409];
        } elseif ($claim && $decision === 'accept' && $award === null) {
            $invalidAward = true;
        } else {
            $writeStarted = true;
            $signedComment = isset($actor['username']) ? $comment . "\n\n— " . $actor['username'] : $comment;
            $vamsys->commentOnPirep($id, $signedComment, $decision === 'reply');
            $commentSaved = true;
            if ($decision !== 'reply') {
                $vamsys->decidePirep($id, $decision === 'accept', $claim, $award);
            }
        }
    } catch (ApiFailure $error) {
        $reportChanged = $error->status === 404;
        $unconfirmed = $writeStarted && ($error->status === 0 || $error->status >= 500);
        $release = !$unconfirmed;
        $message = pirepProviderError($error);
        if ($commentSaved) {
            $problem = ['The comment was posted. ' . $message . ' Check the decision in Orwell before retrying.', 409];
        } elseif ($unconfirmed) {
            $problem = [$message . ' Check the PIREP in Orwell before submitting another comment.', 502];
        } else {
            $problem = [$message, in_array($error->status, [403, 404, 409, 422], true) ? $error->status : 502];
        }
    } finally {
        if ($writeStarted || $reportChanged) {
            $vamsys->invalidatePirepLists();
        }
        if ($release) {
            $cache->expire($lock);
        }
    }
    if ($problem !== null) {
        stopPirepReview(...$problem);
    }
    if ($invalidAward) {
        page(422, 'Enter whole numbers for the claim award. Hours can be 0–' . PIREP_CLAIM_MAX_HOURS
            . ', minutes 0–' . PIREP_CLAIM_MAX_MINUTES . ', and points 0 or more.');
    }
    respond(['success' => true, 'message' => match ($decision) {
        'accept' => $claim ? 'Claim accepted.' : 'PIREP accepted.',
        'reject' => $claim ? 'Claim rejected.' : 'PIREP rejected.',
        'reply' => 'Pilot reply requested.',
    }]);
}

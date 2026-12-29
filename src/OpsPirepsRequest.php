<?php

declare(strict_types=1);

namespace VaAcars;

const PIREP_SORT_LABELS = ['id' => 'ID', 'pilot_id' => 'Pilot', 'created_at' => 'Filed', 'points' => 'Points', 'bonus_sum' => 'Bonus'];
const PIREP_STATUSES = [
    '' => 'All statuses', 'pending' => 'Pending review', 'awaiting' => 'Awaiting pilot',
    'accepted' => 'Accepted', 'rejected' => 'Rejected',
];

/** @return array{array<string, string>, array<string, string>, string} List query, provider filters and provider sort. */
function pirepListQuery(): array
{
    $query = [];
    foreach (['id', 'pilot_id'] as $name) {
        $id = trim(field($_GET, $name));
        if ($id === '') {
            continue;
        }
        if (!validBookingId($id)) {
            page(422, 'Enter a valid ' . ($name === 'id' ? 'PIREP ID.' : 'pilot ID.'));
        }
        $query[$name] = $id;
    }
    $callsign = trim(field($_GET, 'callsign'));
    if ($callsign !== '') {
        if (!preg_match('/^[A-Za-z0-9_-]{1,16}$/D', $callsign)) {
            page(422, 'Enter up to 16 callsign characters.');
        }
        $query['callsign'] = strtoupper($callsign);
    }
    if (field($_GET, 'type') === 'claim') {
        $query['type'] = 'claim';
    }
    $filters = $query;
    $status = field($_GET, 'status');
    if ($status !== '' && isset(PIREP_STATUSES[$status])) {
        $query['status'] = $status;
        $filters += match ($status) {
            'pending' => ['status' => 'failed', 'need_reply' => 'false'],
            'awaiting' => ['need_reply' => 'true'],
            default => ['status' => $status],
        };
    }
    $sort = field($_GET, 'sort');
    $field = str_starts_with($sort, '-') ? substr($sort, 1) : $sort;
    if (!isset(PIREP_SORT_LABELS[$field])) {
        $sort = '-id';
        $field = 'id';
    }
    if ($sort !== '-id') {
        $query['sort'] = $sort;
    }
    // Include a unique tie breaker for cursor pagination when other values are equal.
    $providerSort = $field === 'id' ? $sort : $sort . (str_starts_with($sort, '-') ? ',-id' : ',id');
    return [$query, $filters, $providerSort];
}

function pirepReviewable(array $report): bool
{
    // Match the Orwell Pending Review queue.
    return ($report['status'] ?? null) === 'failed' && ($report['need_reply'] ?? null) === false
        && ($report['type'] ?? null) !== 'claim';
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
    $problem = null;
    try {
        $report = $vamsys->pirep($id);
        $blocked = $decision === 'accept' ? pirepApprovalBlocker($report, $actor) : null;
        if ($blocked !== null) {
            $problem = [$blocked, 403];
        } elseif (!pirepReviewable($report) || !hash_equals(pirepRevision($report), $revision)) {
            $problem = ['This PIREP changed. Refresh the list and review it again.', 409];
        } else {
            $writeStarted = true;
            $vamsys->commentOnPirep($id, $comment, $decision === 'reply');
            $commentSaved = true;
            if ($decision !== 'reply') {
                $vamsys->decidePirep($id, $decision === 'accept');
            }
        }
    } catch (ApiFailure $error) {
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
        if ($release) {
            $cache->expire($lock);
        }
    }
    if ($problem !== null) {
        stopPirepReview(...$problem);
    }
    respond(['success' => true, 'message' => match ($decision) {
        'accept' => 'PIREP accepted.',
        'reject' => 'PIREP rejected.',
        'reply' => 'Pilot reply requested.',
    }]);
}

<?php

declare(strict_types=1);

namespace VaAcars;

function conversationTarget(OpsLog $log, array $routes, ?array $flights, int $messageId, string $aircraft, array $online = []): ?array
{
    $target = $messageId > 0 ? $log->replyTarget($messageId) : null;
    if ($messageId === 0 && flightTelexBlockedReason($flights['flights'][$aircraft] ?? []) !== null) {
        return null;
    }
    $callsign = ActiveFlights::callsign($aircraft);
    if ($target === null && ($messageId > 0 || (!isset($flights['flights'][$aircraft]) && !($callsign === $aircraft && isset($online[$callsign]))))) {
        return null;
    }
    $aircraft = $target['aircraft'] ?? RecipientResolver::address($aircraft, $flights['flights'][$aircraft] ?? []);
    $station = Config::stationForCallsign($aircraft, $routes);
    return $station === null ? null : ['station' => $station, 'aircraft' => $aircraft] + array_intersect_key($target ?? [], ['network' => true]);
}

function composerLink(array $target, string $label): void
{
    $reply = isset($target['reply']);
    $query = http_build_query([...($reply ? messageFilterQuery() : flightListQuery()), ...$target]);
    echo '<a data-composer class="button" href="', $reply ? './acars?' : './flights?', escape($query), '">', escape($label), '</a>';
}

/** @param array{stamp: int, id: int}|null $before */
function composerHistory(
    OpsLog $log,
    string $aircraft,
    array $stations,
    string $url,
    int $size,
    ?int $through = null,
    ?string $network = null,
    ?int $flightId = null,
    ?array $before = null,
): array {
    $through ??= $log->latestMessageId();
    $rows = $log->history($aircraft, $stations, $size + 1, through: $through, network: $network, flightId: $flightId, before: $before);
    $more = null;
    if (count($rows) > $size) {
        array_pop($rows);
        $last = $rows[$size - 1];
        $more = $url . '&' . http_build_query(['history_through' => $through,
            'history_before_time' => $last['changed_at'] ?? $last['stamp'], 'history_before_id' => $last['id']]);
    }
    ob_start();
    renderMessageRows($rows);
    return ['rows' => ob_get_clean(), 'more' => $more];
}

/** A reply stays on its incoming route. Never choose between two unrelated Hoppie sessions. */
function composerRoutes(array $options, array $target, ?array $sayRecipient, bool $ambiguous): array
{
    $networks = array_keys($options, null, true);
    if (isset($target['network'])) {
        return array_values(array_intersect($networks, [$target['network']]));
    }
    if ($ambiguous || count($networks) > 1) {
        return [];
    }
    if ($sayRecipient !== null) {
        $networks[] = 'sayintentions';
    }
    return $networks;
}

function renderComposer(
    OpsLog $log,
    Settings $settings,
    array $target,
    array $stations,
    string $csrf,
    string $url,
    array $networks,
    int $pageSize,
    ?array $sayRecipient = null,
    ?string $historyNetwork = null,
    string $disabledReason = 'No reachable TELEX route.',
    int $flightId = 0,
): void {
    $aircraft = $target['aircraft'];
    $via = array_map(static fn (string $network): string => Hoppie::LABELS[$network] ?? 'SayIntentions', $networks);
    $usesSi = in_array('sayintentions', $networks, true);
    echo '<dialog class="ops-dialog composer" aria-labelledby="composer-title"',
        ' data-disabled-context="OPS is waiting for the TELEX network to respond." data-reply="', (int) field($_GET, 'reply'),
        '"><header><h2 id="composer-title" tabindex="-1" autofocus>Send TELEX</h2>',
        '<button type="button" class="dialog-close" aria-label="Close" title="Close" data-close-dialog>×</button></header>';
    renderActionNotice();
    echo '<form method="post" action="', escape($url), '" data-send-telex>',
        '<input type="hidden" name="ops_flight" value="', $flightId, '">',
        '<input type="hidden" name="delivery_routes" value="', escape(implode(',', $networks)), '">',
        '<input type="hidden" name="recipient" value="', escape($aircraft), '">',
        $usesSi ? '<input type="hidden" name="say_flight" value="' . (int) $sayRecipient['flight_id'] . '">' : '',
        '<input type="hidden" name="action" value="send"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="submission" value="', bin2hex(random_bytes(16)), '">',
        '<div class="composer-layout"><label class="composer-from">From station<input value="',
        escape($target['station']), '" disabled></label>',
        '<label class="composer-to">To callsign<input value="', escape($aircraft), '" disabled></label>',
        '<div class="form-pair template-insert"><label>Template<select data-template>',
        '<option value="">Choose a template</option>';
    foreach ($settings->templates() as $template) {
        echo '<option data-text="', escape($template['body']), '" value="', $template['id'], '">',
            escape($template['title']), '</option>';
    }
    echo '</select></label><button type="button" data-insert>Insert</button></div>',
        '<div class="composer-message"><label for="telex-message">Message</label><div class="telex-frame telex-text">',
        '<div class="telex-fixed">', escape(telexHeading($target['station'])), '</div>',
        '<textarea class="telex-editor" id="telex-message" name="message" data-framed="true" rows="1"',
        ' cols="', Hoppie::TELEX_LINE_WIDTH, '" spellcheck="false" maxlength="', OpsLog::manualTelexBodyLimit($usesSi, $target['station']),
        '" required></textarea>',
        '<div class="telex-fixed">END</div></div></div></div>',
        '<p class="muted composer-route">', escape($via ? 'Via ' . implode(' · ', $via) : $disabledReason), '</p>',
        '<div class="button-row"><button class="telex-send" type="submit"', $networks ? '' : ' disabled',
        ' data-disabled-reason="', $networks ? 'OPS is waiting for the TELEX network to respond.' : escape($disabledReason),
        '">SEND</button><button type="reset">Reset</button></div>',
        '</form><h3>Recent messages</h3>';
    $historyUrl = $url . '&action=composer-history&ops_flight=' . $flightId;
    $history = composerHistory($log, $aircraft, $stations, $historyUrl, $pageSize, network: $historyNetwork, flightId: $flightId);
    echo '<div data-composer-history data-url="', escape($historyUrl), '">',
        '<div class="table-wrap"><table class="responsive-table messages" role="table"><thead>';
    echo '<tr><th>Time</th><th>OPS ↔ C/S</th><th>Status</th><th>Message</th></tr>';
    echo '</thead><tbody>', $history['rows'], '</tbody></table></div>',
        '<button type="button" class="history-more" data-disabled-reason="OPS is loading conversation history." data-history-more="',
        escape($history['more'] ?? ''), '"',
        $history['more'] === null ? ' hidden' : '', '>Load more messages</button></div></dialog>';
}

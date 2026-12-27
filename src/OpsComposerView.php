<?php

declare(strict_types=1);

namespace VaAcars;

function conversationTarget(OpsLog $log, array $routes, ?array $flights, int $messageId, string $aircraft, array $online = []): ?array
{
    $target = $messageId > 0 ? $log->replyTarget($messageId) : null;
    if ($messageId === 0 && !empty($flights['flights'][$aircraft]['vamsys']['no_live_telex'])) {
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

function composerHistory(
    OpsLog $log,
    string $aircraft,
    array $stations,
    string $url,
    int $size,
    int $page = 1,
    ?int $through = null,
    ?string $network = null,
    ?int $flightId = null,
): string {
    $through ??= $log->latestMessageId();
    $total = $log->countHistory($aircraft, $stations, $through, $network, $flightId);
    $lastPage = max(1, (int) ceil($total / $size));
    $page = min($page, $lastPage);
    $rows = $log->history($aircraft, $stations, $size, ($page - 1) * $size, $through, $network, $flightId);
    ob_start();
    renderMessages($rows);
    if ($total > 0) {
        echo '<nav class="message-pages" aria-label="Conversation pages">';
        renderPageSelect($page, $lastPage, 'history_page', $url . '&' . http_build_query(['history_through' => $through]),
            'Conversation page');
        echo '</nav>';
    }
    return ob_get_clean();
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
        '<button type="button" data-close-dialog>Close</button></header>';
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
        ' cols="24" spellcheck="false" maxlength="', OpsLog::manualTelexBodyLimit($usesSi, $target['station']),
        '" required></textarea>',
        '<div class="telex-fixed">END</div></div></div></div>',
        '<p class="muted composer-route">', escape($via ? 'Via ' . implode(' · ', $via) : $disabledReason), '</p>',
        '<div class="button-row"><button class="telex-send" type="submit"', $networks ? '' : ' disabled',
        ' data-disabled-reason="', $networks ? 'OPS is waiting for the TELEX network to respond.' : escape($disabledReason),
        '">SEND</button><button type="reset">Reset</button></div>',
        '</form><h3>Recent messages</h3>';
    $historyUrl = $url . '&action=composer-history&ops_flight=' . $flightId;
    echo '<div data-composer-history data-url="', escape($historyUrl), '">',
        composerHistory($log, $aircraft, $stations, $historyUrl, $pageSize, network: $historyNetwork, flightId: $flightId), '</div>',
        '</dialog>';
}

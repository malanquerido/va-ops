<?php

declare(strict_types=1);

namespace VaAcars;

require_once __DIR__ . '/../src/WebSecurity.php';

function exerciseWebLimits(string $directory): void
{
    foreach (['login' => [10, 120], 'api' => [120, 1200]] as $endpoint => [$perClient, $total]) {
        $retry = static fn (int $id, int $now = 61) => WebSecurity::retryAfter($directory, $endpoint, "client-$id", $now);
        for ($i = 0; $i < $total; ++$i) {
            if ($i === $perClient) {
                expect($retry(0) === 59, 'Limit one client without consuming the shared budget.');
            }
            expect($retry(intdiv($i, $perClient)) === 0, 'Admit clients up to the shared limit.');
        }
        expect($retry(999, 119) === 1 && $retry(0, 120) === 0, 'Enforce the total and reset at the minute boundary.');
    }
}

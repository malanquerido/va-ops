<?php

declare(strict_types=1);

return static function (\SQLite3 $db): void {
    $db->exec('ALTER TABLE next_leg_connections RENAME TO vamsys_pilot_connections');
    $db->exec('ALTER TABLE next_leg_opt_outs RENAME TO vamsys_booking_opt_outs');
    $db->exec('DROP INDEX next_leg_refresh_expires');
    $db->exec('CREATE INDEX vamsys_pilot_refresh_expires ON vamsys_pilot_connections (refresh_expires_at)');
};

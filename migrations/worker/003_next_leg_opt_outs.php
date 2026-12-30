<?php

declare(strict_types=1);

return static function (\SQLite3 $db): void {
    $db->exec('CREATE TABLE next_leg_opt_outs (
        pilot TEXT NOT NULL,
        airline TEXT NOT NULL,
        PRIMARY KEY (pilot, airline)
    )');
};

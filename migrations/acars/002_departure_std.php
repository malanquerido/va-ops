<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('automatic_messages') WHERE name = 'departure_std'")) {
        $db->exec('ALTER TABLE automatic_messages ADD COLUMN departure_std INTEGER');
    }
};

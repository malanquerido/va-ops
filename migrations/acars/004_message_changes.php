<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    // Existing messages have only their original timestamp. Do not invent a change on upgrade.
    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('messages') WHERE name = 'changed_at'")) {
        $db->exec('ALTER TABLE messages ADD COLUMN changed_at INTEGER');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS messages_display_time ON messages (COALESCE(changed_at, stamp))');
};

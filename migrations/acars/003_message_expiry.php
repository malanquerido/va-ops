<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('messages') WHERE name = 'expires_at'")) {
        $db->exec('ALTER TABLE messages ADD COLUMN expires_at INTEGER');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS messages_expiry ON messages (expires_at) WHERE expires_at IS NOT NULL');
};

<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    $create = 'CREATE TABLE message_view_preferences (
        actor TEXT PRIMARY KEY, page_size INTEGER NOT NULL CHECK (page_size IN (10, 20, 30, 40, 50)),
        refresh_seconds INTEGER NOT NULL DEFAULT 60 CHECK (refresh_seconds IN (30, 60, 120, 180, 240, 300))
    )';
    $sql = $db->querySingle("SELECT sql FROM sqlite_master WHERE name = 'message_view_preferences'");
    if ($sql === null) {
        $db->exec($create);
    } elseif (!str_contains($sql, 'page_size IN (10, 20, 30, 40, 50)')) {
        $db->exec('ALTER TABLE message_view_preferences RENAME TO previous_message_view_preferences');
        $db->exec($create);
        $db->exec('INSERT INTO message_view_preferences (actor, page_size, refresh_seconds)
            SELECT actor, page_size, refresh_seconds FROM previous_message_view_preferences');
        $db->exec('DROP TABLE previous_message_view_preferences');
    }
};

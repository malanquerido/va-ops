<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('arrival_contacts') WHERE name = 'landed_at'")) {
        $db->exec('ALTER TABLE arrival_contacts ADD COLUMN landed_at INTEGER NOT NULL DEFAULT 0');
        // Legacy landings have no timestamp. Preserve their block for one final contact window.
        $db->exec("UPDATE arrival_contacts SET landed_at = strftime('%s','now')");
    }
    $db->exec('CREATE INDEX IF NOT EXISTS contacts_landed ON arrival_contacts (landed_at)');
    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('viff_timings') WHERE name = 'confirmed'")) {
        $db->exec("ALTER TABLE viff_timings ADD COLUMN confirmed TEXT NOT NULL DEFAULT '{}'");
    }
};

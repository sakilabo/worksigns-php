<?php

declare(strict_types=1);

final class Database
{
    // UUIDs are stored as 16-byte BLOBs and are bound with PDO::PARAM_LOB.
    public static function users(): PDO
    {
        $db = self::open(DATA_DIR . '/users.sqlite');
        $db->exec(
            'CREATE TABLE IF NOT EXISTS users (' .
                'email TEXT NOT NULL UNIQUE, ' .
                'uuid BLOB NOT NULL PRIMARY KEY, ' .
                'activity_public INTEGER NOT NULL DEFAULT 0 CHECK(activity_public IN (0, 1)), ' .
                'created_at TEXT NOT NULL, ' .
                // login_code_expires_at is a Unix time.
                'login_code TEXT UNIQUE, ' .
                'login_code_expires_at INTEGER, ' .
                'last_login_at TEXT)' .
                ' WITHOUT ROWID'
        );
        $db->exec(
            'CREATE TABLE IF NOT EXISTS sources (' .
                'source_id BLOB NOT NULL PRIMARY KEY, ' .
                'user_uuid BLOB NOT NULL, ' .
                'created_at TEXT NOT NULL)' .
                ' WITHOUT ROWID'
        );
        return $db;
    }

    // The activity of the data sources of one login UUID. datetime is the local yyyyMMddHHmmss number.
    public static function activity(string $uuid): PDO
    {
        if (!is_uuid($uuid)) {
            throw new InvalidArgumentException('Invalid UUID');
        }
        $db = self::open(DATA_DIR . '/' . strtolower($uuid) . '.sqlite');
        $db->exec(
            'CREATE TABLE IF NOT EXISTS activity (' .
                'datetime INTEGER NOT NULL, ' .
                'source_id BLOB NOT NULL, ' .
                'host_name TEXT, ' .
                'key_samples INTEGER, other_samples INTEGER, ' .
                'cpu_max REAL, memory_max REAL, storage_max REAL, ' .
                'codex_active INTEGER, claude_active INTEGER, ' .
                'active INTEGER NOT NULL, ' .
                // The activity of the agents as the JSON object of the agent names and 0 or 1, null without them.
                'agents TEXT, ' .
                'PRIMARY KEY(datetime, source_id)) WITHOUT ROWID'
        );
        // With max() SQLite takes the other columns from the row that holds the maximum.
        $db->exec(
            'CREATE VIEW IF NOT EXISTS source_host AS ' .
                'SELECT source_id, host_name, max(datetime) AS datetime FROM activity GROUP BY source_id'
        );
        return $db;
    }

    private static function open(string $path): PDO
    {
        $db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA busy_timeout = 5000');
        return $db;
    }
}

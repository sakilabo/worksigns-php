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
                'created_at TEXT NOT NULL, ' .
                'enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0, 1)), ' .
                // The name given when the data source is issued, null without one. The host name that the data source sends is shown instead.
                'name TEXT)' .
                ' WITHOUT ROWID'
        );
        // The access tokens of MCP, issued with OAuth or by hand. A row of OAuth starts with the authorization request, without the user,
        // code is the code of the request and then the authorization code. The token works after expires_at is written.
        // expires_at, code_expires_at and disabled_at are Unix times. denied_tools is the JSON array of the names of the tools that are not allowed.
        $db->exec(
            'CREATE TABLE IF NOT EXISTS access_tokens (' .
                'token TEXT NOT NULL PRIMARY KEY, ' .
                'id BLOB NOT NULL UNIQUE, ' .
                'user_uuid BLOB, ' .
                'name TEXT, ' .
                'client_id TEXT, ' .
                'client_name TEXT, ' .
                'redirect_uri TEXT, ' .
                'request TEXT, ' .
                'code TEXT UNIQUE, ' .
                'code_challenge TEXT, ' .
                'scope TEXT, ' .
                'code_expires_at INTEGER, ' .
                'created_at TEXT NOT NULL, ' .
                'expires_at INTEGER, ' .
                'last_used_at TEXT, ' .
                'enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0, 1)), ' .
                'disabled_at INTEGER, ' .
                'default_source BLOB, ' .
                "denied_tools TEXT NOT NULL DEFAULT '[]')" .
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
                'active INTEGER NOT NULL, ' .
                // The activity of the agents as the JSON object of the agent names and true, false, null (the same as 0) or the numbers of 0 or more, active with true or 1 or more, null without them.
                'agents TEXT, ' .
                'PRIMARY KEY(datetime, source_id)) WITHOUT ROWID'
        );
        // The index of the data sources, for the latest activity of a data source.
        $db->exec('CREATE INDEX IF NOT EXISTS activity_source ON activity(source_id, datetime)');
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

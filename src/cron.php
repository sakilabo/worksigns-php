<?php

declare(strict_types=1);

// The periodic maintenance, run by cron with the PHP command line: php src/cron.php
// Each deletion is printed on a line.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/access_tokens.php';

// Deletes the data/{UUID}.sqlite files of the UUIDs that have no account in the users table, and returns the deleted UUIDs.
function delete_sqlite_without_account(): array
{
    $accounts = [];
    foreach (Database::users()->query('SELECT uuid FROM users', PDO::FETCH_COLUMN, 0) as $uuid) {
        $accounts[uuid_text($uuid)] = true;
    }
    $deleted = [];
    foreach (glob(DATA_DIR . '/*.sqlite') as $path) {
        $uuid = strtolower(basename($path, '.sqlite'));
        if (!is_uuid($uuid) || isset($accounts[$uuid])) continue;
        foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
            if (is_file($path . $suffix)) unlink($path . $suffix);
        }
        $deleted[] = $uuid;
    }
    return $deleted;
}

// Deletes the disabled data sources that have sent no data for RETENTION_DAYS days, and returns the deleted data source IDs.
// The access tokens that have one of them as the default data source have none after it.
// The time of the last data is the latest activity of the data source, or its issue without the activity.
// An account without its data/{UUID}.sqlite has no activity, the file is not made.
function delete_disabled_sources(int $now): array
{
    $timeZone = new DateTimeZone(date_default_timezone_get());
    $expired = (int)(new DateTimeImmutable('@' . $now))->setTimezone($timeZone)->modify('-' . RETENTION_DAYS . ' days')->format('YmdHis');
    $db = Database::users();
    $delete = $db->prepare('DELETE FROM sources WHERE source_id = ?');
    // The access tokens whose default data source is deleted have none.
    $unset = $db->prepare('UPDATE access_tokens SET default_source = NULL WHERE default_source = ?');
    $deleted = [];
    foreach ($db->query('SELECT source_id, user_uuid, created_at FROM sources WHERE enabled = 0')->fetchAll() as $source) {
        $last = null;
        $uuid = uuid_text($source['user_uuid']);
        if (is_file(DATA_DIR . '/' . $uuid . '.sqlite')) {
            $latest = Database::activity($uuid)->prepare('SELECT max(datetime) FROM activity WHERE source_id = ?');
            $latest->bindValue(1, $source['source_id'], PDO::PARAM_LOB);
            $latest->execute();
            $last = $latest->fetchColumn();
            $latest->closeCursor();
        }
        $last = $last === null || $last === false ? (int)(new DateTimeImmutable($source['created_at']))->setTimezone($timeZone)->format('YmdHis') : (int)$last;
        if ($last >= $expired) continue;
        $delete->bindValue(1, $source['source_id'], PDO::PARAM_LOB);
        $delete->execute();
        $unset->bindValue(1, $source['source_id'], PDO::PARAM_LOB);
        $unset->execute();
        $deleted[] = uuid_text($source['source_id']);
    }
    return $deleted;
}

// Deletes the accounts that have never logged in and whose login code has expired, and the accounts that have had
// neither a login nor data for RETENTION_DAYS days, with delete_account(). Returns the reasons by the deleted login UUIDs.
// The time of the last data is the latest activity of the account.
function delete_inactive_accounts(int $now): array
{
    $timeZone = new DateTimeZone(date_default_timezone_get());
    $expired = (int)(new DateTimeImmutable('@' . $now))->setTimezone($timeZone)->modify('-' . RETENTION_DAYS . ' days')->format('YmdHis');
    $db = Database::users();
    $deleted = [];
    foreach ($db->query('SELECT uuid, login_code_expires_at, last_login_at FROM users')->fetchAll() as $user) {
        $uuid = uuid_text($user['uuid']);
        if ($user['last_login_at'] === null) {
            if ($user['login_code_expires_at'] !== null && $user['login_code_expires_at'] >= $now) continue;
            $reason = 'has never logged in and its login code has expired';
        } else {
            $last = (int)(new DateTimeImmutable($user['last_login_at']))->setTimezone($timeZone)->format('YmdHis');
            if ($last < $expired && is_file(DATA_DIR . '/' . $uuid . '.sqlite')) {
                $last = max($last, (int)Database::activity($uuid)->query('SELECT max(datetime) FROM activity')->fetchColumn());
            }
            if ($last >= $expired) continue;
            $reason = 'has had neither a login nor data for ' . RETENTION_DAYS . ' days';
        }
        delete_account($uuid);
        $deleted[$uuid] = $reason;
    }
    return $deleted;
}

// 1. The old activity of all accounts.
// An account without its data/{UUID}.sqlite has no activity, the file is not made.
$now = time();
foreach (Database::users()->query('SELECT uuid FROM users') as $user) {
    $uuid = uuid_text($user['uuid']);
    if (!is_file(DATA_DIR . '/' . $uuid . '.sqlite')) continue;
    $count = delete_old_activity($uuid, $now);
    if ($count > 0) echo date(DATE_ATOM) . " deleted {$count} records of the activity of {$uuid} older than " . RETENTION_DAYS . " days\n";
}

// 2. The disabled data sources that have sent no data for RETENTION_DAYS days.
foreach (delete_disabled_sources($now) as $source) {
    echo date(DATE_ATOM) . " deleted the disabled data source {$source}, which has sent no data for " . RETENTION_DAYS . " days\n";
}

// 3. The accounts that have never logged in and whose login code has expired, and the accounts that have had neither a login nor data for RETENTION_DAYS days.
foreach (delete_inactive_accounts($now) as $uuid => $reason) {
    echo date(DATE_ATOM) . " deleted the account {$uuid}, which {$reason}\n";
}

// 4. The access tokens that have not worked for RETENTION_DAYS days, and the requests of OAuth that expired before a token started.
foreach (delete_invalid_access_tokens($now) as $id) {
    echo date(DATE_ATOM) . " deleted the access token {$id}, which has not worked for " . RETENTION_DAYS . " days\n";
}

// 5. The sqlite files without an account.
foreach (delete_sqlite_without_account() as $uuid) {
    echo date(DATE_ATOM) . " deleted {$uuid}.sqlite, which has no account\n";
}

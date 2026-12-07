<?php

declare(strict_types=1);

if (!defined('ROOT_DIR')) define('ROOT_DIR', __DIR__ . '/..');
if (!defined('DATA_DIR')) define('DATA_DIR', ROOT_DIR . '/data');

const BASE_URL = 'https://worksigns.sakilabo.jp';

// The days to keep the activity and the disabled data sources. The activity older than these days is deleted by delete_old_activity(),
// a disabled data source that has sent no data for these days is deleted by delete_disabled_sources() of src/cron.php.
const RETENTION_DAYS = 180;

// The login lasts 10 days from the last access.
const LOGIN_SECONDS = 864000;

// The options of session_start(). The session files are kept apart,
// a shared directory is cleaned with the shortest lifetime of its users.
// The expired session files are deleted by the garbage collection of one in 50 session_start().
const SESSION_OPTIONS = [
    'save_path' => DATA_DIR . '/sessions',
    'gc_maxlifetime' => LOGIN_SECONDS,
    'gc_divisor' => 50,
    'cookie_lifetime' => LOGIN_SECONDS,
    'cookie_path' => '/',
];

if (!is_dir(DATA_DIR . '/sessions') && !mkdir(DATA_DIR . '/sessions', 0777, true) && !is_dir(DATA_DIR . '/sessions')) {
    throw new RuntimeException('Cannot create data directory');
}

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Otlp.php';
require_once __DIR__ . '/graph.php';

// Confirms the login: the session and the cookie must hold the same UUID of a registered user.
// Returns the UUID, records now as the last login time and makes the login last 10 days from now, or returns null without a login.
function confirm_login(?int $now = null): ?string
{
    $now ??= time();
    $uuid = (string)($_SESSION['uuid'] ?? '');
    if (!is_uuid($uuid) || ($_COOKIE['uuid'] ?? '') !== $uuid || find_user($uuid) === null) return null;
    $statement = Database::users()->prepare('UPDATE users SET last_login_at = ? WHERE uuid = ?');
    $statement->bindValue(1, date(DATE_ATOM, $now));
    $statement->bindValue(2, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    setcookie(session_name(), session_id(), $now + LOGIN_SECONDS, '/');
    setcookie('uuid', $uuid, $now + LOGIN_SECONDS, '/');
    return $uuid;
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Prints the error message of a page.
function print_error(string $message): void
{
    echo '<section class="card"><p class="message error">' . h($message) . '</p></section>';
}

// The largest divisor of 60 that is not above the requested number of blocks.
function blocks_per_hour(int $requested): int
{
    foreach ([60, 30, 20, 15, 12, 10, 6, 5, 4, 3, 2, 1] as $candidate) {
        if ($candidate <= $requested) return $candidate;
    }
    return 1;
}

function is_uuid(string $value): bool
{
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1;
}

function new_uuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return uuid_text($bytes);
}

// The 16 bytes stored in the BLOB columns.
function uuid_bytes(string $uuid): string
{
    return hex2bin(str_replace('-', '', $uuid));
}

function uuid_text(string $bytes): string
{
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' .
        substr($hex, 16, 4) . '-' . substr($hex, 20);
}

function find_user(string $uuid): ?array
{
    $statement = Database::users()->prepare('SELECT email, uuid, activity_public FROM users WHERE uuid = ?');
    $statement->bindValue(1, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    $user = $statement->fetch();
    if ($user === false) return null;
    $user['uuid'] = uuid_text($user['uuid']);
    return $user;
}

function register_email(string $email): array
{
    $email = strtolower(trim($email));
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException('メールアドレスを確認してください。');
    }

    $db = Database::users();
    $db->beginTransaction();
    try {
        $statement = $db->prepare('SELECT email, uuid, activity_public FROM users WHERE email = ?');
        $statement->execute([$email]);
        $user = $statement->fetch();
        if ($user === false) {
            $user = ['email' => $email, 'uuid' => new_uuid(), 'activity_public' => 0];
            $insert = $db->prepare('INSERT INTO users(email, uuid, activity_public, created_at) VALUES(?, ?, 0, ?)');
            $insert->bindValue(1, $email);
            $insert->bindValue(2, uuid_bytes($user['uuid']), PDO::PARAM_LOB);
            $insert->bindValue(3, date(DATE_ATOM));
            $insert->execute();
        } else {
            $user['uuid'] = uuid_text($user['uuid']);
        }
        $db->commit();
        return $user;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

// Issues the one-time login code of the user. A user has one code, a new one replaces the old one.
function issue_login_code(string $uuid, ?int $now = null): string
{
    $characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    $code = '';
    for ($i = 0; $i < 20; $i++) $code .= $characters[random_int(0, 61)];
    $statement = Database::users()->prepare('UPDATE users SET login_code = ?, login_code_expires_at = ? WHERE uuid = ?');
    $statement->bindValue(1, $code);
    $statement->bindValue(2, ($now ?? time()) + 600, PDO::PARAM_INT);
    $statement->bindValue(3, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    return $code;
}

// The login UUID of the code, or null when the code is unknown or expired. A code works once.
function use_login_code(string $code, ?int $now = null): ?string
{
    $now ??= time();
    $db = Database::users();
    $statement = $db->prepare('SELECT uuid FROM users WHERE login_code = ?');
    $statement->execute([$code]);
    $uuid = $statement->fetchColumn();
    if ($uuid === false) return null;
    // Of the requests with the same code only one updates the row.
    $statement = $db->prepare(
        'UPDATE users SET login_code = NULL, login_code_expires_at = NULL, last_login_at = ? ' .
            'WHERE login_code = ? AND login_code_expires_at >= ?'
    );
    $statement->bindValue(1, date(DATE_ATOM, $now));
    $statement->bindValue(2, $code);
    $statement->bindValue(3, $now, PDO::PARAM_INT);
    $statement->execute();
    return $statement->rowCount() === 1 ? uuid_text($uuid) : null;
}

function send_login_url(string $email, string $code): void
{
    $subject = 'Work Signs login';
    $body = "Work SignsのログインURLです。有効期限は10分です。\r\n\r\n" . BASE_URL . '/login?' . $code . "\r\n";
    if (!mail($email, $subject, $body, "From: noreply@sakilabo.jp\r\nContent-Type: text/plain; charset=UTF-8")) {
        throw new RuntimeException('メールを送信できませんでした。');
    }
}

function set_activity_public(string $uuid, bool $public): void
{
    $statement = Database::users()->prepare('UPDATE users SET activity_public = ? WHERE uuid = ?');
    $statement->bindValue(1, $public ? 1 : 0, PDO::PARAM_INT);
    $statement->bindValue(2, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
}

// Issues a data source UUID for the login UUID.
function create_source(string $uuid): string
{
    $source = new_uuid();
    $statement = Database::users()->prepare('INSERT INTO sources(source_id, user_uuid, created_at) VALUES(?, ?, ?)');
    $statement->bindValue(1, uuid_bytes($source), PDO::PARAM_LOB);
    $statement->bindValue(2, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->bindValue(3, date(DATE_ATOM));
    $statement->execute();
    return $source;
}

// The login UUID the valid data source belongs to, or null when the data source is invalid:
// not registered, disabled, or without the account of its login UUID.
function source_user(string $source): ?string
{
    if (!is_uuid($source)) return null;
    $statement = Database::users()->prepare(
        'SELECT sources.user_uuid FROM sources JOIN users ON users.uuid = sources.user_uuid WHERE sources.source_id = ? AND sources.enabled = 1'
    );
    $statement->bindValue(1, uuid_bytes($source), PDO::PARAM_LOB);
    $statement->execute();
    $uuid = $statement->fetchColumn();
    return $uuid === false ? null : uuid_text($uuid);
}

// Enables or disables the data source of the login UUID. Returns false when the login UUID has no such data source.
function set_source_enabled(string $uuid, string $source, bool $enabled): bool
{
    if (!is_uuid($source)) return false;
    $statement = Database::users()->prepare('UPDATE sources SET enabled = ? WHERE source_id = ? AND user_uuid = ?');
    $statement->bindValue(1, $enabled ? 1 : 0, PDO::PARAM_INT);
    $statement->bindValue(2, uuid_bytes($source), PDO::PARAM_LOB);
    $statement->bindValue(3, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    return $statement->rowCount() === 1;
}

// The data sources of the login UUID in the order of issue, each with whether it is enabled, the time of its issue in the server time zone,
// and the host name and the time of its latest activity (null without the activity), which the index activity_source finds.
function user_sources(string $uuid): array
{
    $statement = Database::users()->prepare('SELECT source_id, created_at, enabled FROM sources WHERE user_uuid = ? ORDER BY created_at, source_id');
    $statement->bindValue(1, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    $rows = $statement->fetchAll();
    $latest = Database::activity($uuid)->prepare('SELECT datetime, host_name FROM activity WHERE source_id = ? ORDER BY datetime DESC LIMIT 1');
    $sources = [];
    foreach ($rows as $row) {
        $latest->bindValue(1, $row['source_id'], PDO::PARAM_LOB);
        $latest->execute();
        $activity = $latest->fetch();
        $latest->closeCursor();
        $sources[] = [
            'source_id' => uuid_text($row['source_id']),
            'host_name' => $activity === false ? null : $activity['host_name'],
            'created_at' => (new DateTimeImmutable($row['created_at']))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i'),
            'last_sent_at' => $activity === false ? null : DateTimeImmutable::createFromFormat('YmdHis', (string)$activity['datetime'])->format('Y-m-d H:i'),
            'enabled' => (int)$row['enabled'] === 1,
        ];
    }
    return $sources;
}

function activity_summary(string $uuid, int $hours, int $blocksPerHour, ?int $now = null): array
{
    if ($hours <= 0 || ($blocksPerHour <= 0 || 60 % $blocksPerHour !== 0)) {
        throw new InvalidArgumentException('h and b must be positive integers');
    }
    $bucketMinutes = intdiv(60, $blocksPerHour);
    $bucketSeconds = $bucketMinutes * 60;
    $bucketCount = $hours * $blocksPerHour;
    if ($bucketCount > 10000) {
        throw new InvalidArgumentException('Too many blocks');
    }
    $now ??= time();
    $currentStart = intdiv($now, $bucketSeconds) * $bucketSeconds;
    $firstStart = $currentStart - ($bucketCount - 1) * $bucketSeconds;

    $buckets = [];
    for ($i = 0; $i < $bucketCount; $i++) {
        $start = $firstStart + $i * $bucketSeconds;
        $buckets[$start] = [
            'startAt' => date(DATE_ATOM, $start),
            'activeCount' => 0,
            'keySamples' => 0,
            'otherSamples' => 0,
            'cpuMax' => null,
            'memoryMax' => null,
            'storageMax' => null,
            'codexActive' => null,
            'claudeActive' => null,
        ];
    }

    // The rows of all data sources of the login UUID in the period.
    // activeCount is the number of active minutes. A minute that is active on several data sources counts once.
    $activeMinutes = [];
    $statement = Database::activity($uuid)->prepare(
        'SELECT datetime, active, key_samples, other_samples, cpu_max, memory_max, storage_max, agents ' .
            'FROM activity WHERE datetime BETWEEN ? AND ?'
    );
    $statement->execute([(int)date('YmdHis', $firstStart), (int)date('YmdHis', $now)]);
    foreach ($statement as $row) {
        $dateTime = DateTimeImmutable::createFromFormat(
            '!YmdHis',
            (string)$row['datetime'],
            new DateTimeZone(date_default_timezone_get())
        );
        if ($dateTime === false) continue;
        $start = intdiv($dateTime->getTimestamp(), $bucketSeconds) * $bucketSeconds;
        if (!isset($buckets[$start])) continue;
        if (filter_var($row['active'], FILTER_VALIDATE_BOOLEAN)) {
            $minute = $dateTime->format('YmdHi');
            if (!isset($activeMinutes[$minute])) {
                $activeMinutes[$minute] = true;
                $buckets[$start]['activeCount']++;
            }
        }
        // Null as long as no data source of the block has reported the application.
        $agents = $row['agents'] === null ? [] : json_decode($row['agents'], true, 2, JSON_THROW_ON_ERROR);
        foreach (['codex' => 'codexActive', 'claude-code' => 'claudeActive'] as $name => $field) {
            // A null value of a reported agent is the same as 0.
            if (array_key_exists($name, $agents)) $buckets[$start][$field] = $buckets[$start][$field] === true || agent_active($agents[$name]);
        }
        $buckets[$start]['keySamples'] += (int)$row['key_samples'];
        $buckets[$start]['otherSamples'] += (int)$row['other_samples'];
        foreach (['cpu_max' => 'cpuMax', 'memory_max' => 'memoryMax', 'storage_max' => 'storageMax'] as $column => $field) {
            if ($row[$column] !== null) {
                $value = (float)$row[$column];
                $buckets[$start][$field] = $buckets[$start][$field] === null ? $value : max($buckets[$start][$field], $value);
            }
        }
    }

    // timeZone is the time zone of the server, in which the activity is kept and the graph shows the times.
    return [
        'startAt' => date(DATE_ATOM, $firstStart),
        'timeZone' => date_default_timezone_get(),
        'hours' => $hours,
        'bucketMinutes' => $bucketMinutes,
        'buckets' => array_values($buckets),
    ];
}

// The activity by the day of the week and the time of the day in 30-minute slots, 48 a day, in the time zone of the server,
// of the 1344 hours (8 weeks) of 2688 slots that end with the slot of the latest record of the login UUID.
// minutes has the active minutes for each day of the week (0 is Sunday) and slot, a minute that is active on several data sources counts once.
// counts has the number of times each slot is in the period, 8 or fewer when the records start later, to make the averages.
function activity_week_summary(string $uuid): array
{
    $hours = 1344;
    $slotSeconds = 1800;
    $timeZone = new DateTimeZone(date_default_timezone_get());
    $minutes = array_fill(0, 7, array_fill(0, 48, 0));
    $counts = array_fill(0, 7, array_fill(0, 48, 0));
    $db = Database::activity($uuid);
    $range = $db->query('SELECT min(datetime) AS first, max(datetime) AS last FROM activity')->fetch();
    $from = null;
    $to = null;
    if ($range['last'] !== null) {
        $time = fn(int $datetime): int => DateTimeImmutable::createFromFormat('!YmdHis', (string)$datetime, $timeZone)->getTimestamp();
        $to = intdiv($time((int)$range['last']), $slotSeconds) * $slotSeconds + $slotSeconds;
        $from = $to - $hours * 3600;
        $first = intdiv($time((int)$range['first']), $slotSeconds) * $slotSeconds;
        $statement = $db->prepare(
            "SELECT strftime('%w', substr(minute, 1, 4) || '-' || substr(minute, 5, 2) || '-' || substr(minute, 7, 2)) AS weekday, " .
                'CAST(substr(minute, 9, 2) AS INTEGER) * 2 + (CAST(substr(minute, 11, 2) AS INTEGER) >= 30) AS slot, count(*) AS count ' .
                'FROM (SELECT DISTINCT datetime / 100 AS minute FROM activity WHERE active = 1 AND datetime >= ? AND datetime < ?) GROUP BY weekday, slot'
        );
        $statement->execute([(int)date('YmdHis', $from), (int)date('YmdHis', $to)]);
        foreach ($statement as $row) {
            $minutes[(int)$row['weekday']][(int)$row['slot']] = (int)$row['count'];
        }
        for ($start = max($from, $first); $start < $to; $start += $slotSeconds) {
            $counts[(int)date('w', $start)][(int)date('G', $start) * 2 + intdiv((int)date('i', $start), 30)]++;
        }
    }
    return [
        'timeZone' => date_default_timezone_get(),
        'from' => $from === null ? null : date(DATE_ATOM, $from),
        'to' => $to === null ? null : date(DATE_ATOM, $to),
        'hours' => $hours,
        'slotMinutes' => 30,
        'counts' => $counts,
        'minutes' => $minutes,
    ];
}

// Prints all the activity of the login UUID as JSON Lines, a record on a line in the order of the time.
// datetime is ISO 8601 with the offset of the time zone of the server.
function print_activity_jsonl(string $uuid): void
{
    $timeZone = new DateTimeZone(date_default_timezone_get());
    $statement = Database::activity($uuid)->query(
        'SELECT datetime, source_id, host_name, key_samples, other_samples, cpu_max, memory_max, storage_max, active, agents ' .
            'FROM activity ORDER BY datetime, source_id'
    );
    foreach ($statement as $row) {
        $row['datetime'] = DateTimeImmutable::createFromFormat('!YmdHis', (string)$row['datetime'], $timeZone)->format(DATE_ATOM);
        $row['source_id'] = uuid_text($row['source_id']);
        $row['agents'] = $row['agents'] === null ? null : json_decode($row['agents'], false, 2, JSON_THROW_ON_ERROR);
        echo json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";
    }
}

// Deletes the account of the login UUID with its data sources and its data/{UUID}.sqlite.
function delete_account(string $uuid): void
{
    $db = Database::users();
    $db->beginTransaction();
    try {
        foreach (['DELETE FROM sources WHERE user_uuid = ?', 'DELETE FROM users WHERE uuid = ?'] as $sql) {
            $statement = $db->prepare($sql);
            $statement->bindValue(1, uuid_bytes($uuid), PDO::PARAM_LOB);
            $statement->execute();
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    $path = DATA_DIR . '/' . strtolower($uuid) . '.sqlite';
    foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
        if (is_file($path . $suffix)) unlink($path . $suffix);
    }
}

// Deletes the activity older than RETENTION_DAYS days of the login UUID, and returns the number of the deleted records.
function delete_old_activity(string $uuid, ?int $now = null): int
{
    $now ??= time();
    $expired = (int)(new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(date_default_timezone_get()))
        ->modify('-' . RETENTION_DAYS . ' days')->format('YmdHis');
    $statement = Database::activity($uuid)->prepare('DELETE FROM activity WHERE datetime < ?');
    $statement->bindValue(1, $expired, PDO::PARAM_INT);
    $statement->execute();
    return $statement->rowCount();
}

// Whether the value of an agent in activity.agents is active: true, or a number of 1 or more whatever the number is. False and null (the same as 0) are not.
function agent_active(mixed $value): bool
{
    return $value === true || (!is_bool($value) && is_numeric($value) && $value >= 1);
}

// Saves the rows of Otlp::decode. Every data source must be registered, otherwise nothing is saved.
// After the rows are saved, the old activity of the user is deleted with delete_old_activity().
function save_activity(array $rows, ?int $now = null): void
{
    $users = [];
    $rowsByUser = [];
    foreach ($rows as $row) {
        $source = $row['source_id'];
        if (!array_key_exists($source, $users)) {
            $users[$source] = source_user($source);
            if ($users[$source] === null) throw new InvalidArgumentException('Unknown data source ID');
        }
        $rowsByUser[$users[$source]][] = $row;
    }
    foreach ($rowsByUser as $uuid => $userRows) {
        $db = Database::activity($uuid);
        $db->beginTransaction();
        try {
            $statement = $db->prepare(
                'INSERT INTO activity(datetime, source_id, host_name, key_samples, other_samples, cpu_max, memory_max, storage_max, ' .
                    'active, agents) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ' .
                    'ON CONFLICT(datetime, source_id) DO UPDATE SET ' .
                    'host_name=excluded.host_name, key_samples=excluded.key_samples, other_samples=excluded.other_samples, ' .
                    'cpu_max=excluded.cpu_max, memory_max=excluded.memory_max, storage_max=excluded.storage_max, ' .
                    'active=excluded.active, agents=excluded.agents'
            );
            foreach ($userRows as $row) {
                $statement->bindValue(1, $row['datetime'], PDO::PARAM_INT);
                $statement->bindValue(2, uuid_bytes($row['source_id']), PDO::PARAM_LOB);
                $statement->bindValue(3, $row['host_name']);
                $statement->bindValue(4, $row['key_samples'], $row['key_samples'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $statement->bindValue(5, $row['other_samples'], $row['other_samples'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $statement->bindValue(6, $row['cpu_max']);
                $statement->bindValue(7, $row['memory_max']);
                $statement->bindValue(8, $row['storage_max']);
                $statement->bindValue(9, $row['active'], PDO::PARAM_INT);
                $agents = $row['agents'] === [] ? null : json_encode($row['agents'], JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $statement->bindValue(10, $agents, $agents === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $statement->execute();
            }
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
        delete_old_activity($uuid, $now);
    }
}

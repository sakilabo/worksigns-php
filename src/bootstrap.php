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

// The settings of the server that are not in the repository, in config.php made from config.php.sample.
if (is_file(ROOT_DIR . '/config.php')) require_once ROOT_DIR . '/config.php';

// The keys of the Turnstile widget of Cloudflare on the forms that send the login URL by mail, of config.php.
// Without either of them Turnstile is not used: the forms have no widget and send the mail without the verification.
if (!defined('TURNSTILE_SITE_KEY')) define('TURNSTILE_SITE_KEY', '');
if (!defined('TURNSTILE_SECRET_KEY')) define('TURNSTILE_SECRET_KEY', '');
define('TURNSTILE_ENABLED', TURNSTILE_SITE_KEY !== '' && TURNSTILE_SECRET_KEY !== '');

// The options of session_start(). The session files are kept apart,
// a shared directory is cleaned with the shortest lifetime of its users.
// The expired session files are deleted by the garbage collection of one in 50 session_start().
const SESSION_OPTIONS = [
    'save_path' => DATA_DIR . '/sessions',
    'gc_maxlifetime' => LOGIN_SECONDS,
    'gc_divisor' => 50,
    'cookie_lifetime' => LOGIN_SECONDS,
    'cookie_path' => '/',
    'cookie_secure' => true,
    'cookie_samesite' => 'Lax',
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
    setcookie(session_name(), session_id(), ['expires' => $now + LOGIN_SECONDS, 'path' => '/', 'secure' => true, 'samesite' => 'Lax']);
    setcookie('uuid', $uuid, ['expires' => $now + LOGIN_SECONDS, 'path' => '/', 'secure' => true, 'samesite' => 'Lax']);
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

// Whether Cloudflare accepts the token of the Turnstile widget (the field cf-turnstile-response of the form), always true when Turnstile is not used.
// The request carries the address of the client of CF-Connecting-IP, the client of the site behind Cloudflare.
function turnstile_verified(string $token): bool
{
    if (!TURNSTILE_ENABLED) return true;
    if ($token === '') return false;
    $fields = ['secret' => TURNSTILE_SECRET_KEY, 'response' => $token];
    if (isset($_SERVER['HTTP_CF_CONNECTING_IP'])) $fields['remoteip'] = $_SERVER['HTTP_CF_CONNECTING_IP'];
    // The fields as a text are sent as application/x-www-form-urlencoded. The request lasts at most 10 seconds.
    $handle = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($handle, [
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_TIMEOUT => 10,
        CURLOPT_RETURNTRANSFER => true,
    ]);
    $body = curl_exec($handle);
    $result = is_string($body) ? json_decode($body, true) : null;
    return is_array($result) && ($result['success'] ?? false) === true;
}

// Sends the login URL of the code by mail. With the code of an authorization request of OAuth the URL has it in authorize,
// and the login goes on to the request (/authorize?request={code}) instead of /home.
function send_login_url(string $email, string $code, ?string $authorize = null): void
{
    $subject = 'Work Signs login';
    $url = BASE_URL . '/login?' . $code . ($authorize === null ? '' : '&authorize=' . rawurlencode($authorize));
    $body = "Work SignsのログインURLです。有効期限は10分です。\r\n\r\n" . $url . "\r\n";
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

// The default name of a new data source of the login UUID: 新しいデータソース, or with the first number from 2 that no name of its data sources has.
function new_source_name(string $uuid): string
{
    $statement = Database::users()->prepare('SELECT name FROM sources WHERE user_uuid = ? AND name IS NOT NULL');
    $statement->bindValue(1, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    $names = array_flip($statement->fetchAll(PDO::FETCH_COLUMN));
    $name = '新しいデータソース';
    for ($number = 2; isset($names[$name]); $number++) $name = '新しいデータソース ' . $number;
    return $name;
}

// The name of a data source: the text without the spaces around it, at most 100 characters, or null without a name.
// Throws InvalidArgumentException for a text that is not UTF-8.
function source_name(?string $name): ?string
{
    $name = trim((string)$name);
    if (preg_match('//u', $name) !== 1) throw new InvalidArgumentException('データソースの名前を確認してください。');
    return $name === '' ? null : mb_substr($name, 0, 100);
}

// Issues a data source UUID for the login UUID, with the name.
function create_source(string $uuid, ?string $name = null): string
{
    $source = new_uuid();
    $statement = Database::users()->prepare('INSERT INTO sources(source_id, user_uuid, created_at, name) VALUES(?, ?, ?, ?)');
    $statement->bindValue(1, uuid_bytes($source), PDO::PARAM_LOB);
    $statement->bindValue(2, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->bindValue(3, date(DATE_ATOM));
    $name = source_name($name);
    $statement->bindValue(4, $name, $name === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->execute();
    return $source;
}

// The latest host name that the data source of the login UUID has sent, or null when it has sent none.
function source_host_name(string $uuid, string $source): ?string
{
    $statement = Database::activity($uuid)->prepare('SELECT host_name FROM activity WHERE source_id = ? AND host_name IS NOT NULL ORDER BY datetime DESC LIMIT 1');
    $statement->bindValue(1, uuid_bytes($source), PDO::PARAM_LOB);
    $statement->execute();
    $host = $statement->fetchColumn();
    return $host === false ? null : $host;
}

// Renames the data source of the login UUID. The name can be changed until the data source sends a host name.
// Returns false when the login UUID has no such data source or the data source has sent a host name.
function set_source_name(string $uuid, string $source, ?string $name): bool
{
    $name = source_name($name);
    if (!is_uuid($source) || source_host_name($uuid, $source) !== null) return false;
    $statement = Database::users()->prepare('UPDATE sources SET name = ? WHERE source_id = ? AND user_uuid = ?');
    $statement->bindValue(1, $name, $name === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->bindValue(2, uuid_bytes($source), PDO::PARAM_LOB);
    $statement->bindValue(3, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    return $statement->rowCount() === 1;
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
// the time of its latest activity (null without the activity) and its name: the latest host name that it has sent, or else the name given when it was issued.
// The name can be edited until a host name is sent. The index activity_source finds the rows of a data source.
function user_sources(string $uuid): array
{
    $statement = Database::users()->prepare('SELECT source_id, created_at, enabled, name FROM sources WHERE user_uuid = ? ORDER BY created_at, source_id');
    $statement->bindValue(1, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    $rows = $statement->fetchAll();
    $latest = Database::activity($uuid)->prepare('SELECT max(datetime) FROM activity WHERE source_id = ?');
    $timeZone = new DateTimeZone(date_default_timezone_get());
    $sources = [];
    foreach ($rows as $row) {
        $latest->bindValue(1, $row['source_id'], PDO::PARAM_LOB);
        $latest->execute();
        $datetime = $latest->fetchColumn();
        $latest->closeCursor();
        $source = uuid_text($row['source_id']);
        $host = source_host_name($uuid, $source);
        $sources[] = [
            'source_id' => $source,
            'name' => $host ?? $row['name'],
            'name_editable' => $host === null,
            'created_at' => (new DateTimeImmutable($row['created_at']))->setTimezone($timeZone)->format(DATE_ATOM),
            'last_sent_at' => $datetime === null || $datetime === false ? null : DateTimeImmutable::createFromFormat('!YmdHis', (string)$datetime, $timeZone)->format(DATE_ATOM),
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
            'agents' => [],
        ];
    }

    // The rows of all data sources of the login UUID in the period.
    // activeCount is the number of active minutes. A minute that is active on several data sources counts once.
    $activeMinutes = [];
    $statement = Database::activity($uuid)->prepare(
        'SELECT datetime, active, key_samples, other_samples, agents FROM activity WHERE datetime BETWEEN ? AND ?'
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
        // agents of a block are the names of the agents with activity in it, in the order they first appear.
        $agents = $row['agents'] === null ? [] : json_decode($row['agents'], true, 2, JSON_THROW_ON_ERROR);
        foreach ($agents as $name => $value) {
            $name = (string)$name;
            if (agent_active($value) && !in_array($name, $buckets[$start]['agents'], true)) $buckets[$start]['agents'][] = $name;
        }
        $buckets[$start]['keySamples'] += (int)$row['key_samples'];
        $buckets[$start]['otherSamples'] += (int)$row['other_samples'];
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

// The columns of the records of the activity that are exported and read with MCP.
const ACTIVITY_RECORD_COLUMNS = 'datetime, source_id, host_name, key_samples, other_samples, cpu_max, memory_max, storage_max, active, agents';

// A record of the activity as it is exported: datetime is ISO 8601 with the offset of the time zone of the server,
// source_id is the text of the UUID and agents is the JSON object or null.
function activity_record(array $row): array
{
    $row['datetime'] = DateTimeImmutable::createFromFormat('!YmdHis', (string)$row['datetime'], new DateTimeZone(date_default_timezone_get()))->format(DATE_ATOM);
    $row['source_id'] = uuid_text($row['source_id']);
    $row['agents'] = $row['agents'] === null ? null : json_decode($row['agents'], false, 2, JSON_THROW_ON_ERROR);
    return $row;
}

// Prints all the activity of the login UUID as JSON Lines, a record on a line in the order of the time.
function print_activity_jsonl(string $uuid): void
{
    $statement = Database::activity($uuid)->query('SELECT ' . ACTIVITY_RECORD_COLUMNS . ' FROM activity ORDER BY datetime, source_id');
    foreach ($statement as $row) {
        echo json_encode(activity_record($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "
";
    }
}

// The answer of the API GET /v1/activity?{UUID}: the start time, the hours, the minutes of a block and the active minutes of each block,
// or with $detail the summary of activity_summary(). Throws InvalidArgumentException for invalid hours and blocks.
function activity_api(string $uuid, int $hours, int $blocksPerHour, bool $detail): array
{
    $summary = activity_summary($uuid, $hours, $blocksPerHour);
    if ($detail) return $summary;
    return [
        'startAt' => $summary['startAt'],
        'hours' => $summary['hours'],
        'bucketMinutes' => $summary['bucketMinutes'],
        'activity' => array_column($summary['buckets'], 'activeCount'),
    ];
}

// Deletes the account of the login UUID with its access tokens, its data sources and its data/{UUID}.sqlite.
function delete_account(string $uuid): void
{
    $db = Database::users();
    $db->beginTransaction();
    try {
        foreach (['DELETE FROM access_tokens WHERE user_uuid = ?', 'DELETE FROM sources WHERE user_uuid = ?', 'DELETE FROM users WHERE uuid = ?'] as $sql) {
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

// Adds the activities of the agent at the times (Unix times, now without them) to the data source of the login UUID, for add_activity of MCP:
// for each time, the value of the agent in agents of its minute is increased by 1 (true is 1, false and null are 0), so the times of the same minute add up.
// active is 1 and the host name is written when it is given. The other columns of a new record are null.
// Returns the data source and the recorded minutes in ISO 8601 with the agents of each minute, in the order of the time.
function add_agent_activity(string $uuid, string $source, string $agent, ?string $host, array $times = [], ?int $now = null): array
{
    $now ??= time();
    $agent = mb_substr(trim($agent), 0, 100);
    $counts = [];
    foreach ($times === [] ? [$now] : $times as $time) {
        $datetime = (int)date('YmdHi00', $time);
        $counts[$datetime] = ($counts[$datetime] ?? 0) + 1;
    }
    ksort($counts);
    $db = Database::activity($uuid);
    $timeZone = new DateTimeZone(date_default_timezone_get());
    $records = [];
    $db->exec('BEGIN IMMEDIATE');
    try {
        $select = $db->prepare('SELECT agents FROM activity WHERE datetime = ? AND source_id = ?');
        $upsert = $db->prepare(
            'INSERT INTO activity(datetime, source_id, host_name, active, agents) VALUES(?, ?, ?, 1, ?) ' .
                'ON CONFLICT(datetime, source_id) DO UPDATE SET host_name = coalesce(excluded.host_name, host_name), active = 1, agents = excluded.agents'
        );
        foreach ($counts as $datetime => $count) {
            $select->bindValue(1, $datetime, PDO::PARAM_INT);
            $select->bindValue(2, uuid_bytes($source), PDO::PARAM_LOB);
            $select->execute();
            $current = $select->fetchColumn();
            $select->closeCursor();
            $agents = $current === false || $current === null ? [] : json_decode($current, true, 2, JSON_THROW_ON_ERROR);
            $value = $agents[$agent] ?? 0;
            $agents[$agent] = (is_bool($value) || $value === null ? (int)$value : $value) + $count;
            $upsert->bindValue(1, $datetime, PDO::PARAM_INT);
            $upsert->bindValue(2, uuid_bytes($source), PDO::PARAM_LOB);
            $upsert->bindValue(3, $host, $host === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $upsert->bindValue(4, json_encode($agents, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $upsert->execute();
            $records[] = [
                'datetime' => DateTimeImmutable::createFromFormat('!YmdHis', (string)$datetime, $timeZone)->format(DATE_ATOM),
                'agents' => (object)$agents,
            ];
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->exec('ROLLBACK');
        throw $error;
    }
    delete_old_activity($uuid, $now);
    return ['source_id' => $source, 'records' => $records];
}

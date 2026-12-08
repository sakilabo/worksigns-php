<?php

declare(strict_types=1);

// The access tokens of MCP: issued with OAuth (src/oauth.php) or by hand on the home page, and managed on the home page.
// A token works while it is enabled and not expired. It lasts one month from the last use, and from the time it is enabled again.
// A token that has not worked for RETENTION_DAYS days is deleted by delete_invalid_access_tokens() of src/cron.php.
require_once __DIR__ . '/oauth.php';

// The name of an access token: the text without the spaces around it, at most 100 characters, or null without a name.
// Throws InvalidArgumentException for a text that is not UTF-8.
function access_token_name(?string $name): ?string
{
    $name = trim((string)$name);
    if (preg_match('//u', $name) !== 1) throw new InvalidArgumentException('アクセストークンの名前を確認してください。');
    return $name === '' ? null : mb_substr($name, 0, 100);
}

// The expiry of an access token: one month from the time.
function access_token_expires_at(int $now): int
{
    return (new DateTimeImmutable('@' . $now))->modify('+1 month')->getTimestamp();
}

// The default name of an access token issued by hand: 新しいアクセストークン, or with the first number from 2 that no name of the tokens of the login UUID has.
function new_access_token_name(string $uuid): string
{
    $statement = Database::users()->prepare('SELECT name FROM access_tokens WHERE user_uuid = ? AND name IS NOT NULL');
    $statement->bindValue(1, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    $names = array_flip($statement->fetchAll(PDO::FETCH_COLUMN));
    $name = '新しいアクセストークン';
    for ($number = 2; isset($names[$name]); $number++) $name = '新しいアクセストークン ' . $number;
    return $name;
}

// Issues an access token of the login UUID by hand with the name (null without one), and returns its ID. A token or an ID that is already in a row is made again.
function issue_access_token(string $uuid, ?string $name, ?int $now = null): string
{
    $now ??= time();
    $statement = Database::users()->prepare(
        'INSERT OR IGNORE INTO access_tokens(token, id, user_uuid, name, created_at, expires_at) VALUES(?, ?, ?, ?, ?, ?)'
    );
    $statement->bindValue(3, uuid_bytes($uuid), PDO::PARAM_LOB);
    $name = access_token_name($name);
    $statement->bindValue(4, $name, $name === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->bindValue(5, date(DATE_ATOM, $now));
    $statement->bindValue(6, access_token_expires_at($now), PDO::PARAM_INT);
    do {
        $id = new_uuid();
        $statement->bindValue(1, new_oauth_value());
        $statement->bindValue(2, uuid_bytes($id), PDO::PARAM_LOB);
        $statement->execute();
    } while ($statement->rowCount() !== 1);
    return $id;
}

// The access token of the bearer token: its ID, its login UUID, its default data source (null without one) and the names of the tools
// that are not allowed. Null when the token is unknown, disabled or expired, or its account is gone. Each use makes the token last one month from now.
function use_access_token(string $token, ?int $now = null): ?array
{
    $now ??= time();
    if ($token === '') return null;
    $db = Database::users();
    $statement = $db->prepare(
        'UPDATE access_tokens SET expires_at = ?, last_used_at = ? WHERE token = ? AND enabled = 1 AND expires_at >= ? AND user_uuid IS NOT NULL'
    );
    $statement->bindValue(1, access_token_expires_at($now), PDO::PARAM_INT);
    $statement->bindValue(2, date(DATE_ATOM, $now));
    $statement->bindValue(3, $token);
    $statement->bindValue(4, $now, PDO::PARAM_INT);
    $statement->execute();
    if ($statement->rowCount() !== 1) return null;
    $statement = $db->prepare(
        'SELECT access_tokens.id, access_tokens.user_uuid, access_tokens.default_source, access_tokens.denied_tools FROM access_tokens ' .
            'JOIN users ON users.uuid = access_tokens.user_uuid WHERE access_tokens.token = ?'
    );
    $statement->execute([$token]);
    $row = $statement->fetch();
    if ($row === false) return null;
    return [
        'id' => uuid_text($row['id']),
        'uuid' => uuid_text($row['user_uuid']),
        'default_source' => $row['default_source'] === null ? null : uuid_text($row['default_source']),
        'denied_tools' => json_decode($row['denied_tools'], true, 2, JSON_THROW_ON_ERROR),
    ];
}

// The time from which the access token of the row has not worked, or null while it works.
// It is the expiry of an expired token, or the time it was disabled when that is earlier.
function access_token_invalid_since(array $row, int $now): ?int
{
    $times = [];
    if ($row['expires_at'] !== null && (int)$row['expires_at'] < $now) $times[] = (int)$row['expires_at'];
    if ((int)$row['enabled'] === 0) $times[] = (int)$row['disabled_at'];
    return $times === [] ? null : min($times);
}

// An access token of a row for the pages: the ID, the name, the client (null for a token issued by hand), the times in ISO 8601 of the time zone
// of the server, whether it works, the default data source and the names of the tools that are not allowed.
// The value of the token is only in a token issued by hand, the client of OAuth has its own.
function access_token_view(array $row, int $now): array
{
    $time = fn(?int $time): ?string => $time === null ? null : date(DATE_ATOM, $time);
    return [
        'id' => uuid_text($row['id']),
        'name' => $row['name'],
        'client_name' => $row['client_id'] === null ? null : $row['client_name'],
        'created_at' => (new DateTimeImmutable($row['created_at']))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format(DATE_ATOM),
        'last_used_at' => $row['last_used_at'] === null ? null : (new DateTimeImmutable($row['last_used_at']))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format(DATE_ATOM),
        'expires_at' => $time($row['expires_at'] === null ? null : (int)$row['expires_at']),
        'enabled' => access_token_invalid_since($row, $now) === null,
        'default_source' => $row['default_source'] === null ? null : uuid_text($row['default_source']),
        'denied_tools' => json_decode($row['denied_tools'], true, 2, JSON_THROW_ON_ERROR),
        'token' => $row['client_id'] === null ? $row['token'] : null,
    ];
}

// The access tokens of the login UUID in the order of issue, as access_token_view() makes them without the values of the tokens.
// The requests of OAuth that are not finished are left out.
function user_access_tokens(string $uuid, ?int $now = null): array
{
    $statement = Database::users()->prepare('SELECT * FROM access_tokens WHERE user_uuid = ? AND expires_at IS NOT NULL ORDER BY created_at, id');
    $statement->bindValue(1, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    // The value of a token is shown on its own page.
    return array_map(fn(array $row): array => array_diff_key(access_token_view($row, $now ?? time()), ['token' => true]), $statement->fetchAll());
}

// The access token of the ID of the login UUID as access_token_view() makes it, or null when the login UUID has no such token.
function find_access_token(string $uuid, string $id, ?int $now = null): ?array
{
    if (!is_uuid($id)) return null;
    $statement = Database::users()->prepare('SELECT * FROM access_tokens WHERE id = ? AND user_uuid = ? AND expires_at IS NOT NULL');
    $statement->bindValue(1, uuid_bytes($id), PDO::PARAM_LOB);
    $statement->bindValue(2, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    $row = $statement->fetch();
    return $row === false ? null : access_token_view($row, $now ?? time());
}

// Updates the columns of the access token of the ID of the login UUID. Returns false when the login UUID has no such token.
function update_access_token(string $uuid, string $id, array $values): bool
{
    if (!is_uuid($id) || $values === []) return false;
    $statement = Database::users()->prepare(
        'UPDATE access_tokens SET ' . implode(', ', array_map(fn(string $column): string => $column . ' = ?', array_keys($values))) .
            ' WHERE id = ? AND user_uuid = ? AND expires_at IS NOT NULL'
    );
    $index = 1;
    foreach ($values as $value) {
        $statement->bindValue($index++, $value, match (true) {
            $value === null => PDO::PARAM_NULL,
            is_int($value) => PDO::PARAM_INT,
            default => PDO::PARAM_STR,
        });
    }
    $statement->bindValue($index++, uuid_bytes($id), PDO::PARAM_LOB);
    $statement->bindValue($index, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    return $statement->rowCount() === 1;
}

function set_access_token_name(string $uuid, string $id, ?string $name): bool
{
    return update_access_token($uuid, $id, ['name' => access_token_name($name)]);
}

// Sets the default data source of the access token, null for none. The data source is one of the login UUID.
function set_access_token_default_source(string $uuid, string $id, ?string $source): bool
{
    if ($source !== null && !in_array(strtolower($source), array_column(user_sources($uuid), 'source_id'), true)) return false;
    if (!is_uuid($id)) return false;
    $statement = Database::users()->prepare('UPDATE access_tokens SET default_source = ? WHERE id = ? AND user_uuid = ? AND expires_at IS NOT NULL');
    $statement->bindValue(1, $source === null ? null : uuid_bytes(strtolower($source)), $source === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
    $statement->bindValue(2, uuid_bytes($id), PDO::PARAM_LOB);
    $statement->bindValue(3, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    return $statement->rowCount() === 1;
}

// Sets the names of the tools that the access token is not allowed to use, of the names of the tools.
function set_access_token_denied_tools(string $uuid, string $id, array $denied, array $tools): bool
{
    $denied = array_values(array_intersect($tools, $denied));
    return update_access_token($uuid, $id, ['denied_tools' => json_encode($denied, JSON_THROW_ON_ERROR)]);
}

// Enables or disables the access token. A token that is enabled lasts one month from now.
function set_access_token_enabled(string $uuid, string $id, bool $enabled, ?int $now = null): bool
{
    $now ??= time();
    return update_access_token($uuid, $id, $enabled
        ? ['enabled' => 1, 'disabled_at' => null, 'expires_at' => access_token_expires_at($now)]
        : ['enabled' => 0, 'disabled_at' => $now]);
}

function delete_access_token(string $uuid, string $id): bool
{
    if (!is_uuid($id)) return false;
    $statement = Database::users()->prepare('DELETE FROM access_tokens WHERE id = ? AND user_uuid = ? AND expires_at IS NOT NULL');
    $statement->bindValue(1, uuid_bytes($id), PDO::PARAM_LOB);
    $statement->bindValue(2, uuid_bytes($uuid), PDO::PARAM_LOB);
    $statement->execute();
    return $statement->rowCount() === 1;
}

// Deletes the access tokens that have not worked for RETENTION_DAYS days, and the requests and the authorization codes of OAuth that expired
// before a token started. Returns the IDs of the deleted access tokens.
function delete_invalid_access_tokens(int $now): array
{
    $expired = (new DateTimeImmutable('@' . $now))->modify('-' . RETENTION_DAYS . ' days')->getTimestamp();
    $db = Database::users();
    $statement = $db->prepare('DELETE FROM access_tokens WHERE expires_at IS NULL AND code_expires_at < ?');
    $statement->bindValue(1, $now, PDO::PARAM_INT);
    $statement->execute();
    $delete = $db->prepare('DELETE FROM access_tokens WHERE token = ?');
    $deleted = [];
    foreach ($db->query('SELECT token, id, expires_at, enabled, disabled_at FROM access_tokens WHERE expires_at IS NOT NULL')->fetchAll() as $row) {
        $since = access_token_invalid_since($row, $now);
        if ($since === null || $since >= $expired) continue;
        $delete->execute([$row['token']]);
        $deleted[] = uuid_text($row['id']);
    }
    return $deleted;
}

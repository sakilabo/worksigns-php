<?php

declare(strict_types=1);

require_once __DIR__ . '/access_tokens.php';

// The MCP server of Work Signs: JSON-RPC messages of the Streamable HTTP transport, answered with JSON.
// The protocol versions are 2026-07-28, where every request carries its protocol version and the client capabilities in _meta,
// and 2025-11-25, which starts with initialize and has the protocol version in the MCP-Protocol-Version header of the requests after it.
// The handling of the protocol is taken from tables-php (src/mcp.php of 12a3426).

const MCP_PROTOCOL_VERSION = '2026-07-28';
const MCP_LEGACY_PROTOCOL_VERSION = '2025-11-25';
// The supported versions, the latest first.
const MCP_PROTOCOL_VERSIONS = [MCP_PROTOCOL_VERSION, MCP_LEGACY_PROTOCOL_VERSION];

// The server in the _meta of every result.
const MCP_SERVER_INFO = ['name' => 'sakilabo-worksigns', 'title' => 'Work Signs', 'version' => '0.6.0'];

// The caching hints of the result of server/discover: the result is not kept, and is the same for every access token.
const MCP_CACHE_HINTS = ['ttlMs' => 0, 'cacheScope' => 'public'];
// The caching hints of the result of tools/list, which depends on the tools that the access token is allowed to use.
const MCP_PRIVATE_CACHE_HINTS = ['ttlMs' => 0, 'cacheScope' => 'private'];

// The most minutes of the activity that a tool reads at once (7 days), and the minutes without the number (1 day).
const MCP_MAX_MINUTES = 10080;
const MCP_DEFAULT_MINUTES = 1440;

const MCP_RESULT_DESCRIPTION = ' Returns JSON in a text content item. On a tool error, isError is true and the text contains the error message.';

// The range of the activity that the tools read: the minutes that end at a time, toward the past.
const MCP_RANGE_PROPERTIES = [
    'at' => [
        'type' => ['string', 'integer'],
        'description' => 'The latest minute to read: a date and time that PHP strtotime() accepts, or a Unix time in seconds. Defaults to now.',
    ],
    'minutes' => [
        'type' => 'integer',
        'minimum' => 1,
        'maximum' => MCP_MAX_MINUTES,
        'description' => 'The number of minutes to read, from at toward the past. One record is one minute. Defaults to 1440 (one day).',
    ],
];

// The tools, with the Japanese labels of the page of the access tokens in label, which is not sent to the clients.
const MCP_TOOLS = [
    [
        'name' => 'add_activity',
        'label' => 'データソースにアクティビティの記録を追加',
        'description' => 'Record an activity of the agent in the default data source of the access token. ' .
            'Give your own agent name, such as codex or claude-code, and at, the date and time when the activity happened, or an array of them. No data source ID is needed. ' .
            'A tool call is not made at the moment of the activity, so give at for the time of the activity: without at, the server records the minute when it receives the call. ' .
            'Each date and time is recorded in its minute as one activity, and the activities of the same agent in the same minute add up, ' .
            'also the ones of other sessions and of the same array, so every session can record its own activities. ' .
            'host_name is optional; when given, it names the data source. Returns the data source and the recorded minutes with the agents of each minute.' . MCP_RESULT_DESCRIPTION,
        'inputSchema' => [
            'type' => 'object',
            'properties' => [
                'agent' => ['type' => 'string', 'description' => 'The name of the agent, such as codex or claude-code.'],
                'host_name' => ['type' => 'string', 'description' => 'Optional host name to record with the activity. Once sent, it names the data source.'],
                'at' => [
                    'anyOf' => [
                        ['type' => ['string', 'integer']],
                        ['type' => 'array', 'items' => ['type' => ['string', 'integer']], 'minItems' => 1],
                    ],
                    'description' => 'The date and time when the activity happened, or an array of the dates and times of the activities: ' .
                        'each is a date and time that PHP strtotime() accepts, or a Unix time in seconds, and is recorded in its minute. ' .
                        'Without at, the time when the server receives the call is used.',
                ],
            ],
            'required' => ['agent'],
        ],
    ],
    [
        'name' => 'save_activity',
        'label' => 'データソースにアクティビティの記録を保存（OTLP）',
        'description' => 'Save metrics in the OTLP/HTTP JSON format of POST https://worksigns.sakilabo.jp/v1/metrics (see https://worksigns.sakilabo.jp/api). ' .
            'The data source is the service.instance.id resource attribute and must be a valid data source ID. ' .
            'A record of the same minute and data source replaces the existing one. Returns the number of saved records.' . MCP_RESULT_DESCRIPTION,
        'inputSchema' => [
            'type' => 'object',
            'properties' => ['resourceMetrics' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'resourceMetrics of an OTLP ExportMetricsServiceRequest in JSON.']],
            'required' => ['resourceMetrics'],
        ],
    ],
    [
        'name' => 'get_source_activity',
        'label' => 'データソースのアクティビティを取得（集計前データ）',
        'description' => 'Read the records of one data source of the authenticated user, one record per minute, newest first. ' .
            'Omit source_id for the default data source of the access token. ' .
            'Each record has datetime, source_id, host_name, key_samples, other_samples, cpu_max, memory_max, storage_max, active and agents. ' .
            'Minutes without a record are left out. For the next page, pass next_at as at.' . MCP_RESULT_DESCRIPTION,
        'inputSchema' => [
            'type' => 'object',
            'properties' => ['source_id' => ['type' => 'string', 'description' => 'The data source ID. Defaults to the default data source of the access token.']] + MCP_RANGE_PROPERTIES,
        ],
    ],
    [
        'name' => 'get_user',
        'label' => 'ユーザー情報を取得',
        'description' => 'Get the authenticated user: the user ID, the email address, whether the activity is public, the URLs of the public page and the activity API, ' .
            'and the data sources with their IDs, names, times and whether each is enabled and is the default data source of the access token.' . MCP_RESULT_DESCRIPTION,
        'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
    ],
    [
        'name' => 'get_user_activity',
        'label' => 'ユーザーのアクティビティを取得（集計前データ）',
        'description' => 'Read the activity of all data sources of the authenticated user, one record per minute, newest first. ' .
            'The records of the data sources in the same minute are added up: key_samples, other_samples and the values of agents are sums, active is 1 when any is active. ' .
            'Minutes without a record are left out. For the next page, pass next_at as at.' . MCP_RESULT_DESCRIPTION,
        'inputSchema' => ['type' => 'object', 'properties' => MCP_RANGE_PROPERTIES],
    ],
    [
        'name' => 'get_activity_graph',
        'label' => 'アクティビティグラフを取得',
        'description' => 'Get the data of the activity graph, the same as GET https://worksigns.sakilabo.jp/v1/activity?{user ID}. ' .
            'Omit user_id for the authenticated user. Another user can be read only when the user has made the activity public.' . MCP_RESULT_DESCRIPTION,
        'inputSchema' => [
            'type' => 'object',
            'properties' => [
                'user_id' => ['type' => 'string', 'description' => 'The user ID. Defaults to the authenticated user.'],
                'hours' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The hours from now toward the past. Defaults to 72.'],
                'blocks_per_hour' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The blocks of an hour, normalized to a divisor of 60. Defaults to 4.'],
                'detail' => ['type' => 'boolean', 'description' => 'Return the details of each block instead of the active minutes.'],
            ],
        ],
    ],
    [
        'name' => 'get_activity_week',
        'label' => '曜日と時間帯のヒートマップを取得',
        'description' => 'Get the data of the heat map of the activity by the day of the week and the time of the day: the active minutes and the counts of 30-minute slots ' .
            'for each day of the week (0 is Sunday) over the 8 weeks up to the latest record. ' .
            'Omit user_id for the authenticated user. Another user can be read only when the user has made the activity public.' . MCP_RESULT_DESCRIPTION,
        'inputSchema' => ['type' => 'object', 'properties' => ['user_id' => ['type' => 'string', 'description' => 'The user ID. Defaults to the authenticated user.']]],
    ],
];

// The names of the tools.
function mcp_tool_names(): array
{
    return array_column(MCP_TOOLS, 'name');
}

// The tools that the access token is allowed to use, without the labels.
function mcp_tools(array $token): array
{
    $tools = [];
    foreach (MCP_TOOLS as $tool) {
        if (!in_array($tool['name'], $token['denied_tools'], true)) $tools[] = array_diff_key($tool, ['label' => true]);
    }
    return $tools;
}

// The HTTP status and the response of a JSON-RPC message of the access token on the Streamable HTTP transport, null for no content.
// $headers has the values of the headers MCP-Protocol-Version (version), Mcp-Method (method) and Mcp-Name (name), null without them.
// initialize with its required parameters is answered by mcp_initialize(). A request with the MCP-Protocol-Version header of 2025-11-25, the version that initialize
// has chosen, is a request of 2025-11-25, and with another version in _meta it is invalid. Another request is checked in the order of 2026-07-28:
// the required fields of _meta, the headers, the protocol version, the method.
function mcp_http(array $token, mixed $message, array $headers): array
{
    $id = is_array($message) ? ($message['id'] ?? null) : null;
    if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || !is_string($message['method'] ?? null)) {
        return [400, mcp_error(is_string($id) || is_int($id) ? $id : null, -32600, 'Invalid Request')];
    }
    // A notification is accepted, unless its MCP-Protocol-Version header names an unsupported version (2025-11-25: 400).
    // The core protocol of 2026-07-28 defines no notification from the client on this transport.
    if (!array_key_exists('id', $message)) {
        return $headers['version'] === null || in_array($headers['version'], MCP_PROTOCOL_VERSIONS, true) ? [202, null] : [400, null];
    }
    if (!is_string($id) && !is_int($id)) return [400, mcp_error(null, -32600, 'Invalid Request: the ID must be a string or an integer')];
    $method = $message['method'];
    $params = is_array($message['params'] ?? null) ? $message['params'] : [];
    $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
    $version = $meta['io.modelcontextprotocol/protocolVersion'] ?? null;
    if ($method === 'initialize') {
        // The parameters that InitializeRequest of 2025-11-25 requires, and no other version in _meta.
        if (!is_string($params['protocolVersion'] ?? null) || !is_array($params['capabilities'] ?? null) || !is_array($params['clientInfo'] ?? null)) {
            return [400, mcp_error($id, -32602, 'Invalid params: initialize needs protocolVersion, capabilities and clientInfo')];
        }
        if ($version !== null && $version !== $params['protocolVersion']) {
            return [400, mcp_error($id, -32602, 'Invalid params: the protocolVersion of initialize does not match the version in _meta')];
        }
        return [200, mcp_initialize($id, $params)];
    }
    if ($headers['version'] === MCP_LEGACY_PROTOCOL_VERSION) {
        // The version in _meta is not another version than the one of initialize.
        if ($version !== null && $version !== MCP_LEGACY_PROTOCOL_VERSION) {
            return [400, mcp_error($id, -32020, 'Header mismatch: MCP-Protocol-Version header value \'' . MCP_LEGACY_PROTOCOL_VERSION .
                '\' does not match body value \'' . (is_string($version) ? $version : json_encode($version)) . '\'')];
        }
        return [200, mcp_response($token, $id, $method, $params, false)];
    }
    if (!is_string($version) || !is_array($meta['io.modelcontextprotocol/clientCapabilities'] ?? null)) {
        return [400, mcp_error($id, -32602, 'Invalid params: _meta needs io.modelcontextprotocol/protocolVersion and ' .
            'io.modelcontextprotocol/clientCapabilities. Supported protocol versions: ' . implode(', ', MCP_PROTOCOL_VERSIONS))];
    }
    $name = $params['name'] ?? null;
    $mismatch = match (true) {
        $headers['version'] === null => 'Header mismatch: MCP-Protocol-Version header is missing',
        $headers['version'] !== $version => "Header mismatch: MCP-Protocol-Version header value '{$headers['version']}' does not match body value '{$version}'",
        $headers['method'] === null => 'Header mismatch: Mcp-Method header is missing',
        $headers['method'] !== $method => "Header mismatch: Mcp-Method header value '{$headers['method']}' does not match body value '{$method}'",
        $method === 'tools/call' && $headers['name'] === null => 'Header mismatch: Mcp-Name header is missing',
        $method === 'tools/call' && mcp_header_value($headers['name']) !== $name => "Header mismatch: Mcp-Name header value does not match body value",
        default => null,
    };
    if ($mismatch !== null) return [400, mcp_error($id, -32020, $mismatch)];
    if ($version !== MCP_PROTOCOL_VERSION) {
        $error = mcp_error($id, -32022, 'Unsupported protocol version');
        $error['error']['data'] = ['supported' => MCP_PROTOCOL_VERSIONS, 'requested' => $version];
        return [400, $error];
    }
    $response = mcp_response($token, $id, $method, $params, true);
    return [($response['error']['code'] ?? null) === -32601 ? 404 : 200, $response];
}

// The result of initialize, the parameters checked by mcp_http(): the requested protocol version when it is supported,
// or else the version of initialize (2025-11-25), since initialize selects the semantics of that version for the session.
function mcp_initialize(string|int $id, array $params): array
{
    return mcp_result($id, [
        'protocolVersion' => in_array($params['protocolVersion'], MCP_PROTOCOL_VERSIONS, true) ? $params['protocolVersion'] : MCP_LEGACY_PROTOCOL_VERSION,
        'capabilities' => ['tools' => ['listChanged' => false]],
        'serverInfo' => MCP_SERVER_INFO,
    ], false);
}

// The value of a header that may be encoded as =?base64?{the Base64 of the UTF-8}?=. Null for an invalid encoding.
function mcp_header_value(string $value): ?string
{
    if (preg_match('/^=\?base64\?(.*)\?=$/s', $value, $match) !== 1) return $value;
    $decoded = base64_decode($match[1], true);
    return $decoded === false ? null : $decoded;
}

// The response to the JSON-RPC request of the access token, the method and the parameters checked by mcp_http().
// $modern is true for 2026-07-28, false for 2025-11-25 (ping, no server/discover, no caching hints).
function mcp_response(array $token, string|int $id, string $method, array $params, bool $modern): array
{
    switch ($method) {
        case 'server/discover':
            if (!$modern) return mcp_error($id, -32601, 'Method not found');
            return mcp_result($id, [
                'supportedVersions' => MCP_PROTOCOL_VERSIONS,
                'capabilities' => ['tools' => ['listChanged' => false]],
            ] + MCP_CACHE_HINTS);
        case 'ping':
            if ($modern) return mcp_error($id, -32601, 'Method not found');
            return mcp_result($id, [], false);
        case 'tools/list':
            // The tools that the access token is allowed to use. The list depends on the token.
            return mcp_result($id, ['tools' => mcp_tools($token)] + ($modern ? MCP_PRIVATE_CACHE_HINTS : []), $modern);
        case 'tools/call':
            $name = $params['name'] ?? null;
            if (!in_array($name, array_column(mcp_tools($token), 'name'), true)) return mcp_error($id, -32602, 'Unknown tool');
            $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            try {
                $data = mcp_call_tool($token, $name, $arguments);
                return mcp_result($id, [
                    'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE)]],
                ], $modern);
            } catch (InvalidArgumentException $error) {
                return mcp_result($id, ['content' => [['type' => 'text', 'text' => $error->getMessage()]], 'isError' => true], $modern);
            }
        default:
            return mcp_error($id, -32601, 'Method not found');
    }
}

// A result. With $modern (2026-07-28) the result has the type complete and the server in _meta, without it the result is as it is.
function mcp_result(string|int $id, array $result, bool $modern = true): array
{
    if ($modern) $result = ['resultType' => 'complete'] + $result + ['_meta' => ['io.modelcontextprotocol/serverInfo' => MCP_SERVER_INFO]];
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new stdClass() : $result];
}

function mcp_error(mixed $id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

// Runs the tool. An error for the client throws InvalidArgumentException with the message.
function mcp_call_tool(array $token, string $name, array $arguments, ?int $now = null): array
{
    $now ??= time();
    $uuid = $token['uuid'];
    switch ($name) {
        case 'add_activity':
            $agent = $arguments['agent'] ?? null;
            $host = $arguments['host_name'] ?? null;
            if (!is_string($agent) || trim($agent) === '' || preg_match('//u', $agent) !== 1) throw new InvalidArgumentException('agent はエージェントの名前の文字列で指定してください。');
            if ($host !== null && (!is_string($host) || preg_match('//u', $host) !== 1)) throw new InvalidArgumentException('host_name は文字列で指定してください。');
            $source = $token['default_source'];
            if ($source === null || source_user($source) !== $uuid) {
                throw new InvalidArgumentException('アクセストークンのデフォルトのデータソースが設定されていないか、無効です。');
            }
            // at is a date and time or an array of them.
            $at = $arguments['at'] ?? null;
            $times = is_array($at) ? array_map(fn(mixed $time): int => mcp_time($time ?? false, $now), array_values($at)) : [mcp_time($at, $now)];
            if ($times === []) throw new InvalidArgumentException('at の配列が空です。');
            return add_agent_activity($uuid, $source, $agent, $host === '' ? null : $host, $times, $now);
        case 'save_activity':
            $rows = Otlp::decode(json_encode(['resourceMetrics' => $arguments['resourceMetrics'] ?? null], JSON_THROW_ON_ERROR), 'application/json');
            save_activity($rows, $now);
            return ['saved' => count($rows)];
        case 'get_source_activity':
            $source = $arguments['source_id'] ?? $token['default_source'];
            if (!is_string($source) || !in_array(strtolower($source), array_column(user_sources($uuid), 'source_id'), true)) {
                throw new InvalidArgumentException(isset($arguments['source_id']) ? 'データソースが見つかりません。' : 'source_id を指定してください。アクセストークンにデフォルトのデータソースがありません。');
            }
            return mcp_source_activity($uuid, strtolower($source), mcp_range($arguments, $now));
        case 'get_user':
            $user = find_user($uuid);
            $sources = [];
            foreach (user_sources($uuid) as $source) {
                $sources[] = [
                    'source_id' => $source['source_id'],
                    'name' => $source['name'],
                    'created_at' => $source['created_at'],
                    'last_sent_at' => $source['last_sent_at'],
                    'enabled' => $source['enabled'],
                    'default' => $source['source_id'] === $token['default_source'],
                ];
            }
            return [
                'user_id' => $uuid,
                'email' => $user['email'],
                'activity_public' => (int)$user['activity_public'] === 1,
                'public_page_url' => BASE_URL . '/activity?' . $uuid,
                'activity_api_url' => BASE_URL . '/v1/activity?' . $uuid,
                'sources' => $sources,
            ];
        case 'get_user_activity':
            return mcp_user_activity($uuid, mcp_range($arguments, $now));
        case 'get_activity_graph':
            $hours = $arguments['hours'] ?? 72;
            $blocks = $arguments['blocks_per_hour'] ?? 4;
            if (!is_int($hours) || $hours < 1 || !is_int($blocks) || $blocks < 1) throw new InvalidArgumentException('hours と blocks_per_hour は1以上の整数で指定してください。');
            return activity_api(mcp_readable_user($uuid, $arguments), $hours, blocks_per_hour($blocks), ($arguments['detail'] ?? false) === true);
        case 'get_activity_week':
            return activity_week_summary(mcp_readable_user($uuid, $arguments));
    }
    throw new InvalidArgumentException('ツールが見つかりません。');
}

// The user whose graphs a tool reads: the authenticated user without user_id, or the user of user_id who has made the activity public.
function mcp_readable_user(string $uuid, array $arguments): string
{
    $requested = $arguments['user_id'] ?? null;
    if ($requested === null) return $uuid;
    $user = is_string($requested) && is_uuid($requested) ? find_user(strtolower($requested)) : null;
    if ($user === null || ($user['uuid'] !== $uuid && (int)$user['activity_public'] !== 1)) {
        throw new InvalidArgumentException('ユーザーが見つからないか、アクティビティが公開されていません。');
    }
    return $user['uuid'];
}

// The Unix time of the argument at: a date and time that strtotime() accepts, or a Unix time in seconds as a number or a text. Now without it.
function mcp_time(mixed $at, int $now): int
{
    $at ??= $now;
    if (is_string($at) && preg_match('/^-?\d+$/', $at) === 1) $at = (int)$at;
    if (is_string($at)) $at = strtotime($at, $now);
    if (!is_int($at)) throw new InvalidArgumentException('at は日時の文字列か Unix 時刻で指定してください。');
    return $at;
}

// The range of the minutes of the arguments at and minutes: the first and the last minute as Unix times, the latest one first in the reading.
function mcp_range(array $arguments, int $now): array
{
    $at = mcp_time($arguments['at'] ?? null, $now);
    $minutes = $arguments['minutes'] ?? MCP_DEFAULT_MINUTES;
    if (!is_int($minutes) || $minutes < 1 || $minutes > MCP_MAX_MINUTES) {
        throw new InvalidArgumentException('minutes は1から' . MCP_MAX_MINUTES . 'までの整数で指定してください。');
    }
    $last = intdiv($at, 60) * 60 - ($at < 0 && $at % 60 !== 0 ? 60 : 0);
    return ['first' => $last - ($minutes - 1) * 60, 'last' => $last, 'minutes' => $minutes];
}

// The result of a reading of the range: the range in ISO 8601, at of the next page, and the records.
function mcp_range_result(array $range, array $records): array
{
    return [
        'from' => date(DATE_ATOM, $range['first']),
        'to' => date(DATE_ATOM, $range['last']),
        'minutes' => $range['minutes'],
        'next_at' => date(DATE_ATOM, $range['first'] - 60),
        'records' => $records,
    ];
}

// The records of the data source of the login UUID in the range, newest first, as they are exported.
function mcp_source_activity(string $uuid, string $source, array $range): array
{
    if (!is_file(DATA_DIR . '/' . $uuid . '.sqlite')) return mcp_range_result($range, []);
    $statement = Database::activity($uuid)->prepare(
        'SELECT ' . ACTIVITY_RECORD_COLUMNS . ' FROM activity WHERE source_id = ? AND datetime BETWEEN ? AND ? ORDER BY datetime DESC'
    );
    $statement->bindValue(1, uuid_bytes($source), PDO::PARAM_LOB);
    $statement->bindValue(2, (int)date('YmdHis', $range['first']), PDO::PARAM_INT);
    $statement->bindValue(3, (int)date('YmdHis', $range['last']) + 59, PDO::PARAM_INT);
    $statement->execute();
    return mcp_range_result($range, array_map('activity_record', $statement->fetchAll()));
}

// The activity of all data sources of the login UUID in the range, a record per minute, newest first. The numbers of the records of a minute are added up:
// key_samples and other_samples (null when no record has them), active (1 when any is active) and the values of each agent of agents
// (true is 1, false and null are 0; null when no record has agents). The utilizations are left out.
function mcp_user_activity(string $uuid, array $range): array
{
    if (!is_file(DATA_DIR . '/' . $uuid . '.sqlite')) return mcp_range_result($range, []);
    $statement = Database::activity($uuid)->prepare(
        'SELECT datetime, key_samples, other_samples, active, agents FROM activity WHERE datetime BETWEEN ? AND ? ORDER BY datetime DESC'
    );
    $statement->bindValue(1, (int)date('YmdHis', $range['first']), PDO::PARAM_INT);
    $statement->bindValue(2, (int)date('YmdHis', $range['last']) + 59, PDO::PARAM_INT);
    $statement->execute();
    $minutes = [];
    foreach ($statement as $row) {
        $minute = $minutes[$row['datetime']] ?? ['datetime' => (int)$row['datetime'], 'key_samples' => null, 'other_samples' => null, 'active' => 0, 'agents' => null];
        foreach (['key_samples', 'other_samples'] as $column) {
            if ($row[$column] !== null) $minute[$column] = ($minute[$column] ?? 0) + (int)$row[$column];
        }
        $minute['active'] = max($minute['active'], (int)$row['active']);
        if ($row['agents'] !== null) {
            $minute['agents'] ??= [];
            foreach (json_decode($row['agents'], true, 2, JSON_THROW_ON_ERROR) as $agent => $value) {
                $number = is_bool($value) || $value === null ? (int)$value : $value;
                $minute['agents'][(string)$agent] = ($minute['agents'][(string)$agent] ?? 0) + $number;
            }
        }
        $minutes[$row['datetime']] = $minute;
    }
    $timeZone = new DateTimeZone(date_default_timezone_get());
    $records = [];
    foreach ($minutes as $minute) {
        $minute['datetime'] = DateTimeImmutable::createFromFormat('!YmdHis', (string)$minute['datetime'], $timeZone)->format(DATE_ATOM);
        if ($minute['agents'] !== null) $minute['agents'] = (object)$minute['agents'];
        $records[] = $minute;
    }
    return mcp_range_result($range, $records);
}

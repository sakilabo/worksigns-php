<?php

declare(strict_types=1);

// The output is buffered, confirm_login() sets cookies and they must come before the output.
ob_start();

$testData = sys_get_temp_dir() . '/worksigns-server-' . bin2hex(random_bytes(6));
mkdir($testData, 0777, true);
define('DATA_DIR', $testData);
define('ROOT_DIR', dirname(__DIR__));
require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/mcp.php';

function check(bool $condition, string $name): void
{
    if (!$condition) throw new RuntimeException('Failed: ' . $name);
    echo "OK $name\n";
}

function payload(string $source, ?string $host, string $nano, ?int $keys, ?int $others, ?float $cpu, ?int $codex = null, ?int $claude = null, array $agents = []): string
{
    $attributes = [['key' => 'service.instance.id', 'value' => ['stringValue' => $source]]];
    if ($host !== null) $attributes[] = ['key' => 'host.name', 'value' => ['stringValue' => $host]];
    $metrics = [];
    if ($keys !== null) $metrics[] = ['name' => 'worksigns.input.keyboard.samples', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $keys]]]];
    if ($others !== null) $metrics[] = ['name' => 'worksigns.input.other.samples', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $others]]]];
    if ($cpu !== null) $metrics[] = ['name' => 'worksigns.cpu.utilization.max', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $cpu]]]];
    if ($codex !== null) $metrics[] = ['name' => 'worksigns.codex.active', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $codex]]]];
    if ($claude !== null) $metrics[] = ['name' => 'worksigns.claude.active', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $claude]]]];
    if ($agents !== []) {
        $points = [];
        foreach ($agents as $name => $active) {
            $points[] = ['timeUnixNano' => $nano, 'asDouble' => $active, 'attributes' => [['key' => 'agent.name', 'value' => ['stringValue' => $name]]]];
        }
        $metrics[] = ['name' => 'worksigns.agents.active', 'gauge' => ['dataPoints' => $points]];
    }
    return json_encode(['resourceMetrics' => [['resource' => ['attributes' => $attributes], 'scopeMetrics' => [['metrics' => $metrics]]]]], JSON_THROW_ON_ERROR);
}

function rejected(callable $action): bool
{
    try {
        $action();
    } catch (InvalidArgumentException) {
        return true;
    }
    return false;
}

$user = register_email('User@Example.com');
check(is_uuid($user['uuid']) && register_email('user@example.com')['uuid'] === $user['uuid'], 'Login UUID per email');
check(find_user($user['uuid'])['email'] === 'user@example.com' && find_user(new_uuid()) === null, 'Login UUID lookup');
check(Database::users()->query('SELECT typeof(uuid) || length(uuid) FROM users')->fetchColumn() === 'blob16', 'Login UUID is a 16-byte BLOB');
set_activity_public($user['uuid'], true);
check((int)find_user($user['uuid'])['activity_public'] === 1, 'Public setting');
check(turnstile_verified('') === !TURNSTILE_ENABLED, 'A login form without the token of Turnstile is accepted only when Turnstile is not used');

$old = issue_login_code($user['uuid'], 1000);
$code = issue_login_code($user['uuid'], 1000);
check(preg_match('/^[0-9A-Za-z]{20}$/', $code) === 1 && $code !== $old, 'Login code format');
check(use_login_code($old, 1000) === null, 'New login code replaces the old one');
check(use_login_code($code, 1601) === null, 'Expired login code');
check(use_login_code($code, 1600) === $user['uuid'] && use_login_code($code, 1600) === null, 'Login code works once');
check(Database::users()->query('SELECT last_login_at FROM users')->fetchColumn() === date(DATE_ATOM, 1600), 'Last login time');

check(blocks_per_hour(4) === 4 && blocks_per_hour(59) === 30 && blocks_per_hour(7) === 6 && blocks_per_hour(100) === 60 && blocks_per_hour(1) === 1, 'Blocks per hour are a divisor of 60');
check(h('<a href="x">&' . "'") === '&lt;a href=&quot;x&quot;&gt;&amp;&#039;', 'HTML escape');
ob_start();
print_error('<b>');
check(ob_get_clean() === '<section class="card"><p class="message error">&lt;b&gt;</p></section>', 'Error message of a page');
$_SESSION = [];
$_COOKIE = [];
check(confirm_login() === null, 'No login without a session');
$_SESSION['uuid'] = $user['uuid'];
check(confirm_login() === null, 'No login without the UUID cookie');
$_COOKIE['uuid'] = new_uuid();
check(confirm_login() === null, 'No login with another UUID in the cookie');
$_COOKIE['uuid'] = $user['uuid'];
check(confirm_login(2000) === $user['uuid'], 'Login with the same UUID in the session and the cookie');
check(Database::users()->query('SELECT last_login_at FROM users')->fetchColumn() === date(DATE_ATOM, 2000), 'The access with the login records the last login time');
$_SESSION['uuid'] = $_COOKIE['uuid'] = new_uuid();
check(confirm_login() === null, 'No login of an unknown user');
check(Database::activity($user['uuid'])->query("SELECT sql FROM sqlite_master WHERE type = 'index' AND name = 'activity_source'")->fetchColumn() === 'CREATE INDEX activity_source ON activity(source_id, datetime)', 'The index of the data sources');
check(is_dir(DATA_DIR . '/sessions') && SESSION_OPTIONS['save_path'] === DATA_DIR . '/sessions' && SESSION_OPTIONS['cookie_lifetime'] === 864000, 'Session options');

$first = create_source($user['uuid']);
$second = create_source($user['uuid']);
check(is_uuid($first) && $first !== $user['uuid'] && source_user($first) === $user['uuid'] && source_user($second) === $user['uuid'], 'Data source belongs to the login UUID');
check(source_user(new_uuid()) === null && source_user('PC-1') === null, 'Unregistered data source');
check(Database::users()->query('SELECT typeof(source_id) || length(source_id) || typeof(user_uuid) || length(user_uuid) FROM sources')->fetchColumn() === 'blob16blob16', 'Source UUIDs are 16-byte BLOBs');

// The local date and time in the default time zone as the activity keeps it (YmdHis), for the expected values.
$local = fn(string $datetime): int => (int)(new DateTimeImmutable($datetime))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('YmdHis');
$rows = Otlp::decode(payload(strtoupper($first), 'PC-1', '1789605300000000000', 4, 2, 0.125), 'application/json; charset=utf-8');
check(count($rows) === 1, 'JSON row count');
check($rows[0]['source_id'] === $first && $rows[0]['host_name'] === 'PC-1' && $rows[0]['datetime'] === $local('@1789605300'), 'JSON values');
check($rows[0]['key_samples'] === 4 && $rows[0]['other_samples'] === 2 && $rows[0]['cpu_max'] === 0.125, 'JSON metrics');
check($rows[0]['agents'] === [] && !array_key_exists('codex_active', $rows[0]) && $rows[0]['active'] === 1, 'Input without agent metrics');
$agent = Otlp::decode(payload($first, 'PC-1', '1789602000000000000', 0, 0, null, 1, 0), 'application/json')[0];
check($agent['agents'] === ['codex' => 1, 'claude-code' => 0] && $agent['active'] === 1, 'Message to Codex makes the minute active');
$idle = Otlp::decode(payload($first, 'PC-1', '1789602060000000000', 0, 0, null, 0, 0), 'application/json')[0];
check($idle['agents'] === ['codex' => 0, 'claude-code' => 0] && $idle['active'] === 0, 'Minute without input and messages');
check(rejected(fn() => Otlp::decode(str_replace('service.instance.id', 'service.name', payload($first, 'PC-1', '1789605300000000000', 4, 2, null)), 'application/json')), 'Resource without data source ID');

save_activity($rows);
save_activity(Otlp::decode(payload($second, null, '1789605360000000000', 3, 1, 0.25), 'application/json'));
$db = Database::activity($user['uuid']);
check((int)$db->query('SELECT count(*) FROM activity')->fetchColumn() === 2, 'Rows in the file of the login UUID');
check($db->query('SELECT typeof(source_id) || length(source_id) || typeof(datetime) FROM activity')->fetchColumn() === 'blob16integer', 'Activity key types');
save_activity(Otlp::decode(payload($first, 'PC-1', '1789605300000000000', 5, 2, 0.5), 'application/json'));
check($db->query('SELECT count(*) || \':\' || sum(key_samples) FROM activity')->fetchColumn() === '2:8', 'Same minute and data source is overwritten');
check(rejected(fn() => save_activity(Otlp::decode(payload(new_uuid(), 'PC-3', '1789605420000000000', 1, 1, null), 'application/json'))), 'Unknown data source is rejected');
check((int)$db->query('SELECT count(*) FROM activity')->fetchColumn() === 2, 'Rejected request saves nothing');

save_activity(Otlp::decode(payload($first, 'PC-1B', '1789605420000000000', 0, 0, null), 'application/json'));
$sources = user_sources($user['uuid']);
check(count($sources) === 2 && array_column($sources, 'name', 'source_id') == [$first => 'PC-1B', $second => null] && array_column($sources, 'name_editable', 'source_id') == [$first => false, $second => true], 'Latest host name per data source');
$unusedSource = create_source($user['uuid']);
$createdAt = array_column(user_sources($user['uuid']), 'created_at', 'source_id');
check(is_string($createdAt[$unusedSource]) && $createdAt[$unusedSource] === date(DATE_ATOM, strtotime($createdAt[$unusedSource])), 'Issue time per data source');
$lastSent = array_column(user_sources($user['uuid']), 'last_sent_at', 'source_id');
check($lastSent[$first] === date(DATE_ATOM, 1789605420) && $lastSent[$second] === date(DATE_ATOM, 1789605360) && $lastSent[$unusedSource] === null, 'Time of the latest activity per data source');
// The names of the data sources.
$nameUser = register_email('names@example.com')['uuid'];
check(new_source_name($nameUser) === '新しいデータソース', 'The first default name of a data source');
$namedSource = create_source($nameUser, ' 新しいデータソース ');
check(new_source_name($nameUser) === '新しいデータソース 2', 'The default name of a data source has the next number');
$unnamedSource = create_source($nameUser, '  ');
check(array_column(user_sources($nameUser), 'name', 'source_id')[$unnamedSource] === null && new_source_name($nameUser) === '新しいデータソース 2', 'A data source without a name has null');
check(set_source_name($nameUser, $unnamedSource, '') && array_column(user_sources($nameUser), 'name', 'source_id')[$unnamedSource] === null, 'The name of a data source is removed with an empty name');
check(set_source_name($nameUser, $namedSource, '作業用 PC') && array_column(user_sources($nameUser), 'name', 'source_id')[$namedSource] === '作業用 PC', 'A data source is renamed before it sends a host name');
save_activity(Otlp::decode(payload($namedSource, 'PC-NAME', (string)(time() * 1000000000), 1, 0, null), 'application/json'));
$namedRow = array_column(user_sources($nameUser), null, 'source_id')[$namedSource];
check($namedRow['name'] === 'PC-NAME' && $namedRow['name_editable'] === false && !set_source_name($nameUser, $namedSource, '別の名前'), 'The host name replaces the name and the name cannot be changed after it');

$summary = activity_summary($user['uuid'], 1, 4, (new DateTimeImmutable('2026-09-17 09:40:00+09:00'))->getTimestamp());
check(count($summary['buckets']) === 4 && $summary['hours'] === 1 && $summary['timeZone'] === date_default_timezone_get() && $summary['bucketMinutes'] === 15, 'Summary blocks');
$latest = $summary['buckets'][3];
check($latest['keySamples'] === 8 && $latest['otherSamples'] === 3, 'Data sources combined');
check($latest['activeCount'] === 2 && !array_key_exists('active', $latest), 'Active minutes of a block');
check(array_keys($latest) === ['startAt', 'activeCount', 'keySamples', 'otherSamples', 'agents'], 'The items of a block');
check($latest['agents'] === [], 'Summary activity without agent data');
$summary = activity_summary($user['uuid'], 1, 4, (new DateTimeImmutable('2026-09-17 09:35:30+09:00'))->getTimestamp());
check($summary['buckets'][3]['keySamples'] === 5, 'Rows after the end of the period are left out');
save_activity([$agent, $idle]);
check($db->query("SELECT group_concat(active || ':' || agents, ',') FROM activity WHERE datetime < " . $local('2026-09-17 09:00:00+09:00'))->fetchColumn() === '1:{"codex":1,"claude-code":0},0:{"codex":0,"claude-code":0}', 'Agent activity in the JSON column');
check(array_column($db->query('PRAGMA table_info(activity)')->fetchAll(), 'name') === ['datetime', 'source_id', 'host_name', 'key_samples', 'other_samples', 'cpu_max', 'memory_max', 'storage_max', 'active', 'agents'], 'The activity has no columns of Codex and Claude Code');
// A data source that does not record the input sends no input metrics.
$noInput = Otlp::decode(payload($first, 'PC-1', '1789598400000000000', null, null, 0.25, 1), 'application/json');
check($noInput[0]['key_samples'] === null && $noInput[0]['other_samples'] === null && $noInput[0]['active'] === 1, 'Row without input metrics');
save_activity($noInput);
check($db->query('SELECT typeof(key_samples) || typeof(other_samples) || active FROM activity WHERE datetime = ' . $noInput[0]['datetime'])->fetchColumn() === 'nullnull1', 'Row without input metrics is saved');
$summary = activity_summary($user['uuid'], 1, 4, (new DateTimeImmutable('2026-09-17 07:44:00+09:00'))->getTimestamp());
check($summary['buckets'][3]['keySamples'] === 0 && $summary['buckets'][3]['activeCount'] === 1 && $summary['buckets'][3]['agents'] === ['codex'], 'Summary of a row without input metrics');
$summary = activity_summary($user['uuid'], 1, 4, (new DateTimeImmutable('2026-09-17 08:50:00+09:00'))->getTimestamp());
$block = $summary['buckets'][2];
check($block['activeCount'] === 1 && $block['keySamples'] === 0 && $block['agents'] === ['codex'], 'Summary activity from a message');
ob_start();
print_activity_graph($user['uuid'], 1, 4);
$html = ob_get_clean();
check(preg_match('#<script type="application/json" data-activity>(.*?)</script>#s', $html, $matches) === 1 && count(json_decode($matches[1], true)['buckets']) === 4, 'Activity graph holds its data as JSON');
$agentUser = register_email('agents@example.com')['uuid'];
$source = create_source($agentUser);
$agentAt = '1789605300000000000';
$newPayload = payload($source, null, $agentAt, null, null, null, 1, null, ['codex' => 0, 'claude-code' => 0, 'muse' => 1]);
$agentRows = Otlp::decode($newPayload, 'application/json');
check(count($agentRows) === 1 && $agentRows[0]['agents'] === ['codex' => 0, 'claude-code' => 0, 'muse' => 1], 'Several named agents including inactive ones, with priority over legacy metrics');
check($agentRows[0]['active'] === 1, 'An additional agent counts as activity');
check(rejected(fn() => Otlp::decode(str_replace('agent.name', 'other.name', $newPayload), 'application/json')), 'Missing agent.name rejected');
$counted = Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['muse' => 2, 'idle' => 0]), 'application/json');
check($counted[0]['agents'] === ['muse' => 2, 'idle' => 0] && $counted[0]['active'] === 1, 'An agent value of 1 or more is active whatever the number is');
check(rejected(fn() => Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['muse' => -1]), 'application/json')), 'A negative agent value is rejected');
$flags = Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['muse' => true, 'idle' => false]), 'application/json');
check($flags[0]['agents'] === ['muse' => true, 'idle' => false] && $flags[0]['active'] === 1, 'An agent value of true is active');
$flags = Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['idle' => false, 'low' => 0.5]), 'application/json');
check($flags[0]['active'] === 0, 'An agent value of false or less than 1 is not active');
$flags = Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['idle' => null]), 'application/json');
check(count($flags) === 1 && $flags[0]['agents'] === ['idle' => null] && $flags[0]['active'] === 0, 'An agent value of null is kept and is the same as 0');
save_activity($agentRows);
$agentDb = Database::activity($agentUser);
check($agentDb->query('SELECT agents FROM activity')->fetchColumn() === '{"codex":0,"claude-code":0,"muse":1}', 'Names and values saved as JSON');
$agentSummary = activity_summary($agentUser, 1, 1, 1789605301)['buckets'][0];
check($agentSummary['activeCount'] === 1 && $agentSummary['agents'] === ['muse'], 'The names of the active agents of a block');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['muse' => 0]), 'application/json'));
check($agentDb->query('SELECT agents FROM activity')->fetchColumn() === '{"muse":0}', 'Retry replaces the agents of the minute');
$agentSummary = activity_summary($agentUser, 1, 1, 1789605301)['buckets'][0];
check($agentSummary['activeCount'] === 0 && $agentSummary['agents'] === [], 'An inactive agent is not in the names');
save_activity(Otlp::decode(payload($source, null, $agentAt, 0, 0, null), 'application/json'));
check($agentDb->query('SELECT typeof(agents) FROM activity')->fetchColumn() === 'null', 'A minute without agent metrics has no agents');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['123' => 1]), 'application/json'));
check($agentDb->query('SELECT agents FROM activity')->fetchColumn() === '{"123":1}', 'A numeric agent name stays a key of the JSON object');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['codex' => 3, 'claude-code' => 0]), 'application/json'));
$agentSummary = activity_summary($agentUser, 1, 1, 1789605301)['buckets'][0];
check($agentSummary['activeCount'] === 1 && $agentSummary['agents'] === ['codex'], 'An agent value of 1 or more is read as active');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['codex' => false, 'claude-code' => true]), 'application/json'));
check($agentDb->query('SELECT agents FROM activity')->fetchColumn() === '{"codex":false,"claude-code":true}', 'True and false are saved as they are');
$agentSummary = activity_summary($agentUser, 1, 1, 1789605301)['buckets'][0];
check($agentSummary['activeCount'] === 1 && $agentSummary['agents'] === ['claude-code'], 'True and false are read as active and not active');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['codex' => null]), 'application/json'));
$agentSummary = activity_summary($agentUser, 1, 1, 1789605301)['buckets'][0];
check($agentSummary['activeCount'] === 0 && $agentSummary['agents'] === [], 'A null agent value is read as 0');

$protoBytes = static function (int $field, string $body): string {
    $length = strlen($body);
    $size = $length < 128 ? chr($length) : chr(($length & 127) | 128) . chr($length >> 7);
    return chr(($field << 3) | 2) . $size . $body;
};
$attribute = static fn(string $key, string $value): string => $protoBytes(1, $key) . $protoBytes(2, $protoBytes(1, $value));
$resource = $protoBytes(1, $protoBytes(1, $attribute('service.instance.id', $source)));
$point = "\x19" . pack('P', (int)$agentAt) . "\x21" . pack('e', 1.0) . $protoBytes(7, $attribute('agent.name', 'muse'));
$inactivePoint = "\x19" . pack('P', (int)$agentAt) . "\x31" . pack('P', 0) . $protoBytes(7, $attribute('agent.name', 'codex'));
$metric = $protoBytes(1, 'worksigns.agents.active') . $protoBytes(5, $protoBytes(1, $point) . $protoBytes(1, $inactivePoint));
$binary = $protoBytes(1, $resource . $protoBytes(2, $protoBytes(2, $metric)));
$binaryRows = Otlp::decode($binary, 'application/x-protobuf');
check(count($binaryRows) === 1 && $binaryRows[0]['agents'] === ['muse' => 1, 'codex' => 0] && $binaryRows[0]['active'] === 1, 'Protobuf named agents with double and integer activity values');
$weekUser = register_email('week@example.com')['uuid'];
$weekSources = [create_source($weekUser), create_source($weekUser)];
$nano = fn(string $local): string => (new DateTimeImmutable($local, new DateTimeZone(date_default_timezone_get())))->getTimestamp() . '000000000';
// Monday 09:10 on two data sources, Monday 09:40, Tuesday 23:59, and an idle minute on Tuesday 00:00.
save_activity(Otlp::decode(payload($weekSources[0], null, $nano('2026-12-07 09:10'), 1, 0, null), 'application/json'));
save_activity(Otlp::decode(payload($weekSources[1], null, $nano('2026-12-07 09:10'), 0, 1, null), 'application/json'));
save_activity(Otlp::decode(payload($weekSources[0], null, $nano('2026-12-07 09:40'), 1, 0, null), 'application/json'));
save_activity(Otlp::decode(payload($weekSources[0], null, $nano('2026-12-08 23:59'), null, null, null, agents: ['codex' => 1]), 'application/json'));
save_activity(Otlp::decode(payload($weekSources[0], null, $nano('2026-12-08 00:00'), 0, 0, null), 'application/json'));
$week = activity_week_summary($weekUser);
$weekTo = (new DateTimeImmutable('2026-12-09 00:00', new DateTimeZone(date_default_timezone_get())))->getTimestamp();
check($week['from'] === date(DATE_ATOM, $weekTo - 1344 * 3600)
    && $week['to'] === (new DateTimeImmutable('2026-12-09 00:00', new DateTimeZone(date_default_timezone_get())))->format(DATE_ATOM)
    && $week['hours'] === 1344 && $week['slotMinutes'] === 30, 'Week summary period of 1344 hours that ends with the slot of the latest record');
check(count($week['minutes']) === 7 && count($week['minutes'][0]) === 48 && $week['minutes'][1][18] === 1 && $week['minutes'][1][19] === 1 && $week['minutes'][2][47] === 1, 'Week summary slots, a minute on several data sources counts once');
check(array_sum(array_map('array_sum', $week['minutes'])) === 3, 'Week summary counts only active minutes');
// The records start on Monday 09:00, so the slots before it on that Monday are not counted.
check($week['counts'][1][17] === 0 && $week['counts'][1][18] === 1 && $week['counts'][2][47] === 1 && $week['counts'][3][0] === 0 && array_sum(array_map('array_sum', $week['counts'])) === 48 * 2 - 18, 'Week summary counts the slots from the first record');
save_activity(Otlp::decode(payload($weekSources[0], null, $nano('2026-10-11 09:10'), 1, 0, null), 'application/json'));
$week = activity_week_summary($weekUser);
// Each slot is in the period 8 times, unless the offset of the time zone changes in it.
$sameOffset = (new DateTimeImmutable($week['from']))->setTimezone(new DateTimeZone(date_default_timezone_get()))->getOffset() === (new DateTimeImmutable($week['to']))->setTimezone(new DateTimeZone(date_default_timezone_get()))->getOffset();
check($week['minutes'][0][18] === 0 && ($sameOffset ? $week['counts'] === array_fill(0, 7, array_fill(0, 48, 8)) : array_sum(array_map('array_sum', $week['counts'])) === 2688), 'Week summary leaves out the records before the period, each slot is in it 8 times');
$empty = activity_week_summary(register_email('empty@example.com')['uuid']);
check($empty['from'] === null && $empty['counts'] === array_fill(0, 7, array_fill(0, 48, 0)), 'Week summary without records');
ob_start();
print_activity_week($weekUser);
check(preg_match('#<script type="application/json" data-activity-week>(.*?)</script>#s', ob_get_clean(), $matches) === 1 && count(json_decode($matches[1], true)['minutes']) === 7, 'Week heat map holds its data as JSON');
$retentionUser = register_email('retention@example.com')['uuid'];
$retentionSource = create_source($retentionUser);
$retentionNow = (new DateTimeImmutable('2026-12-07 12:00', new DateTimeZone(date_default_timezone_get())))->getTimestamp();
save_activity(Otlp::decode(payload($retentionSource, null, $nano('2026-06-10 11:59'), 1, 0, null), 'application/json'), $retentionNow - 86400);
save_activity(Otlp::decode(payload($retentionSource, null, $nano('2026-06-10 12:00'), 1, 0, null), 'application/json'), $retentionNow - 86400);
$retentionDb = Database::activity($retentionUser);
check((int)$retentionDb->query('SELECT count(*) FROM activity')->fetchColumn() === 2, 'Records within 180 days are kept');
save_activity(Otlp::decode(payload($retentionSource, null, $nano('2026-12-07 11:00'), 1, 0, null), 'application/json'), $retentionNow);
check($retentionDb->query('SELECT group_concat(datetime) FROM activity ORDER BY datetime')->fetchColumn() === $local('2026-06-10 12:00') . ',' . $local('2026-12-07 11:00'), 'The activity older than 180 days is deleted on saving');
$retentionDb = null;
$unowned = strtolower(new_uuid());
touch($testData . '/' . $unowned . '.sqlite');
touch($testData . '/' . $unowned . '.sqlite-journal');
// The script deletes the old activity of all accounts, with or without a login.
$scriptUsers = [];
foreach (['absent' => time() - 86401, 'present' => time() - 3600, 'nologin' => null, 'nofile' => null] as $name => $login) {
    $scriptUsers[$name] = register_email('script-' . $name . '@example.com')['uuid'];
    if ($login !== null) use_login_code(issue_login_code($scriptUsers[$name], $login), $login);
    if ($name === 'nofile') continue;
    $old = time() - 181 * 86400;
    save_activity(Otlp::decode(payload(create_source($scriptUsers[$name]), null, $old . '000000000', 1, 0, null), 'application/json'), $old);
}
// Enabling and disabling the data sources, a disabled data source is invalid.
$switchUser = register_email('switch@example.com')['uuid'];
$switchSources = ['expired' => create_source($switchUser), 'sent' => create_source($switchUser), 'new' => create_source($switchUser), 'enabled' => create_source($switchUser)];
$setIssued = function (string $source, int $time): void {
    $statement = Database::users()->prepare('UPDATE sources SET created_at = ? WHERE source_id = ?');
    $statement->bindValue(1, date(DATE_ATOM, $time));
    $statement->bindValue(2, uuid_bytes($source), PDO::PARAM_LOB);
    $statement->execute();
};
foreach (['expired', 'sent', 'enabled'] as $name) $setIssued($switchSources[$name], time() - 200 * 86400);
$sentAt = time() - 179 * 86400;
save_activity(Otlp::decode(payload($switchSources['sent'], 'PC-OLD', $sentAt . '000000000', 1, 0, null), 'application/json'), $sentAt);
check(!set_source_enabled($user['uuid'], $switchSources['sent'], false) && source_user($switchSources['sent']) === $switchUser, 'A data source of another account is not switched');
check(set_source_enabled($switchUser, $switchSources['sent'], false) && source_user($switchSources['sent']) === null && set_source_enabled($switchUser, $switchSources['sent'], true) && source_user($switchSources['sent']) === $switchUser, 'Disabling and enabling a data source');
foreach (['expired', 'sent', 'new'] as $name) set_source_enabled($switchUser, $switchSources[$name], false);
check(array_column(user_sources($switchUser), 'enabled', 'source_id') == [$switchSources['expired'] => false, $switchSources['sent'] => false, $switchSources['new'] => false, $switchSources['enabled'] => true], 'Enabled data sources');
check(rejected(fn() => save_activity(Otlp::decode(payload($switchSources['new'], 'PC-OFF', (string)(time() * 1000000000), 1, 0, null), 'application/json'))), 'A disabled data source is rejected');
save_activity(Otlp::decode(payload($switchSources['enabled'], 'PC-ON', (string)(time() * 1000000000), 1, 0, null), 'application/json'));
check(Database::activity($switchUser)->query('SELECT group_concat(host_name) FROM activity ORDER BY datetime')->fetchColumn() === 'PC-OLD,PC-ON', 'A rejected data source saves nothing');
$orphanSource = create_source(new_uuid());
check(source_user($orphanSource) === null && rejected(fn() => save_activity(Otlp::decode(payload($orphanSource, 'PC-X', (string)(time() * 1000000000), 1, 0, null), 'application/json'))), 'A data source without its account is rejected');
// The accounts that have never logged in are deleted when their login code has expired, the others after 180 days without a login and data.
$idleUsers = [];
foreach (['idle', 'pending', 'idlefile', 'login', 'sent'] as $name) $idleUsers[$name] = register_email('idle-' . $name . '@example.com')['uuid'];
$idleOld = time() - 200 * 86400;
issue_login_code($idleUsers['idle'], time() - 601);
issue_login_code($idleUsers['pending']);
use_login_code(issue_login_code($idleUsers['idlefile'], $idleOld), $idleOld);
$idleSource = create_source($idleUsers['idlefile']);
save_activity(Otlp::decode(payload($idleSource, null, $idleOld . '000000000', 1, 0, null), 'application/json'), $idleOld);
$idleRecent = time() - 179 * 86400;
use_login_code(issue_login_code($idleUsers['login'], $idleRecent), $idleRecent);
use_login_code(issue_login_code($idleUsers['sent'], $idleOld), $idleOld);
save_activity(Otlp::decode(payload(create_source($idleUsers['sent']), null, $idleRecent . '000000000', 1, 0, null), 'application/json'), $idleRecent);
// The access tokens of the script: one disabled 181 days ago is deleted, one disabled 179 days ago is kept.
$cronTokenUser = register_email('cron-token@example.com')['uuid'];
$cronTokens = ['old' => issue_access_token($cronTokenUser, 'old'), 'recent' => issue_access_token($cronTokenUser, 'recent')];
set_access_token_enabled($cronTokenUser, $cronTokens['old'], false, time() - 181 * 86400);
set_access_token_enabled($cronTokenUser, $cronTokens['recent'], false, time() - 179 * 86400);
// The accounts used after the script wait for their login.
foreach ([$switchUser, $scriptUsers['nologin'], $scriptUsers['nofile'], $cronTokenUser] as $uuid) issue_login_code($uuid);
// The script runs in its own scope, so its variables do not replace the ones of the tests.
ob_start();
(function (): void {
    require dirname(__DIR__) . '/src/cron.php';
})();
$cronOutput = ob_get_clean();
check(find_access_token($cronTokenUser, $cronTokens['old']) === null && find_access_token($cronTokenUser, $cronTokens['recent']) !== null && str_contains($cronOutput, ' deleted the access token ' . $cronTokens['old'] . ', which has not worked for 180 days'), 'An access token that has not worked for 180 days is deleted');
check(str_contains($cronOutput, "deleted {$unowned}.sqlite") && !is_file($testData . '/' . $unowned . '.sqlite') && !is_file($testData . '/' . $unowned . '.sqlite-journal'), 'The sqlite file without an account is deleted');
check(is_file($testData . '/' . strtolower($user['uuid']) . '.sqlite') && is_file($testData . '/users.sqlite'), 'The sqlite files of an account and the users are kept');
$scriptCount = fn(string $name): int => (int)Database::activity($scriptUsers[$name])->query('SELECT count(*) FROM activity')->fetchColumn();
check($scriptCount('absent') === 0 && $scriptCount('nologin') === 0 && $scriptCount('present') === 0 && str_contains($cronOutput, ' records of the activity of ' . $scriptUsers['absent'] . ' ') && str_contains($cronOutput, ' records of the activity of ' . $scriptUsers['nologin'] . ' ') && str_contains($cronOutput, ' records of the activity of ' . $scriptUsers['present'] . ' '), 'The old activity of all accounts is deleted');
check(!is_file($testData . '/' . $scriptUsers['nofile'] . '.sqlite'), 'An account without activity gets no file');
$sourceIds = array_column(user_sources($switchUser), 'source_id');
check(array_values(array_diff(array_values($switchSources), $sourceIds)) === [$switchSources['expired']] && str_contains($cronOutput, ' deleted the disabled data source ' . $switchSources['expired'] . ',') && substr_count($cronOutput, ' deleted the disabled data source ') === 1, 'A disabled data source without data for 180 days is deleted');
check(find_user($idleUsers['idle']) === null && find_user($idleUsers['idlefile']) === null && source_user($idleSource) === null && !is_file($testData . '/' . $idleUsers['idlefile'] . '.sqlite') && find_user($idleUsers['pending']) !== null && find_user($idleUsers['login']) !== null && find_user($idleUsers['sent']) !== null && str_contains($cronOutput, ' deleted the account ' . $idleUsers['idle'] . ', which has never logged in and its login code has expired') && str_contains($cronOutput, ' deleted the account ' . $idleUsers['idlefile'] . ', which has had neither a login nor data for 180 days') && !str_contains($cronOutput, $idleUsers['pending']), 'The accounts that have never logged in with an expired login code, and the accounts without a login and data for 180 days are deleted with their data sources and files');
$sourceRows = Database::users()->prepare('SELECT count(*) FROM sources WHERE user_uuid = ?');
$sourceRows->bindValue(1, uuid_bytes($idleUsers['idlefile']), PDO::PARAM_LOB);
$sourceRows->execute();
check((int)$sourceRows->fetchColumn() === 0, 'The data sources of a deleted account are deleted');
$sourceRows = null;
// The old activity of an account is deleted.
$cronNow = (new DateTimeImmutable('2026-12-07 12:00', new DateTimeZone(date_default_timezone_get())))->getTimestamp();
$cronUser = register_email('cron@example.com')['uuid'];
$cronSource = create_source($cronUser);
foreach (['2026-06-10 11:58', '2026-06-10 11:59', '2026-06-10 12:00'] as $time) {
    save_activity(Otlp::decode(payload($cronSource, null, $nano($time), 1, 0, null), 'application/json'), $nano('2026-06-10 12:00') / 1000000000);
}
check(delete_old_activity($cronUser, $cronNow) === 2 && (int)Database::activity($cronUser)->query('SELECT count(*) FROM activity')->fetchColumn() === 1, 'The activity older than 180 days is deleted');
// The export of all the activity as JSON Lines.
$exportUser = register_email('export@example.com')['uuid'];
$exportSource = create_source($exportUser);
save_activity(Otlp::decode(payload($exportSource, 'PC-東京', $nano('2026-12-07 10:01'), 3, 0, 12.0, 1, 0), 'application/json'));
save_activity(Otlp::decode(payload($exportSource, 'PC-東京', $nano('2026-12-07 10:00'), 0, 0, null), 'application/json'));
ob_start();
print_activity_jsonl($exportUser);
$exportLines = explode("\n", ob_get_clean());
$exportRows = array_map(fn(string $line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), array_slice($exportLines, 0, -1));
check(count($exportLines) === 3 && end($exportLines) === '' && array_column($exportRows, 'datetime') === [date(DATE_ATOM, $nano('2026-12-07 10:00') / 1000000000), date(DATE_ATOM, $nano('2026-12-07 10:01') / 1000000000)], 'The activity is exported a record on a line in the order of the time');
check(array_keys($exportRows[1]) === ['datetime', 'source_id', 'host_name', 'key_samples', 'other_samples', 'cpu_max', 'memory_max', 'storage_max', 'active', 'agents'] && $exportRows[1]['source_id'] === $exportSource && $exportRows[1]['host_name'] === 'PC-東京' && $exportRows[1]['cpu_max'] === 12.0 && $exportRows[1]['agents'] === ['codex' => 1, 'claude-code' => 0] && $exportRows[0]['agents'] === null && str_contains($exportLines[1], '"agents":{"codex":1,"claude-code":0}') && str_contains($exportLines[1], 'PC-東京'), 'The exported record has the columns in use');
// The deletion of an account.
$deleteUser = register_email('delete@example.com')['uuid'];
$deleteSource = create_source($deleteUser);
save_activity(Otlp::decode(payload($deleteSource, null, (string)(time() * 1000000000), 1, 0, null), 'application/json'));
delete_account($deleteUser);
check(find_user($deleteUser) === null && source_user($deleteSource) === null && !is_file($testData . '/' . $deleteUser . '.sqlite') && find_user($exportUser) !== null, 'An account is deleted with its data sources and its file');

// The access tokens issued by hand.
$tokenNow = (new DateTimeImmutable('2026-12-08 10:00:30', new DateTimeZone(date_default_timezone_get())))->getTimestamp();
$tokenUser = register_email('token@example.com')['uuid'];
$tokenSource = create_source($tokenUser, 'MCP');
check(new_access_token_name($tokenUser) === '新しいアクセストークン', 'The first default name of an access token');
$tokenId = issue_access_token($tokenUser, '新しいアクセストークン', $tokenNow);
check(new_access_token_name($tokenUser) === '新しいアクセストークン 2', 'The default name of an access token has the next number');
$tokenView = find_access_token($tokenUser, $tokenId, $tokenNow);
check($tokenView['client_name'] === null && strlen($tokenView['token']) > 20 && $tokenView['enabled'] && $tokenView['denied_tools'] === [] && $tokenView['default_source'] === null && $tokenView['expires_at'] === date(DATE_ATOM, strtotime('+1 month', $tokenNow)), 'An access token issued by hand');
check(!array_key_exists('token', user_access_tokens($tokenUser, $tokenNow)[0]), 'The list of the access tokens has no values of the tokens');
check(find_access_token(register_email('other@example.com')['uuid'], $tokenId) === null, 'An access token of another user is not found');
$bearer = $tokenView['token'];
$later = $tokenNow + 10 * 86400;
$used = use_access_token($bearer, $later);
check($used['uuid'] === $tokenUser && $used['id'] === $tokenId && find_access_token($tokenUser, $tokenId, $later)['expires_at'] === date(DATE_ATOM, strtotime('+1 month', $later)), 'A use makes the access token last one month from the use');
check(use_access_token($bearer, strtotime('+2 months', $later)) === null && !find_access_token($tokenUser, $tokenId, strtotime('+2 months', $later))['enabled'], 'An expired access token does not work');
check(set_access_token_enabled($tokenUser, $tokenId, false, $later) && use_access_token($bearer, $later) === null, 'A disabled access token does not work');
$enabledAt = strtotime('+3 months', $later);
check(set_access_token_enabled($tokenUser, $tokenId, true, $enabledAt) && use_access_token($bearer, $enabledAt) !== null, 'An access token that is enabled again works for one month');
check(set_access_token_name($tokenUser, $tokenId, ' Codex ') && find_access_token($tokenUser, $tokenId)['name'] === 'Codex', 'An access token is renamed');
$unnamedToken = issue_access_token($tokenUser, null);
check(find_access_token($tokenUser, $unnamedToken)['name'] === null && new_access_token_name($tokenUser) === '新しいアクセストークン' && set_access_token_name($tokenUser, $tokenId, '') && find_access_token($tokenUser, $tokenId)['name'] === null && set_access_token_name($tokenUser, $tokenId, 'Codex'), 'An access token without a name has null');
delete_access_token($tokenUser, $unnamedToken);
check(!set_access_token_default_source($tokenUser, $tokenId, $first) && set_access_token_default_source($tokenUser, $tokenId, strtoupper($tokenSource)) && find_access_token($tokenUser, $tokenId)['default_source'] === $tokenSource, 'The default data source is one of the user');
check(set_access_token_denied_tools($tokenUser, $tokenId, ['get_user', 'unknown'], mcp_tool_names()) && find_access_token($tokenUser, $tokenId)['denied_tools'] === ['get_user'], 'The tools that are not allowed are known tools');

// MCP.
$mcpToken = use_access_token($bearer, $enabledAt);
[$status, $response] = mcp_http($mcpToken, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => MCP_PROTOCOL_VERSION, 'io.modelcontextprotocol/clientCapabilities' => []]]], ['version' => MCP_PROTOCOL_VERSION, 'method' => 'tools/list', 'name' => null]);
$listed = array_column($response['result']['tools'] ?? [], 'name');
check($status === 200 && !in_array('get_user', $listed, true) && in_array('add_activity', $listed, true) && !array_key_exists('label', $response['result']['tools'][0]) && $response['result']['cacheScope'] === 'private', 'tools/list leaves out the tools that are not allowed');
[$status, $response] = mcp_http($mcpToken, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'get_user', 'arguments' => [], '_meta' => ['io.modelcontextprotocol/protocolVersion' => MCP_PROTOCOL_VERSION, 'io.modelcontextprotocol/clientCapabilities' => []]]], ['version' => MCP_PROTOCOL_VERSION, 'method' => 'tools/call', 'name' => 'get_user']);
check(($response['error']['code'] ?? null) === -32602, 'A tool that is not allowed cannot be called');
set_access_token_denied_tools($tokenUser, $tokenId, [], mcp_tool_names());
$mcpToken = use_access_token($bearer, $enabledAt);
$addAt = (new DateTimeImmutable('2026-12-08 11:05:40', new DateTimeZone(date_default_timezone_get())))->getTimestamp();
$added = mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex'], $addAt);
mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex'], $addAt + 5);
$added = mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'claude-code', 'host_name' => 'PC-MCP'], $addAt + 10);
check($added['records'][0]['datetime'] === date(DATE_ATOM, $addAt - 40) && json_encode($added['records'][0]['agents']) === '{"codex":2,"claude-code":1}', 'add_activity adds up the agents of the current minute');
mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex'], $addAt + 15);
$addRow = Database::activity($tokenUser)->query('SELECT host_name, active, key_samples FROM activity')->fetch();
check($addRow === ['host_name' => 'PC-MCP', 'active' => 1, 'key_samples' => null], 'add_activity keeps the host name and has no input samples');
save_activity(Otlp::decode(payload($tokenSource, 'PC-MCP', ($addAt - 40) . '000000000', 3, 1, 10.0, null, null, ['codex' => 1]), 'application/json'));
mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex'], $addAt + 19);
check(Database::activity($tokenUser)->query('SELECT agents FROM activity')->fetchColumn() === '{"codex":2}', 'add_activity adds to the record that the API saved');
$noDefault = issue_access_token($tokenUser, 'no default');
$noDefaultToken = use_access_token(find_access_token($tokenUser, $noDefault)['token']);
check(rejected(fn() => mcp_call_tool($noDefaultToken, 'add_activity', ['agent' => 'codex'])), 'add_activity without the default data source is an error');
set_source_enabled($tokenUser, $tokenSource, false);
check(rejected(fn() => mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex'])), 'add_activity with a disabled default data source is an error');
set_source_enabled($tokenUser, $tokenSource, true);
check(rejected(fn() => mcp_call_tool($mcpToken, 'add_activity', ['agent' => ' '])), 'add_activity without the agent is an error');
$earlier = mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex', 'at' => date('Y-m-d H:i:s', $addAt - 3600)], $addAt);
mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex', 'at' => $addAt - 3600 + 15], $addAt);
check($earlier['records'][0]['datetime'] === date(DATE_ATOM, $addAt - 3640) && Database::activity($tokenUser)->query('SELECT agents FROM activity WHERE datetime = ' . date('YmdHi00', $addAt - 3600))->fetchColumn() === '{"codex":2}', 'add_activity with at adds up in the minute of at');
check(rejected(fn() => mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex', 'at' => 'not a time'])), 'add_activity with an invalid at is an error');
$batch = mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'claude-code', 'at' => [$addAt - 7200, date(DATE_ATOM, $addAt - 7200 + 15), $addAt - 7260]], $addAt);
check(array_column($batch['records'], 'datetime') === [date(DATE_ATOM, $addAt - 7300), date(DATE_ATOM, $addAt - 7240)] && json_encode($batch['records'][1]['agents']) === '{"claude-code":2}' && json_encode($batch['records'][0]['agents']) === '{"claude-code":1}', 'add_activity with an array of at records each time in its minute');
$beforeBatch = (int)Database::activity($tokenUser)->query('SELECT count(*) FROM activity')->fetchColumn();
check(rejected(fn() => mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex', 'at' => [$addAt - 9000, 'not a time']], $addAt)) && (int)Database::activity($tokenUser)->query('SELECT count(*) FROM activity')->fetchColumn() === $beforeBatch, 'add_activity with an invalid time in the array records nothing');
check(rejected(fn() => mcp_call_tool($mcpToken, 'add_activity', ['agent' => 'codex', 'at' => []], $addAt)), 'add_activity with an empty array is an error');
// save_activity of MCP is the API.
$otlp = json_decode(payload($tokenSource, 'PC-MCP', ($addAt - 100) . '000000000', 4, 2, 20.0), true);
check(mcp_call_tool($mcpToken, 'save_activity', $otlp) === ['saved' => 1], 'save_activity saves the OTLP JSON');
check(rejected(fn() => mcp_call_tool($mcpToken, 'save_activity', json_decode(payload(new_uuid(), null, $addAt . '000000000', 1, 0, null), true))), 'save_activity rejects an unknown data source');
// The records of a data source and of the user.
$secondSource = create_source($tokenUser, 'second');
save_activity(Otlp::decode(payload($secondSource, null, ($addAt - 40) . '000000000', 2, 5, 90.0, null, null, ['codex' => true, 'claude-code' => null]), 'application/json'));
$read = mcp_call_tool($mcpToken, 'get_source_activity', ['at' => date('Y-m-d H:i:s', $addAt), 'minutes' => 2], $addAt);
check($read['from'] === date(DATE_ATOM, $addAt - 100) && $read['to'] === date(DATE_ATOM, $addAt - 40) && $read['next_at'] === date(DATE_ATOM, $addAt - 160) && array_column($read['records'], 'datetime') === [date(DATE_ATOM, $addAt - 40), date(DATE_ATOM, $addAt - 100)] && $read['records'][0]['source_id'] === $tokenSource, 'get_source_activity reads the default data source newest first');
$read = mcp_call_tool($mcpToken, 'get_source_activity', ['source_id' => $secondSource, 'at' => $addAt, 'minutes' => 1], $addAt);
check(count($read['records']) === 1 && $read['records'][0]['source_id'] === $secondSource, 'get_source_activity reads a data source of the user with a Unix time');
check(rejected(fn() => mcp_call_tool($mcpToken, 'get_source_activity', ['source_id' => $first], $addAt)), 'get_source_activity rejects a data source of another user');
check(rejected(fn() => mcp_call_tool($mcpToken, 'get_source_activity', ['minutes' => MCP_MAX_MINUTES + 1], $addAt)), 'get_source_activity rejects too many minutes');
$read = mcp_call_tool($mcpToken, 'get_user_activity', ['at' => $addAt], $addAt);
check($read['minutes'] === MCP_DEFAULT_MINUTES && count($read['records']) === 5, 'get_user_activity reads one day without minutes');
$sum = $read['records'][0];
check($sum['datetime'] === date(DATE_ATOM, $addAt - 40) && $sum['key_samples'] === 5 && $sum['other_samples'] === 6 && $sum['active'] === 1 && (array)$sum['agents'] == ['codex' => 3, 'claude-code' => 0] && !array_key_exists('cpu_max', $sum), 'get_user_activity adds up the records of a minute');
$userInfo = mcp_call_tool($mcpToken, 'get_user', []);
check($userInfo['user_id'] === $tokenUser && $userInfo['email'] === 'token@example.com' && $userInfo['activity_public'] === false && array_column($userInfo['sources'], 'default', 'source_id') == [$tokenSource => true, $secondSource => false], 'get_user has the user and the data sources');
// The graphs of the user and of another user.
$graph = mcp_call_tool($mcpToken, 'get_activity_graph', ['hours' => 1, 'blocks_per_hour' => 7]);
check($graph['hours'] === 1 && $graph['bucketMinutes'] === 10 && count($graph['activity']) === 6, 'get_activity_graph is the API of the authenticated user');
check(isset(mcp_call_tool($mcpToken, 'get_activity_graph', ['detail' => true])['buckets']) && isset(mcp_call_tool($mcpToken, 'get_activity_week', [])['minutes']), 'get_activity_graph with the details and get_activity_week');
set_activity_public($user['uuid'], false);
check(rejected(fn() => mcp_call_tool($mcpToken, 'get_activity_week', ['user_id' => $user['uuid']])), 'The graphs of another user who has not made them public are not read');
set_activity_public($user['uuid'], true);
check(isset(mcp_call_tool($mcpToken, 'get_activity_week', ['user_id' => strtoupper($user['uuid'])])['counts']), 'The graphs of another user who has made them public are read');
// The JSON-RPC result of a tool and of a tool error.
[$status, $response] = mcp_http($mcpToken, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'get_source_activity', 'arguments' => ['source_id' => $first], '_meta' => ['io.modelcontextprotocol/protocolVersion' => MCP_PROTOCOL_VERSION, 'io.modelcontextprotocol/clientCapabilities' => []]]], ['version' => MCP_PROTOCOL_VERSION, 'method' => 'tools/call', 'name' => 'get_source_activity']);
check($status === 200 && ($response['result']['isError'] ?? false) === true && $response['result']['content'][0]['text'] === 'データソースが見つかりません。', 'A tool error is a result with isError');

// OAuth: the request, the approval and the exchange of the authorization code.
[, $registered] = oauth_register(['client_name' => 'Test client', 'redirect_uris' => ['http://127.0.0.1/callback']]);
$client = oauth_client($registered['client_id']);
$verifier = str_repeat('v', 50);
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$requestCode = start_authorization_request($client, 'http://127.0.0.1:5000/callback', ['response_type' => 'code', 'state' => 's', 'code_challenge' => $challenge], $tokenNow);
$pending = authorization_request($requestCode, $tokenNow);
check($pending['client_name'] === 'Test client' && $pending['redirect_uri'] === 'http://127.0.0.1:5000/callback' && $pending['request']['state'] === 's' && count(user_access_tokens($tokenUser)) === 2, 'An authorization request waits for the approval without a token in the list');
check(authorization_request($requestCode, $tokenNow + OAUTH_REQUEST_SECONDS + 1) === null, 'An authorization request expires');
$oauthSource = create_source($tokenUser, 'OAuth');
$authorizationCode = approve_authorization_request($requestCode, $tokenUser, 'Test client', $oauthSource, $challenge, '', $tokenNow);
check(is_string($authorizationCode) && $authorizationCode !== $requestCode && authorization_request($requestCode, $tokenNow) === null, 'The approval issues another authorization code');
check(exchange_authorization_code($authorizationCode, $registered['client_id'], 'http://127.0.0.1:5000/callback', 'wrong', $tokenNow) === null, 'A wrong code verifier is rejected');
$grant = exchange_authorization_code($authorizationCode, $registered['client_id'], 'http://127.0.0.1:5000/callback', $verifier, $tokenNow);
$oauthToken = use_access_token($grant['token'], $tokenNow);
check($oauthToken['uuid'] === $tokenUser && $oauthToken['default_source'] === $oauthSource, 'The access token of OAuth works with its default data source');
$oauthView = array_values(array_filter(user_access_tokens($tokenUser, $tokenNow), fn(array $token): bool => $token['id'] === $oauthToken['id']))[0];
check($oauthView['client_name'] === 'Test client' && $oauthView['name'] === 'Test client' && find_access_token($tokenUser, $oauthToken['id'])['token'] === null, 'The access token of OAuth is in the list without its value');
check(exchange_authorization_code($authorizationCode, $registered['client_id'], 'http://127.0.0.1:5000/callback', $verifier, $tokenNow) === null && use_access_token($grant['token'], $tokenNow) === null, 'A second exchange of the code revokes the token');
$deniedCode = start_authorization_request($client, 'http://127.0.0.1/callback', [], $tokenNow);
remove_authorization_request($deniedCode);
check(authorization_request($deniedCode, $tokenNow) === null, 'A denied authorization request is removed');
$expiredCode = start_authorization_request($client, 'http://127.0.0.1/callback', [], $tokenNow - OAUTH_REQUEST_SECONDS - 1);
delete_invalid_access_tokens($tokenNow);
$waiting = Database::users()->prepare('SELECT count(*) FROM access_tokens WHERE code = ?');
$waiting->execute([$expiredCode]);
check((int)$waiting->fetchColumn() === 0, 'An expired authorization request is deleted');
$waiting = null;
delete_account($tokenUser);
$tokenRows = Database::users()->prepare('SELECT count(*) FROM access_tokens WHERE user_uuid = ?');
$tokenRows->bindValue(1, uuid_bytes($tokenUser), PDO::PARAM_LOB);
$tokenRows->execute();
$tokenCount = (int)$tokenRows->fetchColumn();
$tokenRows = null;
check($tokenCount === 0 && use_access_token($bearer) === null, 'The access tokens of a deleted account are deleted');
$agentDb = null;
$db = null;

$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testData, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($iterator as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
rmdir($testData);

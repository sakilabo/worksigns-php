<?php

declare(strict_types=1);

// The output is buffered, confirm_login() sets cookies and they must come before the output.
ob_start();

$testData = sys_get_temp_dir() . '/worksigns-server-' . bin2hex(random_bytes(6));
mkdir($testData, 0777, true);
define('DATA_DIR', $testData);
define('ROOT_DIR', dirname(__DIR__));
require_once dirname(__DIR__) . '/src/bootstrap.php';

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
check(count($sources) === 2 && array_column($sources, 'host_name', 'source_id') == [$first => 'PC-1B', $second => null], 'Latest host name per data source');
$unusedSource = create_source($user['uuid']);
$createdAt = array_column(user_sources($user['uuid']), 'created_at', 'source_id');
check(is_string($createdAt[$unusedSource]) && $createdAt[$unusedSource] === date('Y-m-d H:i', strtotime($createdAt[$unusedSource])), 'Issue time per data source');
$lastSent = array_column(user_sources($user['uuid']), 'last_sent_at', 'source_id');
check($lastSent[$first] === date('Y-m-d H:i', 1789605420) && $lastSent[$second] === date('Y-m-d H:i', 1789605360) && $lastSent[$unusedSource] === null, 'Time of the latest activity per data source');

$summary = activity_summary($user['uuid'], 1, 4, (new DateTimeImmutable('2026-09-17 09:40:00+09:00'))->getTimestamp());
check(count($summary['buckets']) === 4 && $summary['hours'] === 1 && $summary['timeZone'] === date_default_timezone_get() && $summary['bucketMinutes'] === 15, 'Summary blocks');
$latest = $summary['buckets'][3];
check($latest['keySamples'] === 8 && $latest['otherSamples'] === 3, 'Data sources combined');
check($latest['activeCount'] === 2 && !array_key_exists('active', $latest), 'Active minutes of a block');
check($latest['cpuMax'] === 0.5 && $latest['memoryMax'] === null && $latest['storageMax'] === null, 'Summary maximums');
check($latest['codexActive'] === null && $latest['claudeActive'] === null, 'Summary activity without agent data');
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
check($summary['buckets'][3]['keySamples'] === 0 && $summary['buckets'][3]['activeCount'] === 1 && $summary['buckets'][3]['codexActive'] === true, 'Summary of a row without input metrics');
$summary = activity_summary($user['uuid'], 1, 4, (new DateTimeImmutable('2026-09-17 08:50:00+09:00'))->getTimestamp());
$block = $summary['buckets'][2];
check($block['activeCount'] === 1 && $block['keySamples'] === 0 && $block['codexActive'] === true && $block['claudeActive'] === false, 'Summary activity from a message');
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
check($agentSummary['activeCount'] === 1 && $agentSummary['codexActive'] === false && $agentSummary['claudeActive'] === false && !isset($agentSummary['agents']), 'Additional activity is counted without a change to the read API');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['muse' => 0]), 'application/json'));
check($agentDb->query('SELECT agents FROM activity')->fetchColumn() === '{"muse":0}', 'Retry replaces the agents of the minute');
$agentSummary = activity_summary($agentUser, 1, 1, 1789605301)['buckets'][0];
check($agentSummary['activeCount'] === 0 && $agentSummary['codexActive'] === null && $agentSummary['claudeActive'] === null, 'No activity and lack of measurement remain distinct');
save_activity(Otlp::decode(payload($source, null, $agentAt, 0, 0, null), 'application/json'));
check($agentDb->query('SELECT typeof(agents) FROM activity')->fetchColumn() === 'null', 'A minute without agent metrics has no agents');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['123' => 1]), 'application/json'));
check($agentDb->query('SELECT agents FROM activity')->fetchColumn() === '{"123":1}', 'A numeric agent name stays a key of the JSON object');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['codex' => 3, 'claude-code' => 0]), 'application/json'));
$agentSummary = activity_summary($agentUser, 1, 1, 1789605301)['buckets'][0];
check($agentSummary['activeCount'] === 1 && $agentSummary['codexActive'] === true && $agentSummary['claudeActive'] === false, 'An agent value of 1 or more is read as active');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['codex' => false, 'claude-code' => true]), 'application/json'));
check($agentDb->query('SELECT agents FROM activity')->fetchColumn() === '{"codex":false,"claude-code":true}', 'True and false are saved as they are');
$agentSummary = activity_summary($agentUser, 1, 1, 1789605301)['buckets'][0];
check($agentSummary['activeCount'] === 1 && $agentSummary['codexActive'] === false && $agentSummary['claudeActive'] === true, 'True and false are read as active and not active');
save_activity(Otlp::decode(payload($source, null, $agentAt, null, null, null, agents: ['codex' => null]), 'application/json'));
$agentSummary = activity_summary($agentUser, 1, 1, 1789605301)['buckets'][0];
check($agentSummary['activeCount'] === 0 && $agentSummary['codexActive'] === false && $agentSummary['claudeActive'] === null, 'A null agent value is read as 0');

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
// The accounts used after the script wait for their login.
foreach ([$switchUser, $scriptUsers['nologin'], $scriptUsers['nofile']] as $uuid) issue_login_code($uuid);
// The script runs in its own scope, so its variables do not replace the ones of the tests.
ob_start();
(function (): void {
    require dirname(__DIR__) . '/src/cron.php';
})();
$cronOutput = ob_get_clean();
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
$agentDb = null;
$db = null;

$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testData, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($iterator as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
rmdir($testData);

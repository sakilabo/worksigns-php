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

function payload(string $source, ?string $host, string $nano, ?int $keys, ?int $others, ?float $cpu, ?int $codex = null, ?int $claude = null): string
{
    $attributes = [['key' => 'service.instance.id', 'value' => ['stringValue' => $source]]];
    if ($host !== null) $attributes[] = ['key' => 'host.name', 'value' => ['stringValue' => $host]];
    $metrics = [];
    if ($keys !== null) $metrics[] = ['name' => 'worksigns.input.keyboard.samples', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $keys]]]];
    if ($others !== null) $metrics[] = ['name' => 'worksigns.input.other.samples', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $others]]]];
    if ($cpu !== null) $metrics[] = ['name' => 'worksigns.cpu.utilization.max', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $cpu]]]];
    if ($codex !== null) $metrics[] = ['name' => 'worksigns.codex.active', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $codex]]]];
    if ($claude !== null) $metrics[] = ['name' => 'worksigns.claude.active', 'gauge' => ['dataPoints' => [['timeUnixNano' => $nano, 'asDouble' => $claude]]]];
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
check(confirm_login() === $user['uuid'], 'Login with the same UUID in the session and the cookie');
$_SESSION['uuid'] = $_COOKIE['uuid'] = new_uuid();
check(confirm_login() === null, 'No login of an unknown user');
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
check($rows[0]['codex_active'] === null && $rows[0]['claude_active'] === null && $rows[0]['active'] === 1, 'Input without agent metrics');
$agent = Otlp::decode(payload($first, 'PC-1', '1789602000000000000', 0, 0, null, 1, 0), 'application/json')[0];
check($agent['codex_active'] === 1 && $agent['claude_active'] === 0 && $agent['active'] === 1, 'Message to Codex makes the minute active');
$idle = Otlp::decode(payload($first, 'PC-1', '1789602060000000000', 0, 0, null, 0, 0), 'application/json')[0];
check($idle['codex_active'] === 0 && $idle['active'] === 0, 'Minute without input and messages');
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
check($db->query("SELECT group_concat(active || ':' || codex_active || ':' || claude_active) FROM activity WHERE datetime < " . $local('2026-09-17 09:00:00+09:00'))->fetchColumn() === '1:1:0,0:0:0', 'Agent columns');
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
$db = null;

$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testData, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($iterator as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
rmdir($testData);

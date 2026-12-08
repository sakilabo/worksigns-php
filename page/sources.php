<?php

declare(strict_types=1);

// POST /sources. The data sources of the login, answered with JSON. The page changes them in place.
// Without source_id it issues a data source ID with name and answers with the data source as user_sources() makes it.
// With source_id and name it renames the data source, which can be done until the data source sends a host name.
// With source_id and without name it enables (with enabled) or disables the data source.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    print_error('ページが見つかりません。');
    return;
}
session_start(SESSION_OPTIONS);
$uuid = confirm_login();
header('Content-Type: application/json; charset=utf-8');
// Answers with the status and the JSON of the value, and ends.
$answer = function (int $status, array $value): never {
    http_response_code($status);
    echo json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
if ($uuid === null) $answer(401, ['error' => 'ログインしていません。']);
$source = isset($_POST['source_id']) ? strtolower((string)$_POST['source_id']) : null;
try {
    if ($source === null) {
        $source = create_source($uuid, (string)($_POST['name'] ?? ''));
    } elseif (isset($_POST['name'])) {
        if (!set_source_name($uuid, $source, (string)$_POST['name'])) $answer(409, ['error' => 'データソースが見つからないか、名前がデータの送信で設定されています。']);
    } elseif (!set_source_enabled($uuid, $source, isset($_POST['enabled']))) {
        $answer(404, ['error' => 'データソースが見つかりません。']);
    }
} catch (InvalidArgumentException $error) {
    $answer(400, ['error' => $error->getMessage()]);
}
foreach (user_sources($uuid) as $row) {
    if ($row['source_id'] === $source) $answer(200, ['source' => $row]);
}
$answer(404, ['error' => 'データソースが見つかりません。']);

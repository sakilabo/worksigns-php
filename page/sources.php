<?php

declare(strict_types=1);

// POST /sources. Issues a data source ID and goes back to /home.
// With source_id it enables (with enabled) or disables the data source and answers with JSON, the page switches it in place.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    print_error('ページが見つかりません。');
    return;
}
session_start(SESSION_OPTIONS);
$uuid = confirm_login();
if (isset($_POST['source_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $enabled = isset($_POST['enabled']);
    if ($uuid === null) {
        http_response_code(401);
        echo json_encode(['error' => 'ログインしていません。'], JSON_UNESCAPED_UNICODE);
    } elseif (!set_source_enabled($uuid, (string)$_POST['source_id'], $enabled)) {
        http_response_code(404);
        echo json_encode(['error' => 'データソースが見つかりません。'], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['enabled' => $enabled]);
    }
    exit;
}
if ($uuid === null) {
    header('Location: /', true, 303);
    exit;
}
create_source($uuid);
header('Location: /home', true, 303);
exit;

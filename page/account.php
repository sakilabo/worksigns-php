<?php

declare(strict_types=1);

// POST /account. Deletes the account of the login when email is its email address, ends the session and deletes both cookies.
// The answer is JSON, the page goes to / after the deletion.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    print_error('ページが見つかりません。');
    return;
}
session_start(SESSION_OPTIONS);
$uuid = confirm_login();
header('Content-Type: application/json; charset=utf-8');
if ($uuid === null) {
    http_response_code(401);
    echo json_encode(['error' => 'ログインしていません。'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (strtolower(trim((string)($_POST['email'] ?? ''))) !== find_user($uuid)['email']) {
    http_response_code(400);
    echo json_encode(['error' => 'メールアドレスが一致しません。'], JSON_UNESCAPED_UNICODE);
    exit;
}
delete_account($uuid);
session_destroy();
setcookie(session_name(), '', ['expires' => 1, 'path' => '/', 'secure' => true, 'samesite' => 'Lax']);
setcookie('uuid', '', ['expires' => 1, 'path' => '/', 'secure' => true, 'samesite' => 'Lax']);
echo json_encode(['deleted' => true]);
exit;

<?php

declare(strict_types=1);

// GET /login?{code}. The login with the one-time code of the mail.
$uuid = use_login_code(explode('&', $_SERVER['QUERY_STRING'] ?? '')[0]);
if ($uuid === null) {
    http_response_code(401);
    print_error('ログインURLが無効か、有効期限が切れています。');
    return;
}
session_start(SESSION_OPTIONS);
session_regenerate_id(true);
$_SESSION['uuid'] = $uuid;
setcookie('uuid', $uuid, time() + LOGIN_SECONDS, '/');
header('Location: /home', true, 303);
exit;

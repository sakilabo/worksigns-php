<?php

declare(strict_types=1);

// GET /login?{code}. The login with the one-time code of the mail.
// GET /login?{code}&authorize={code of the request}: the login of the authorization of OAuth goes on to /authorize?request={code of the request}.
$uuid = use_login_code(explode('&', $_SERVER['QUERY_STRING'] ?? '')[0]);
if ($uuid === null) {
    http_response_code(401);
    print_error('ログインURLが無効か、有効期限が切れています。');
    return;
}
session_start(SESSION_OPTIONS);
session_regenerate_id(true);
$_SESSION['uuid'] = $uuid;
setcookie('uuid', $uuid, ['expires' => time() + LOGIN_SECONDS, 'path' => '/', 'secure' => true, 'samesite' => 'Lax']);
$authorize = filter_input(INPUT_GET, 'authorize');
header('Location: ' . (is_string($authorize) && $authorize !== '' ? '/authorize?request=' . rawurlencode($authorize) : '/home'), true, 303);
exit;

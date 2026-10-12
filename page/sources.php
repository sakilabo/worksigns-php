<?php

declare(strict_types=1);

// POST /sources
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    print_error('ページが見つかりません。');
    return;
}
session_start(SESSION_OPTIONS);
$uuid = confirm_login();
if ($uuid === null) {
    header('Location: /', true, 303);
    exit;
}
create_source($uuid);
header('Location: /home', true, 303);
exit;

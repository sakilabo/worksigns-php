<?php

declare(strict_types=1);

// POST /logout. Ends the session and deletes both cookies.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    print_error('ページが見つかりません。');
    return;
}
session_start(SESSION_OPTIONS);
session_destroy();
setcookie(session_name(), '', 1, '/');
setcookie('uuid', '', 1, '/');
header('Location: /', true, 303);
exit;

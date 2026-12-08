<?php

declare(strict_types=1);

// POST /register. The client registration endpoint of OAuth (RFC 7591). The request is the JSON of the client metadata,
// the response is the client information with the client ID. Nothing is stored: the client ID has the registration.
require_once ROOT_DIR . '/src/oauth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
[$status, $response] = oauth_register(json_decode(file_get_contents('php://input'), true, 16));
http_response_code($status);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;

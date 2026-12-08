<?php

declare(strict_types=1);

// POST /mcp. The MCP endpoint, the Streamable HTTP transport of the protocol versions 2026-07-28 and 2025-11-25.
// The bearer token of the Authorization header is an access token, issued with OAuth or by hand on the home page.
// A request is a JSON-RPC message, the response is JSON. A notification is answered with 202 and no content.
require_once ROOT_DIR . '/src/mcp.php';

// A request with the Origin header, which a browser adds for a web page, is forbidden.
if (isset($_SERVER['HTTP_ORIGIN'])) {
    http_response_code(403);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$bearer = preg_match('/^Bearer\s+(\S+)$/i', $authorization, $match) === 1 ? $match[1] : '';
$token = use_access_token($bearer);
if ($token === null) {
    http_response_code(401);
    // A request with a token that is not valid gets the error invalid_token (OAuth 2.1 5.3.1).
    header('WWW-Authenticate: Bearer resource_metadata="' . BASE_URL . '/.well-known/oauth-protected-resource/mcp"' . ($bearer === '' ? '' : ', error="invalid_token"'));
    exit;
}
$headers = [
    'version' => $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null,
    'method' => $_SERVER['HTTP_MCP_METHOD'] ?? null,
    'name' => $_SERVER['HTTP_MCP_NAME'] ?? null,
];
try {
    $message = json_decode(file_get_contents('php://input'), true, 64, JSON_THROW_ON_ERROR);
    [$status, $response] = mcp_http($token, $message, $headers);
} catch (JsonException) {
    [$status, $response] = [400, mcp_error(null, -32700, 'Parse error')];
} catch (Throwable) {
    $id = is_array($message ?? null) ? ($message['id'] ?? null) : null;
    [$status, $response] = [500, mcp_error(is_string($id) || is_int($id) ? $id : null, -32603, 'Internal error')];
}
http_response_code($status);
if ($response === null) exit;
header('Content-Type: application/json');
echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
exit;

<?php

declare(strict_types=1);

// GET /.well-known/oauth-authorization-server. The authorization server metadata (RFC 8414).
require_once ROOT_DIR . '/src/oauth.php';

header('Content-Type: application/json');
echo json_encode(oauth_server_metadata(), JSON_UNESCAPED_SLASHES);
exit;

<?php

declare(strict_types=1);

// GET /.well-known/oauth-protected-resource/mcp. The protected resource metadata of /mcp (RFC 9728).
require_once ROOT_DIR . '/src/oauth.php';

header('Content-Type: application/json');
echo json_encode(oauth_resource_metadata(), JSON_UNESCAPED_SLASHES);
exit;

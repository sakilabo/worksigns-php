<?php

declare(strict_types=1);

// The router. For pages and for the API, the path is the name of the file in page/:
// /home is page/home.php and / is page/index.php. The paths under /.well-known are the files in page/.well-known.
// The API is run and nothing else: its file answers by itself, also to its errors.
// A page prints the content of <body> and this file puts it into the HTML document.
// For an error the content is the message that print_error() prints.
// A page that answers without HTML, with a redirect or with JSON, ends with exit.
require_once __DIR__ . '/src/bootstrap.php';

// A POST with the Origin header of another site is forbidden (CSRF). A request without the header, of a client that is not a browser, is accepted.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== BASE_URL) {
    http_response_code(403);
    exit;
}

$path = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$file = __DIR__ . '/page' . ($path === '/' ? '/index' : $path) . '.php';
$found = ($path === '/' || preg_match('#^(/\.well-known)?(/[0-9A-Za-z_-]+)+$#', $path) === 1) && is_file($file);
if (!$found) http_response_code(404);

// The API. The file answers by itself, nothing of the page output below applies to it.
$apiPrefixes = ['/v1'];
foreach ($apiPrefixes as $prefix) {
    if (str_starts_with($path, $prefix . '/')) {
        if ($found) require $file;
        exit;
    }
}

// A page. Its output is the content of <body>.
ob_start();
try {
    if ($found) {
        require $file;
    } else {
        print_error('ページが見つかりません。');
    }
} catch (InvalidArgumentException $error) {
    // The message of an invalid request is shown instead of the page.
    ob_clean();
    http_response_code(400);
    print_error($error->getMessage());
} catch (Throwable $error) {
    ob_clean();
    http_response_code(500);
    print_error('処理を完了できませんでした。');
}
$body = ob_get_clean();
// A page of Quasar sets the name of its script in $quasarPage, or $homePage or $loginPage for home.js and login.js.
// $homePage gives the style of the home page, $loginPage the one of the public pages.
// $turnstilePage loads the script of the Turnstile widget of Cloudflare, before the script of the page that renders the widget.
$quasarPage ??= isset($homePage) ? 'home' : (isset($loginPage) ? 'login' : null);
$publicPage = isset($loginPage) || isset($apiPage);
$pageClass = isset($homePage) ? 'work-home-page' : ($publicPage ? 'work-public-page' : '');
?>
<!doctype html>
<html lang="ja">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= isset($apiPage) ? 'API 説明 | Work Signs' : 'Work Signs' ?></title>
    <link rel="icon" href="/favicon.ico" type="image/vnd.microsoft.icon">
    <?php if ($quasarPage !== null): ?>
        <link rel="stylesheet" href="/assets/vendor/quasar-2.35.3/quasar.prod.css">
    <?php endif; ?>
    <link rel="stylesheet" href="/assets/app.css">
    <?php if ($publicPage): ?>
        <link rel="stylesheet" href="/assets/public.css">
    <?php endif; ?>
    <?php if (isset($homePage)): ?>
        <link rel="stylesheet" href="/assets/home.css">
    <?php endif; ?>
    <?php if ($turnstilePage ?? false): ?>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" defer></script>
    <?php endif; ?>
    <?php if ($quasarPage !== null): ?>
        <script src="/assets/vendor/vue-3.5.45/vue.global.prod.js" defer></script>
        <script src="/assets/vendor/quasar-2.35.3/quasar.umd.prod.js" defer></script>
        <script src="/assets/copy-button.js" defer></script>
        <script src="/assets/<?= h($quasarPage) ?>.js" defer></script>
    <?php endif; ?>
    <script src="/assets/app.js" defer></script>
</head>

<body class="<?= h($pageClass) ?>">
    <?= $body ?>
</body>

</html>
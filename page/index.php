<?php

declare(strict_types=1);

// GET /, POST /. The login form. A POST sends the login URL by mail and shows the form again.
// With a login the request goes to /home. Without a session cookie no session is started.
if (isset($_COOKIE[session_name()])) {
    session_start(SESSION_OPTIONS);
    if (confirm_login() !== null) {
        header('Location: /home', true, 303);
        exit;
    }
}
$message = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = register_email((string)($_POST['email'] ?? ''));
    send_login_url($user['email'], issue_login_code($user['uuid']));
    $message = 'ログインURLをメールで送信しました。';
}
?>
<section class="card">
    <h1>Work Signs</h1>
    <?php if ($message !== null): ?>
        <p class="message"><?= h($message) ?></p>
    <?php endif ?>
    <h2>ログイン</h2>
    <form method="post" action="/">
        <label>メールアドレス<input type="email" name="email" required autocomplete="email"></label>
        <button type="submit">ログインURLをメールで受け取る</button>
    </form>
</section>
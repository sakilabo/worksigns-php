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
$loginData = json_encode(['message' => $message], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$loginPage = true;
?>
<script type="application/json" id="login-data">
    <?= $loginData ?>
</script>
<div id="login-app">
    <p>Work Signs を読み込んでいます…</p>
</div>
<template id="login-template">
    <main class="work-portal">
        <header class="work-public-header">
            <div class="work-heading">
                <h1>Work Signs</h1>
                <nav class="work-actions" aria-label="Work Signs の案内">
                    <q-btn outline no-caps color="teal-3" href="/download/" label="ダウンロード"></q-btn>
                    <q-btn outline no-caps color="teal-3" href="/api" label="API 説明"></q-btn>
                    <q-btn outline no-caps color="teal-3" href="/privacy" label="プライバシーポリシー"></q-btn>
                </nav>
            </div>
            <p>仕事の活動を計測し、グラフや API で共有できます。</p>
        </header>

        <section class="card" aria-labelledby="login-heading">
            <h2 id="login-heading">ログイン</h2>
            <q-banner v-if="message" dense rounded class="message" role="status">{{ message }}</q-banner>
            <form method="post" action="/" aria-labelledby="login-heading">
                <q-input v-model="email" outlined type="email" name="email" autocomplete="email" label="メールアドレス" required></q-input>
                <div class="work-actions">
                    <q-btn unelevated no-caps color="teal-8" type="submit" label="ログイン URL をメールで受け取る"></q-btn>
                </div>
            </form>
        </section>
    </main>
</template>
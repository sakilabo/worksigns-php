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
            <h1>Work Signs</h1>
            <p>仕事の活動を計測し、グラフや API で共有できます。</p>
        </header>

        <div class="work-portal-grid">
            <q-card flat bordered class="work-public-card">
                <q-card-section>
                    <h2 id="login-heading">ログイン</h2>
                    <q-banner v-if="message" dense rounded class="work-login-message" role="status">{{ message }}</q-banner>
                    <form class="work-login-form" method="post" action="/" aria-labelledby="login-heading">
                        <q-input v-model="email" outlined type="email" name="email" autocomplete="email" label="メールアドレス" required></q-input>
                        <q-btn unelevated no-caps color="teal-8" type="submit" label="ログイン URL をメールで受け取る"></q-btn>
                    </form>
                </q-card-section>
            </q-card>

            <nav aria-label="Work Signs の案内">
                <q-list bordered separator class="work-public-card work-portal-links">
                    <q-item clickable tag="a" href="/download/">
                        <q-item-section>
                            <q-item-label>アプリダウンロード</q-item-label>
                            <q-item-label caption>Windows アプリをインストール</q-item-label>
                        </q-item-section>
                        <q-item-section side aria-hidden="true">›</q-item-section>
                    </q-item>
                    <q-item clickable tag="a" href="/api">
                        <q-item-section>
                            <q-item-label>API 説明</q-item-label>
                            <q-item-label caption>活動データの送信と取得</q-item-label>
                        </q-item-section>
                        <q-item-section side aria-hidden="true">›</q-item-section>
                    </q-item>
                    <q-item clickable tag="a" href="/privacy">
                        <q-item-section>
                            <q-item-label>プライバシーポリシー</q-item-label>
                        </q-item-section>
                        <q-item-section side aria-hidden="true">›</q-item-section>
                    </q-item>
                </q-list>
            </nav>
        </div>
    </main>
</template>
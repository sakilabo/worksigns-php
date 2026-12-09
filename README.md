# Work Signs Server

Work SignsクライアントからOTLP/HTTPで活動データを受信し、ユーザー別のSQLiteへ保存して表示するPHPアプリです。

## 必要な環境

- Apache（`mod_rewrite`、`.htaccess`）
- PHP 8.5（標準開発環境はPHP 8.5.10 NTS）
- PHP拡張：PDO SQLite、cURL
- PHPからメールを送信できること
- PHPから `https://challenges.cloudflare.com` へ HTTPS で接続できること（Turnstile の検証）

リポジトリのルートが公開フォルダ（エックスサーバーのFTPルート）に対応し、全てのファイルをそのままの位置で置きます。公開フォルダへ `git clone` して配置することもできます。`data` はPHPプロセスが書き込める状態にします（`data/sessions` はPHPが作ります）。

`config.php.sample` を同じフォルダに `config.php` としてコピーし、設定値を書きます。`config.php` はリポジトリに含めず（`.gitignore`）、配信しません（`.htaccess`）。

## 画面とエンドポイント

`index.php` がルーターです。`.htaccess` は、`.` で始まるパス（`.git`・`.vscode` など。`.well-known` を除く）と、`data`・`src`・`page`・`tests` の下への要求を 403 にし（`src`・`page` は `index.php` が読み込むもので、直接は返さない）、実在しないパスの要求を `index.php` へ渡し、`index.php` がパスと同じ名前の `page/` のファイルを読み込みます。`/` は `page/index.php`、`/.well-known/…` は `page/.well-known/…` です。対応するファイルがなければ404です。

- `page/index.php`
  - `GET /`：ログイン（メールアドレスの入力）、ダウンロード・API 説明・プライバシーポリシーへのボタン。Vue と Quasar で描画する
  - `POST /`：ログインURLのメール送信。Turnstile の検証に通らない要求は400で拒否する。未登録のメールアドレスはユーザーを追加。JSON（`{"message": …}`、エラーは `{"error": …}`）で答え、画面はページを読み直さずに、フォームの代わりにメッセージを表示する。エラーでは Turnstile のウィジェットをやり直す
  - ログイン済みの場合は `/home` へ移る
- `page/login.php`
  - `GET /login?{ワンタイムコード}`：ログイン。ログイン後は `/home` へ移る。`&authorize={要求のコード}` があれば OAuth の認可画面へ移る
- `page/logout.php`
  - `POST /logout`：ログアウト。`/` へ移る
- `page/privacy.php`
  - `GET /privacy`：プライバシーポリシー。`/` と `/home` のページからリンクする
- `page/home.php`
  - `GET /home`：認証済み画面（Windows アプリのダウンロードページとプライバシーポリシーへのリンク、公開設定、共有ページとアクティビティ取得 API の URL、アクティビティグラフ、曜日と時間帯の統計、データソース（データソースID、名前、作成日時、最終送信日時、有効と無効の切替、名前を入力しての発行、名前の編集）、アクセストークン（一覧、有効と無効の切替、名前を入力しての手動の発行）、ログアウトボタン）。PHP が渡す画面データを、同梱の Vue 3.5.45 と Quasar 2.35.3 で描画する
  - `POST /home`：公開設定の変更（`activity_public` があれば公開）。JSON（`{"activityPublic": …}`、未ログインは401と `{"error": …}`）で答える。画面はページを読み直さずにトグルを切り替える
- `page/api.php`
  - `GET /api`：計測値の送信方法とアクティビティの取得方法。ログインは不要。トップページと `/home` からリンクする
- `page/activity.php`
  - `GET /activity?{UUID}`：公開ページ（アクティビティグラフ、曜日と時間帯の統計）
- `page/sources.php`
  - `POST /sources`：`name` の名前でデータソースIDを発行する。`source_id` と `name` があれば名前の変更（`host.name` が送られるまで）、`source_id` だけなら有効（`enabled` あり）と無効の切替。JSON（`{"source": …}`、エラーは `{"error": …}`）で答え、画面はページを読み直さずに表を更新する
- `page/access-token.php`
  - `GET /access-token?{ID}`：アクセストークンの設定画面（名前、MCP サーバーの URL、手動で発行したもののトークンの値、有効の切替、デフォルトのデータソース、ツールの許可、削除）
  - `POST /access-token`：JSON の `action`（`issue`・`name`・`default_source`・`denied_tools`・`enabled`・`delete`）でアクセストークンを操作し、JSON で答える
- `page/authorize.php`
  - `GET /authorize`・`POST /authorize`：OAuth の認可エンドポイントと認可画面（メールでのログイン、アクセストークンの名前とデフォルトのデータソースの選択、許可と拒否）。ログインURLのメール送信（`action=login`）は `POST /` と同じく JSON で答え、画面はページを読み直さずにメッセージを表示する
- `page/token.php`・`page/register.php`
  - `POST /token`：OAuth のトークンエンドポイント。`POST /register`：OAuth のクライアント登録
- `page/.well-known/oauth-authorization-server.php`・`page/.well-known/oauth-protected-resource/mcp.php`
  - OAuth の認可サーバーと保護リソースのメタデータ
- `page/mcp.php`
  - `POST /mcp`：MCP サーバー。`Authorization: Bearer {アクセストークン}` で認証する
- `page/export.php`
  - `GET /export`：ログインのアクティビティの全件を JSON Lines でダウンロードさせる。gzip を受け付けるクライアントには gzip で送る。未ログインは `/` へ移る
- `page/account.php`
  - `POST /account`：`email` がアカウントのメールアドレスと一致すれば、アカウントとそのデータソース、`data/{UUID}.sqlite` を削除し、ログアウトする。JSON で答え、画面は `/` へ移る
- `page/v1/metrics.php`
  - `POST /v1/metrics`：OTLP/HTTP受信。API
- `page/v1/activity.php`
  - `GET /v1/activity?{UUID}`：公開しているユーザーのアクティビティのJSON。API
- `index.php`：ルーター。パスから `page/` のファイルを決め、パスを検査する（見つからなければ404）。ここまでがAPIとページで共通。`$apiPrefixes`（`['/v1']`）のパスはAPIで、ファイルを実行して終了する。それ以外はページで、出力をHTMLの文書（`<!doctype html>` から `</html>`、ここに1つだけ書く）に入れて返す。ページのエラーは、ファイルが `http_response_code()` でステータスを設定し、`print_error()` でエラーの文言を出力する。APIのエラーは、APIのファイルが自分で応答する。ページがHTMLを出さずに応答するとき（リダイレクト）は、ページが `exit` で終わる
- `src/bootstrap.php`：`index.php` が読み込む。定数、セッションの設定、ユーザー・データソース・集計・ログインの関数
- `src/oauth.php`：OAuth（クライアント、認可の要求、認可コード）の関数
- `src/access_tokens.php`：アクセストークンの発行、使用、設定、削除の関数
- `src/mcp.php`：MCP のプロトコルとツール
- `src/copy-button.php`：Quasar のページのコピーボタンのテンプレート（`assets/copy-button.js`）
- `src/graph.php`：アクティビティグラフを出力する関数 `print_activity_graph()` と、曜日と時間帯の統計のヒートマップを出力する関数 `print_activity_week()`。`/home` と `/activity` が呼ぶ
- `src/cron.php`：定期処理。PHP のコマンドラインで実行し、全てのアカウントの `RETENTION_DAYS`（180日）より前のアクティビティ、データの送信が `RETENTION_DAYS` なかった無効なデータソース、ログインとデータの送信のどちらもない状態が `RETENTION_DAYS` 続いたアカウントとログインコードが期限切れになった一度もログインしていないアカウント、使えなくなってから `RETENTION_DAYS` たったアクセストークンと期限切れの OAuth の要求、アカウントのない `data/{UUID}.sqlite` を削除する

ルートの直下のPHPは `index.php` だけです。関数の定義は `src`、ページは `page` に置きます。

ログインURLのワンタイムコードはランダムな20文字（英字の大文字・小文字と数字）で、有効期限は10分です。ユーザー1件に1つで、発行すると前のコードは無効になり、ログインに使うと無効になります。メールの送信元は `noreply@sakilabo.jp` です。

ログインURLをメールで送るフォーム（`/` と `/authorize`）には、Cloudflare の Turnstile のウィジェットを置きます。ウィジェットが入れたトークン（`cf-turnstile-response`）を siteverify で検証し、通らない要求ではメールを送りません。サイトキーとシークレットキーは `config.php` の定数 `TURNSTILE_SITE_KEY`・`TURNSTILE_SECRET_KEY` です。どちらかが空か `config.php` がなければ Turnstile を使わず、フォームにウィジェットを置かずに、検証なしでメールを送ります。

ログイン後は、PHPセッションとCookie `uuid` にログインUUIDを記録します。認証済みの画面は両者の一致を確認します。ログインの有効期限は最終アクセスから10日で、認証済みの画面へのアクセスのたびに両方のCookieの期限を延ばし、`users.last_login_at` をその時刻にします。セッションのファイルは `data/sessions` に保存し、期限切れのファイルは `session_start()` の50回に1回の割合で動くPHPのGCが削除します（`gc_divisor` 50）。

ユーザーを識別するログインUUIDと、測定元を識別するデータソースIDは別のUUIDです。データソースIDは認証済み画面で発行し、Work Signsクライアントに入力します。

OTLP受信は、Resource属性 `service.instance.id` のデータソースIDで送信元を識別します。認証ヘッダーは使用しません。無効なデータソース（発行済みでないもの、無効にしたもの、ログインUUIDのアカウントがないもの）のIDと、データソースIDのないリクエストは400で拒否し、何も保存しません。Resource属性 `host.name` のPC名は参考情報として記録に保存します。JSON（`application/json`）とProtobuf（`application/x-protobuf`）を受信します。

## データの保存

- `data/users.sqlite`：`users` 表（メールアドレス、ログインUUID、公開設定、作成日時、ワンタイムコード、ワンタイムコードの有効期限、最終ログイン日時）と `sources` 表（データソースID、ログインUUID、作成日時、有効と無効）。
- `data/{ログインUUID}.sqlite`：そのログインに属するデータソースの記録。`activity` 表の主キーは `(datetime, source_id)`、索引 `activity_source` は `(source_id, datetime)` で、`datetime` はローカル日時の `yyyyMMddHHmmss` 整数です。同じ日時・同じデータソースの再送は上書きします。
- `activity` 表の `key_samples`・`other_samples`：入力ありと判定した計測回数。クライアントが送らない場合（入力イベントを記録しない設定、Codex・Claude Codeの値だけの行）はNULLです。
- `activity` 表の `agents`：エージェントの活動。エージェントの名前と値の JSON オブジェクト（例 `{"codex":1,"claude-code":0}`）です。値は 1 以上の数値（数値は問わない）か `true` なら活動あり、0、1 未満の数値、`false`、`null`（0 と同じ）なら活動なしです。送信形式は Gauge `worksigns.agents.active` とデータ点の `agent.name` 属性です。従来形式の Codex・Claude Code の送信も受理し、`codex`・`claude-code` として保存します。エージェントのメトリクスがない行はNULLです。
- `activity` 表の `active`：入力（キーまたはその他）があるか、いずれかのエージェントに活動があれば1、なければ0です。取得 API の応答項目は従来どおりです。
- UUIDの列は16バイトのBLOBです。

アクティビティのJSONは、API `GET /v1/activity?{UUID}` が返します。公開しているユーザーだけが対象で、それ以外は404です。`h` で参照時間、`b` で1時間あたりのブロック数を指定します。既定値は `h=72`、`b=4`（1ブロック15分）です。`b` が60を割り切れない場合は、指定値以下で最大の60の約数へ正規化します（例：`b=59` は30）。

応答は、開始時刻 `startAt`、時間数 `hours`、ブロックの分数 `bucketMinutes`、ブロックごとの数値の配列 `activity` です。値は、そのブロックの中でアクティビティのあった分の数で、15分のブロックなら0〜15です。同じ分に複数のデータソースでアクティビティがあっても、1分として数えます。

```json
{"startAt":"2026-10-12T10:00:00+09:00","hours":2,"bucketMinutes":30,"activity":[0,3,15,0]}
```

`detail` を付けると（`/v1/activity?{UUID}&detail`）、`activity` の代わりにブロックごとの詳細の配列 `buckets` を返します。入力数はブロック内の合計です。`activeCount` はブロック内でアクティビティのあった分の数、`agents` はブロック内で活動のあったエージェントの名前の配列（最初に現れた順）です。使用率は返しません。画面はアクティビティのあるブロックを塗ります。同じログインに属する複数のデータソースの記録は、区別せず同じブロックへ集計します。

## ローカル確認

```powershell
C:\PHP\8.5.10\php.exe -d extension_dir=C:\PHP\8.5.10\ext -d extension=pdo_sqlite -d extension=mbstring -d extension=openssl -d extension=curl tests/run.php
C:\PHP\8.5.10\php.exe -d extension_dir=C:\PHP\8.5.10\ext -d extension=pdo_sqlite -d extension=mbstring -d extension=openssl -d extension=curl -S 127.0.0.1:8080
```

リポジトリのルートで起動します。PHP内蔵サーバーは、実在しないパスの要求を `index.php` へ渡すので、`.htaccess` なしでルーターが動作します。

## ライセンス

UPL-1.0

Copyright 2026 株式会社さきラボ

## Favicon

`favicon.ico`を全HTML画面とダウンロードページから参照します。元のICOはWorkSignsアプリと共通です。

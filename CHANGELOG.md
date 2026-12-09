# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.7.0] - 2026-12-09

### Added

- Cloudflare Turnstile on the login forms, enabled with the keys in `config.php`.

### Changed

- The login forms send the login URL without reloading the page.

## [0.6.0] - 2026-12-08

### Added

- `POST /mcp`, the MCP server (Streamable HTTP, the protocol versions 2026-07-28 and 2025-11-25) with the tools `add_activity`, `save_activity`, `get_source_activity`, `get_user`, `get_user_activity`, `get_activity_graph` and `get_activity_week`. `add_activity` adds the activity of an agent to the default data source of the access token, in the minutes of `at`, a date and time or an array of them (now without it). The activities of the same agent in the same minute add up.
- OAuth for MCP: `/authorize` with the login by mail, `/token`, `/register` and the metadata under `/.well-known`.
- Access tokens, issued with OAuth or by hand, listed on `/home` and set on `/access-token?{ID}`: the name, the default data source, the tools that the token may use, enabling, disabling and deleting. A token lasts one month from the last use.
- Names of the data sources, entered when a data source is issued and editable until the data source sends `host.name`.
- The heat map of the activity by the day of the week and the time of the day of the last 8 weeks in 30-minute slots, on `/home` and on the public page.
- The activity of the agents of any name in `activity.agents` (JSON), from the metric `worksigns.agents.active`. A value of 1 or more or `true` is active, `null` is the same as 0.
- `src/cron.php`, run hourly by cron: it deletes the activity older than 180 days, the disabled data sources without data for 180 days, the accounts without a login and data for 180 days and the accounts that never logged in after their login code expired, the access tokens that have not worked for 180 days, and the files of the activity without an account.
- Enabling and disabling a data source, the export of all the activity as JSON Lines (`/export`) and the deletion of the account (`/account`) on `/home`.
- The API guide (`/api`) and the privacy policy (`/privacy`), linked from the top page and `/home`.

### Changed

- `/`, `/home` and the new pages are drawn with Vue 3.5.45 and Quasar 2.35.3 in one design.
- With `detail`, `GET /v1/activity?{uuid}` returns `agents`, the names of the active agents of each block, instead of `codexActive` and `claudeActive`, and no longer returns `cpuMax`, `memoryMax` and `storageMax`.
- The metrics `worksigns.codex.active` and `worksigns.claude.active` are saved as `codex` and `claude-code` of `activity.agents`. The columns `codex_active` and `claude_active` of `activity` are removed.
- The times of the data sources are passed to the pages in ISO 8601.
- An existing `data/users.sqlite` needs the column `name TEXT` in `sources`, and an existing `activity` table needs the column `agents TEXT` without `codex_active` and `claude_active`.

## [0.5.2] - 2026-11-16

### Changed

- The activity graph fades at an edge when it continues to that side, to show that it scrolls sideways.
- The times are saved, summed up and shown in the default time zone of PHP. It was fixed to Asia/Tokyo.
- All files of the repository can be placed as they are, also with `git clone`. `.htaccess` rejects the paths that begin with `.` (except `.well-known`) and `tests` with 403.

### Fixed

- The files under `data`, `src` and `page` were served. `.htaccess` rejects them with 403 now.
- The rows of the activity graph were not aligned to the hours.

## [0.5.1] - 2026-10-12

### Fixed

- A request with a record that has no input metrics was rejected with 400, so nothing of the request was saved. Such a record is saved now, with `key_samples` and `other_samples` as NULL. The columns of an existing `activity` table must be made nullable.
- The style sheet and the script were kept by the browsers for four hours, because the CDN replaced the `Cache-Control: no-cache` of `.htaccess`. The header is `private, no-cache` now and reaches the browsers.

## [0.5.0] - 2026-10-12

### Added

- Login with a one-time login URL sent by mail. The form takes a mail address only, and an unknown address is registered as a new user. The code of the URL has 20 random characters, works once and expires after 10 minutes.
- The login is kept in the session and a cookie and lasts 10 days from the last access. `/logout` ends it.
- `/home` for the user who is logged in: the public setting, the public URL, the activity graph, the data source IDs with a button to issue one, and the logout button.
- `/activity?{uuid}`, the public page of a user who made the activity public.
- `GET /v1/activity?{uuid}`, the API for the activity of a user who made it public. The JSON holds the start time, the hours, the minutes of a block and, for every block, the number of minutes with activity. `h` is the number of hours and `b` the number of blocks per hour. With `detail` it holds the values of every block.
- `POST /v1/metrics`, the OTLP/HTTP receiver for JSON and protobuf. The data source ID of the resource attribute `service.instance.id` selects the user, and a request with an unknown data source ID is rejected.
- Storage in SQLite: `data/users.sqlite` for the users and the data sources, and one file per user for the activity.
- The download page of the Work Signs client under `/download/`.

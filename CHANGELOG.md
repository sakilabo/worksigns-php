# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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

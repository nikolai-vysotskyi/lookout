# Changelog

All notable changes to Lookout are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.7.0] - 2026-12-14

### Added

- Several Laravel apps in one Lookout. A project of `lookout.projects` has its own NightOwl database; the host app reads it over a connection named in the config or defined from its `database` settings. Requests, jobs, issues, exceptions, logs, users and settings follow the project chosen with `?project=<slug>`; the SPA shows a project switcher when there is more than one project and remembers the choice. MCP tools take an optional `project` argument.
- `lookout:project <slug>` registers a project with its NightOwl service. `list_sources` and the `/sources` catalog mark projects that have NightOwl telemetry (`telemetry`).
- `lookout:auto-resolve` and `lookout:telegram-notify` go through every project. Telegram messages name the project and link to its pages; the sent-event keys of other projects carry the project, the host's keys are unchanged.
- `Lookout::hostConnection()`, `Lookout::project()`, `Lookout::useProject()`, `Lookout::usingProject()` and `Lookout::nightowlProjects()`.

### Changed

- `Lookout::connection()` is the connection of the selected project (the host's own by default). Projects, services and spans are always read from `Lookout::hostConnection()`.
- A sources migration makes `existing_nightowl` unique per project instead of unique in the table. Run `php artisan migrate` after updating when sources are enabled.
- With one project nothing changes for the SPA, the API or MCP.

## [0.6.1] - 2026-12-03

### Fixed

- `lookout:backfill-spans` no longer skips the day of the switch when live spans written after it outnumber that day's earlier spans: only spans up to the switch are compared with the legacy table.

## [0.6.0] - 2026-12-03

### Added

- Columnar compression of OpenTelemetry spans. With the `timescaledb` extension, a sources migration turns `lookout_spans` into a hypertable of day chunks, compressed after one day (segmented by service and kind, ordered by query fingerprint). Spans of a busy service take about 15 times less disk, and the query and route pages read compressed days as fast as before. Retention drops whole day chunks instead of deleting rows.
- `lookout:backfill-spans` moves the spans of the table that existed before the switch (renamed to `lookout_spans_legacy`, so the deploy does not wait for a copy) into the hypertable, newest day first, compresses each day and drops the old table. A rerun skips the days already copied.

### Changed

- The span key is `(source_id, trace_id, span_id, started_at)` on every database, because a hypertable's unique key must contain its time column. A retried export repeats the span's start time, so retries stay deduplicated.

## [0.5.0] - 2026-11-25

### Added

- HTTP routes from OpenTelemetry services. A server span with `http.request.method`, `http.route` and `http.response.status_code` is stored as a request named `GET /stocks/{symbol}`: the method and the route template, never the raw URL. A 5xx answer or an error status counts as a server error, a 4xx answer as a client error.
- MCP `slow_routes` takes `project`, `service` and `environment` like `slow_queries` and lists the routes of OpenTelemetry services next to the NightOwl ones, each row with its service.
- A sources migration adds the nullable `status_code` column to `lookout_spans`. PostgreSQL adds it without rewriting the table.

## [0.4.2] - 2026-11-24

### Fixed

- Raw lists and detail pages show the user's name instead of `User #<id>`. The route's latest requests, an issue's or exception's occurrences, a request's and a job attempt's User row and the log drawer now carry `user_name`, resolved with one lookup per response from `nightowl_users` and the app's user model. An id with no user record stays `User #<id>`, as before.

## [0.4.1] - 2026-11-20

### Fixed

- Configure the default OTLP writer connection from NightOwl settings when projects are enabled.

## [0.4.0] - 2026-11-20

### Added

- Optional projects and services in the existing monitoring database. The existing NightOwl service keeps its history.
- OTLP/HTTP trace ingestion with a separate credential for each service. The receiver supports protobuf, JSON and gzip.
- Project and service filters for Queries and Worker progress. MCP adds `list_sources` and `worker_progress` and applies the same filters to `slow_queries`.
- [Connector guide](docs/connectors.md) with setup, credential rotation and an OpenTelemetry example.

## [0.3.0] - 2026-11-19

### Breaking

- The shared MCP token (`LOOKOUT_MCP_TOKEN`) is read-only by default. Before, it could always resolve issues. Set `LOOKOUT_MCP_TOKEN_CAN_WRITE=true` (`mcp.token_can_write`) if your automation writes through it.
- Personal tokens that could resolve issues now have write access, which also covers the new write tools below. Turn write access off on the MCP page for tokens that should only read.
- A read-only credential no longer sees `resolve_issue` in `tools/list`. Before, the tool was listed and refused when called.

### Added

- MCP scopes: `read` (the default) and `write`. Write tools are registered only for a credential with write access. A read-only credential does not see them, and calling one returns a JSON-RPC error that says write access is needed.
- Write tools:
  - `update_issue`: status, priority and assignee.
  - `comment_issue`: adds a comment.
  - `set_threshold` and `delete_threshold`.
  - `set_auto_resolve`.
  - `create_alert_channel`, `update_alert_channel` and `delete_alert_channel`, for webhook, Slack, Discord and Telegram channels.
- How the write tools work:
  - They validate with the same rules as the web API: URL checks, bot token and chat ID formats, the assignee check. The rules moved into `Settings::thresholdRules()`, `Settings::autoResolveRules()`, `Settings::channelRules()`, `TelegramChannels::rules()`, `IssueUpdateRequest::fieldRules()` and `IssueEditor::commentRules()`, which the controllers use too.
  - Issue changes go to the issue's activity as the token's user, with `actor_meta.via = mcp`. Comments written through MCP have `actor_type = mcp`, so the SPA shows them with the MCP badge.
  - Settings changes are logged at `info` level with the user and the changed fields, never URLs, secrets or bot tokens.
- Read tool `get_settings`: thresholds, alert channels (secrets masked as in the web API) and auto-resolve.
- Token API: `can_write` on create and update. The old `can_resolve` field is still accepted, and responses carry `scope`, `can_write` and `can_resolve`. Write access stays in the `can_resolve` column, so updating needs no migration.
- MCP page: a **Write access** checkbox when creating a token, the scope per token ("Read" or "Read & write") with a toggle, and the read and write tools listed apart.
- README: the MCP section is rewritten around scopes, and the config table has `mcp.token_can_write`.

## [0.2.1] - 2026-11-19

### Fixed

- Telegram alerts were lost after an outage longer than two minutes. `lookout:telegram-notify` kept one watermark for all channels and moved it to two minutes before now on every run, also when a send had failed, so an event that could not be delivered for longer than that was never sent. Each channel now has its own watermark in the setting store (`monitoring.telegram_progress.<environment>`). It moves only over events that were sent or counted in the "…and N more" message; after a failure it stays just before the event that failed, and the next run retries from there. One channel that cannot be reached no longer holds back the others.
  - Events already sent before a failure, or again inside the two-minute overlap, are not sent twice: the events after each watermark that went out are stored with it, and the per-event cache entry now lasts 7 days instead of an hour.
  - On the first run after the update, every existing channel takes over the old shared watermark (`monitoring.telegram_watermark.<environment>`), so nothing is sent again and nothing is skipped. The old key is not read after that.
  - A channel created later starts at its creation, with no history. A disabled channel's watermark follows the clock, so enabling it again sends nothing from while it was off. Deleting a channel deletes its watermark.

## [0.2.0] - 2026-11-19

### Added

- Telegram alert channels. Under Settings → Notifications, Telegram is a channel type next to webhook, Slack and Discord. A channel has a bot token, a chat ID (a numeric ID or `@channelname`), an optional forum topic ID and the events to send (`issue.new`, `issue.reopened`). Channels can be edited, enabled, disabled and deleted. **Send test** sends a test message right away and shows Telegram's error text if it fails.
  - The NightOwl agent cannot send to Telegram, so these channels are stored in Lookout's `SettingStore` (key `monitoring.telegram_channels`), not in `nightowl_alert_channels`. The settings API lists both kinds of channel together. New endpoints: `POST settings/telegram`, `PATCH|DELETE settings/telegram/{id}` and `POST settings/telegram/{id}/test`.
  - The bot token is never sent back to the browser: the API shows only its last four characters. When a channel is edited, an empty token field keeps the stored token.
  - `lookout:telegram-notify` runs every minute from the package schedule, with `withoutOverlapping()` and `onOneServer()`. It sends issues the agent created or reopened since a watermark kept in the setting store. The first run sends no history. Each event is sent once per channel. One run sends at most 20 messages per channel (`--limit`), then one "and N more" message. Only issues of the app's own environment are sent unless `LOOKOUT_TELEGRAM_ENVIRONMENT=*`.
  - Messages use the Bot API's `sendMessage` with HTML: app and environment, new or reopened, issue number, type, exception class or target, message, location, occurrences, users affected, and a link to the issue in Lookout. Requests time out after 5 seconds and are not retried. A failure is logged without the token, and delivery to the other channels goes on. The request is sent with Nightwatch recording paused, so the token in the URL is not stored in the outgoing-request telemetry.
  - Config: `telegram.enabled` (`LOOKOUT_TELEGRAM_ENABLED`), `telegram.api_base` (`LOOKOUT_TELEGRAM_API_BASE`, for a proxy) and `telegram.environment` (`LOOKOUT_TELEGRAM_ENVIRONMENT`).

## [0.1.3] - 2026-11-19

### Security

- Lookout's own requests no longer land in the telemetry it shows. At boot it appends `{path}`, `{path}/*` and the MCP path to `nightowl.ignore_routes`, keeping the app's patterns. New MCP tokens, the shared token in `X-Api-Token`, webhook URLs and secrets could otherwise be read by every viewer on the request pages. `ignore_own_routes` (`LOOKOUT_IGNORE_OWN_ROUTES`, on by default) turns it off.
- The MCP server answers 404 while Lookout is disabled, as the web app and the docs already did.
- Failed MCP token checks are limited per IP before the token lookup (`mcp.failed_per_minute`, 30): above that, 429 with `Retry-After`. Successful requests are not counted. A shared `LOOKOUT_MCP_TOKEN` shorter than 32 characters logs a warning once a day.
- Alert channels: changing a webhook's URL drops its stored signing secret unless a new one is sent. Slack URLs must start with `https://hooks.slack.com/`, Discord URLs with `https://discord.com/api/webhooks/` or `https://discordapp.com/api/webhooks/`. Generic webhooks may not point at `localhost` or a literal private, loopback, link-local or reserved IP (names are not resolved).
- The Lookout page is sent with `X-Frame-Options: DENY` and `Content-Security-Policy: frame-ancestors 'none'`.
- The SPA escapes the period label, issue status and priority, and HTTP method classes too (defence in depth; none was exploitable).

### Changed

- The assignee list checks at most the first 2,000 users by name against the gate when no `assignableUsersUsing()` scope is set, and returns at most 200.
- Logs can be paged through the first 10,000 entries; deeper pages answer 422.
- The MCP page no longer claims tokens can ignore or reopen issues: the only write tool is `resolve_issue`.
- README: a Security section (own-route exclusion, Nightwatch redaction when running in parallel, one access level for reading and settings, what viewers see).

## [0.1.2] - 2026-11-19

### Changed

- Fonts are bundled: Inter and Geist Mono (variable, latin, latin-ext and cyrillic subsets, SIL OFL 1.1) ship in `dist/fonts` and are served from the package next to `app.js`. The dashboard no longer loads anything from Google Fonts.

## [0.1.1] - 2026-11-19

### Added

- `mcp.middleware`: the middleware after the MCP token check. `null` (the default) keeps `ThrottleRequests` with `mcp.rate_limiter`, so existing installs are unchanged; a list replaces it, for apps with their own limiter.
- `mcp.tokens_connection` (`LOOKOUT_MCP_TOKENS_CONNECTION`): the connection of the MCP tokens table. On another connection than the users table the table gets an index on `user_id` and no foreign key, and token owners are still loaded from the users connection.
- `mcp.user_id_type` (`bigint` or `int`): the type of `user_id` in the tokens table. `null` reads `users.id` when the migration runs.
- README screenshots, a comparison with similar tools, CI on PHP 8.3 to 8.5 with Laravel 12 and 13, contributing and security guides, issue templates.

### Fixed

- The MCP tokens migration failed on MySQL apps whose `users.id` is `INT UNSIGNED`: `user_id` was always `BIGINT`, and MySQL refused the foreign key. It now follows `users.id`.
- Issue numbers show as `#123`. They carried a hard-coded `AF-` prefix from the app Lookout was extracted from.

## [0.1.0] - 2026-11-19

First release, extracted from the monitoring app of [AssetFeed](https://assetfeed.com/search).

### Added

- Monitoring UI over NightOwl telemetry:
  - dashboard;
  - requests and routes with per-request traces;
  - jobs, commands and scheduled tasks;
  - queries with N+1 detection;
  - exceptions, logs, mail, notifications, cache and outgoing HTTP;
  - a per-user view.
- Issues: status, priority, assignee, description, comments, bulk actions, activity history, and `lookout:auto-resolve` (alias `nightowl:auto-resolve`), scheduled daily.
- Settings for NightOwl performance thresholds and alert channels (webhook, Slack, Discord).
- Access through the `viewLookout` gate, with an optional Nova mode that reuses Nova's middleware and adds a sidebar link (`Lookout\Nova\LookoutMenu`).
- MCP server (`/mcp/lookout`, needs `laravel/mcp`) with six tools:
  - `list_issues`, `get_issue`, `slow_routes`, `slow_queries`, `failed_jobs`, `resolve_issue`;
  - personal tokens, read-only unless allowed to resolve;
  - a shared token for automation;
  - a rate limit per credential.
- A prebuilt SPA served from the package (no npm), publishable with `--tag=lookout-assets`.
- Everything app-specific is configurable: path, domain, connection, user model, assignee scope, setting store, branding, MCP names, token table and prefix.

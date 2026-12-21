# Sentinel

[![CI](https://github.com/bleedingdeacons/sentinel/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/bleedingdeacons/sentinel/actions/workflows/ci.yml)
[![Semgrep](https://github.com/bleedingdeacons/sentinel/actions/workflows/semgrep.yml/badge.svg?branch=main)](https://github.com/bleedingdeacons/sentinel/actions/workflows/semgrep.yml)
[![Coverage Status](https://coveralls.io/repos/github/bleedingdeacons/sentinel/badge.svg?branch=main)](https://coveralls.io/github/bleedingdeacons/sentinel?branch=main)
![PHPStan](https://img.shields.io/badge/dynamic/yaml?url=https%3A%2F%2Fraw.githubusercontent.com%2Fbleedingdeacons%2Fsentinel%2Fmain%2Fphpstan.neon.dist&query=%24.parameters.level&label=PHPStan&prefix=level%20&color=brightgreen)
![PHPCS](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fraw.githubusercontent.com%2Fbleedingdeacons%2Fsentinel%2Fmain%2F.phpcs.xml.dist&query=%2Fruleset%2Frule%5B1%5D%2F%40ref&label=PHPCS&color=brightgreen)
![Version](https://img.shields.io/badge/version-3.21.1-blue)
![PHP](https://img.shields.io/badge/php-8.6%2B-777bb4)
![Licence](https://img.shields.io/badge/licence-MIT%20(Modified)-green)

**Dashboard widget displaying the activation status and version of each Intergroup plugin.**

Sentinel adds a WordPress admin dashboard widget that monitors the health of the Intergroup plugin suite — Unity, Scrutiny, Integrity, Concordance, and Amber. It shows each plugin's version and active/inactive status at a glance, with automatic AJAX refresh when plugins are activated or deactivated.

**License:** MIT (Modified — see [License](#license))
**Author:** [The Bleeding Deacons](mailto:thebleedingdeacons@gmail.com)

---

## Table of Contents

- [Features](#features)
- [Installation](#installation)
- [Requirements](#requirements)
- [Usage](#usage)
- [Architecture](#architecture)
- [Building for Production](#building-for-production)
- [License](#license)

---

## Features

- **Plugin status dashboard** — a single widget on the WordPress admin dashboard showing version and activation status for every monitored Intergroup plugin.
- **Automatic refresh** — the widget updates via AJAX whenever a monitored plugin fires its `loaded` action or is activated/deactivated, without requiring a full page reload.
- **No dependencies** — the dashboard and logger need no other plugin; it initialises on `plugins_loaded` at priority 5 and monitors whatever Intergroup plugins happen to be installed.
- **Monitor** — the server side of the Monitor app, moved from Reach: handset sign-in (Google, Microsoft, Facebook or password), sealed push alerts over Firebase, acknowledgement, replies and the member directory, all under `sentinel/v1`. Optional: it boots only when Unity is active, needs Scrutiny for audit logging, and stands down with `SENTINEL_MONITOR_KILL`. Configured under **Sentinel → Monitor Settings**.
- **Error alerts** — when a log entry (or a PHP fatal) matches a rule, the Monitor handsets an admin has opted in on **Sentinel → Monitor Devices** are paged. Rules on **Sentinel → Monitor Settings** pick the plugin (log channel, or `*` for any) and the level an alert starts from, ring it red, yellow or blue (or not at all), and set a timeout that holds repeats of the same error back; a plugin's own rule overrides the `*` rules for the levels it covers. Repeats are counted and reported, and an hourly cap covers all rules. Only the channel, level, message and file are sent, never the log context. Works when Unity is down.
- **Journal** — durable JSON records, kept apart from the log. Any plugin can call `wp_journal()` or use the `HasJournal` trait with JSON text or a PHP object; each entry gets a uuid and a site-time timestamp, and **Sentinel → Journal** lists them by channel.
- **MCP server** — the log and the journal over the Model Context Protocol, so an assistant such as Claude can summarise and search what the suite has logged and recorded. See [MCP server](#mcp-server).
- **Lightweight** — minimal footprint; a single dashboard widget class with bundled CSS and JS.

---

## Installation

### From a .zip archive

1. Download or build the `sentinel.zip` archive.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**.
3. Upload the `.zip` file and click **Install Now**.
4. Activate the plugin.

### Manual installation

1. Clone or copy the `sentinel` directory into `wp-content/plugins/`.
2. Activate the plugin from the WordPress admin.

No configuration is required. The dashboard widget appears automatically once the plugin is active.

---

## Requirements

- **WordPress** 6.0+
- **PHP** 8.6+

The dashboard and logger do not depend on any other Intergroup plugin — they simply monitor whichever ones are installed. The Monitor module additionally needs **Unity** and **Scrutiny** active, and bundles the **Guardian** OAuth library in `vendor/`. The MCP server's API key comes from the bundled **Warden** library.

---

## Usage

Once activated, a **Plugin Status** widget appears on the WordPress admin dashboard. It lists the following plugins with their version and active/inactive badge:

- Unity
- Scrutiny
- Integrity
- Concordance
- Amber

The widget listens for the `unity/loaded`, `scrutiny_loaded`, `integrity_loaded`, `concordance/loaded`, and `amber/loaded` action hooks, as well as the core `activated_plugin` and `deactivated_plugin` hooks, and refreshes its display automatically.

---

## Architecture

Sentinel is intentionally minimal — a dashboard widget backed by a thin plugin bootstrap and a shared PSR-3 logger that writes to a dedicated database table (`wp_sentinel_log_entries`).

```
sentinel/
├── Sentinel.php                     # Plugin bootstrap, hook registration & WP-CLI commands
├── composer.json                    # Dependencies & PSR-4 autoloading
├── build.php                        # Cross-platform build/packaging script
├── uninstall.php                    # Cleanup on plugin deletion
├── assets/
│   ├── dashboard.css                # Widget styles
│   ├── dashboard.js                 # AJAX refresh logic
│   ├── journal.css                  # Journal page styles
│   ├── log-viewer.css               # Log viewer page styles
│   └── log-viewer.js                # Log viewer AJAX refresh
└── src/
    ├── Plugin.php                   # Initialisation (admin-only)
    ├── Admin/
    │   ├── DashboardWidget.php      # Widget registration, rendering & AJAX endpoint
    │   ├── JournalListTable.php     # The journal entries, as a WP_List_Table
    │   ├── JournalPage.php          # Sentinel → Journal admin page
    │   ├── LogExport.php            # The log as searchable text, for the Download button
    │   ├── LogViewerPage.php        # Sentinel → Logs admin page
    │   └── SettingsPage.php         # Settings → Sentinel options page
    ├── Journal/
    │   └── HasJournal.php           # Convenience trait for other plugins
    ├── Logger/
    │   ├── sentinel-logger.php     # Shared mu-plugin (deployed to mu-plugins/): logger and journal
    │   ├── HasLogger.php            # Convenience trait for other plugins
    │   └── LoggerManager.php        # Deploy/remove lifecycle for the mu-plugin
    ├── Mcp/                         # MCP server over the log and journal (sentinel/v1/mcp)
    │   ├── McpModule.php            # Boot and the tool registry
    │   ├── McpController.php        # REST transport and API-key auth
    │   ├── Server.php               # JSON-RPC dispatch
    │   ├── Store/                   # Log and journal queries
    │   └── Tools/                   # One class per tool
    └── Monitor/                     # Server side of the Monitor app (optional; boots on unity/loaded)
        ├── Plugin.php               # Boot, routes, cron, the 503 guard
        ├── MonitorServices.php      # Unity-free services (settings, repositories, FCM)
        ├── Admin/ Alerts/ Auth/ Core/ Devices/ Rest/
```

### Logging

The shared logger (`sentinel-logger.php`) is deployed as a must-use plugin and stores all log entries in the `{prefix}_sentinel_log_entries` database table.

Log entries are buffered in memory during each request and flushed to the database in a single bulk INSERT — either when the buffer is full, at shutdown, or via a manual flush. This reduces per-entry DB overhead significantly.

Key configuration constants for `wp-config.php`:

| Constant | Default | Description |
|---|---|---|
| `SENTINEL_LOG_ENABLED` | `true` | Master on/off switch |
| `SENTINEL_LOG_LEVEL` | `debug` | Minimum severity to record |
| `SENTINEL_LOG_MAX_ROWS` | `10000` | Max rows kept (oldest pruned automatically) |
| `SENTINEL_LOG_BUFFER_SIZE` | `50` | Entries buffered in memory before auto-flushing to DB |

The suite's plugins write to the log through [Scribe](https://github.com/bleedingdeacons/scribe), a small library each of them ships, so they do not depend on Sentinel. The must-use plugin attaches Sentinel to Scribe as the default logger as soon as the first plugin that ships Scribe has loaded. Like `wp_log()`, this keeps working while Sentinel is deactivated. A logging plugin that attaches itself with `\Scribe\LoggerRegistry::bind()` is used in Sentinel's place.

**Sentinel → Logs** groups the entries by channel and level. Its **Download** button saves the entries, latest first, as a text file laid out for searching: one entry per line, with named fields in a fixed order, so an editor's find or `grep` always returns the whole entry.

```
2026-12-16 09:30:00 level=error channel=unity request=a1b2c3d4 type=AJAX id=12 memory=2MB message=Save failed context={"post":7}
```

Searching for `level=error channel=unity` finds one channel's errors, and `request=a1b2c3d4` everything that request logged. Times are UTC, and a line break inside an entry is written as `\n`. The last line gives the number of entries; a file without it was cut short.

**Exclude deprecations**, ticked by default, leaves PHP's and WordPress's deprecations out of the file, and the top of the file says how many. Untick it to download every entry.

**WP-CLI commands:**

```bash
wp sentinel deploy-logger   # Deploy/update the mu-plugin
wp log tail                 # Show recent entries (--lines=50 --channel=unity --level=error)
wp log clear                # Truncate the log table
wp log table                # Print the full table name
wp log flush                # Flush the in-memory buffer to the database immediately
```

### Journal

The journal shares the mu-plugin with the logger but not its table: entries go to `{prefix}sentinel_journal`, one row each, written immediately and never pruned.

| Column | Type | |
|---|---|---|
| `id` | `char(36)` | RFC 4122 v4 uuid, the primary key |
| `recorded_at` | `datetime(6)` | Site time (`wp_timezone()`, Settings → General), to the microsecond |
| `channel` | `varchar(100)` | Who wrote it, sanitised like a log channel |
| `data` | `json` | The entry |

```php
// Anywhere, once the mu-plugin is deployed:
$id = wp_journal('unity', ['event' => 'shift_swapped']);

// Or through the trait, which no-ops (returns null) without the mu-plugin:
class MyPlugin {
    use \Sentinel\Journal\HasJournal;

    protected static function journalChannel(): string {
        return 'my-plugin';
    }
}

MyPlugin::journal('{"event":"shift_swapped"}');           // JSON text, stored as given
MyPlugin::journal((object) ['event' => 'shift_swapped']); // or a PHP object (or array), json_encode()d
```

Both return the new entry's uuid, or `null` when nothing was recorded — a string that is not valid JSON, a value `json_encode()` refuses, or a failed insert. Neither throws; the reason is logged on the same channel. The `sentinel_journal_recorded` action fires with the id, channel and stored JSON after each write. Like `HasLogger`, a sibling plugin keeps its own copy of the trait in its own namespace.

**Sentinel → Journal** is a standard WordPress admin list: newest first, 50 to a page, sortable by time or channel, filterable by channel, with each entry's JSON pretty-printed under a disclosure. It is read-only: there is no clear button.

### MCP server

Sentinel serves an MCP (Model Context Protocol) endpoint over the log and the
journal at `/wp-json/sentinel/v1/mcp`. It is ported from Promises' server and
works the same way: MCP revision 2026-07-28, stateless, one JSON-RPC request
per `POST`, tools only. It needs no other plugin, like the logger itself.

**Sentinel → MCP** issues the API keys (Argon2id-hashed in the
non-autoloaded `sentinel_mcp_settings` option, each shown once), shows the
endpoint and the command that connects Claude Code. A client with a key can
read the log and the journal and add journal entries (from 3.10.0; before
that, adding entries needed **Allow journal entries** ticked). Without a key
the endpoint rejects every request.
Clients send the key as `Authorization: Bearer <key>` or `X-API-Key`.

**Only HTTPS** (from 3.9.0): a request that is not `is_ssl()` is refused with
403, before its key is checked, and told to replace the key it may have sent
in clear. `define('SENTINEL_MCP_ALLOW_HTTP', true)`, or a site whose
`wp_get_environment_type()` is `local`, allows plain HTTP for development.
Behind a proxy that terminates TLS, the site needs the usual
`HTTP_X_FORWARDED_PROTO` line in `wp-config.php`, as its admin already does.

**Failed attempts are throttled** (from 3.9.0, with Warden 1.1's
`FailureThrottle`): after 20 failures from one `REMOTE_ADDR` in a 15-minute
window, that address gets 429 with `Retry-After` until the window turns,
without its key being verified — every key-shaped guess otherwise costs a
64 MiB Argon2id verify. The failure that spends the budget is logged once
("MCP client blocked after repeated failures"); the refusals after it are not,
so a flood cannot push real entries out of the capped log.

**Several keys, each with its own timer** (from 3.12.0, with Warden 1.3's
`KeySet`): give each person or machine a labelled key of its own. Each key
disables itself when its auto-disable period runs out — 1 hour, 8 hours, 1, 7,
30 (the default), 90 or 365 days, or never — counted from when it was added or
last enabled, and the page shows the time left. A key that has disabled itself
stays off until **Enable** is pressed, which restarts the full period; a key
can also be disabled by hand, and **Revoke** deletes it. A request with a key
that is off gets 401 `sentinel_mcp_key_disabled` or
`sentinel_mcp_key_timed_out`, naming the key, so its holder knows to press
Enable; a wrong key still gets the ordinary `sentinel_mcp_unauthorized`.
The page also shows when each key was last used.

The single key of 3.11 and earlier moves into the list on first use as
"Original key", with a period matching its old lifetime (three months unless
changed) counted from then. A key the old lifetime had already expired on a
site running 3.11, which enforced it, comes across disabled; on a site that never
enforced a lifetime, a key of any age keeps working. (3.11.0's **Key lifetime** setting is gone.)

The key code is the suite's **Warden** library (`bleedingdeacons/warden`,
bundled in `vendor/` like Guardian): `McpSettings` implements Warden's
`KeySetStorage`, the keys panel is its `KeySetAdminSection`, and every
route's `permission_callback` goes through its `OncePerRequest`, because
WordPress calls that callback again from `rest_send_allow_header()` and would
otherwise verify each request three times.

| Tool | |
|---|---|
| `sentinel_log_summary` | Entries per channel and level, and the span the log still holds |
| `sentinel_log_query` | Search by channel, minimum level, text in message or context, UTC window, request id |
| `sentinel_log_get` | One entry with its whole context, decoded |
| `sentinel_journal_summary` | Journal channels with counts and first/last times |
| `sentinel_journal_query` | Search by channel, text anywhere in the JSON, site-time window |
| `sentinel_journal_get` | One entry by uuid |
| `sentinel_journal_record` | Adds a permanent entry on the `mcp` channel |

The tool registry is the permission model, as in Promises: a tool that is not
registered is not listed and cannot be called. Log times are UTC (the logger
stamps them with `gmdate()`), journal times are site time, and the tools name
the clock in every time field. List results truncate long log context; journal
`data` is returned as the database's JSON text — not re-encoded by PHP, but
normalised by MySQL's `json` column on write (key order, spacing, numbers as
doubles).
The record tool cannot choose its channel, so nothing over MCP can write as a
plugin.

`GET /wp-json/sentinel/v1/mcp/health` (same key) answers with the version and
the registered tool names. `define('SENTINEL_MCP_KILL', true)` in
`wp-config.php` stops the routes being registered at all.

#### Claude Code plugin

`claude-plugin/` is a Claude Code plugin that connects to this server; the
repository root's `.claude-plugin/marketplace.json` publishes it. Neither is
part of the WordPress build.

```
/plugin install sentinel --marketplace bleedingdeacons/sentinel
```

Claude Code asks for the endpoint and the key when the plugin is enabled (the
key is stored as a secret). See [claude-plugin/README.md](claude-plugin/README.md).

#### Several sites at once

One Claude Code session can be connected to several Sentinels — the test
bed, staging, the live site — each added as its own MCP server
(`claude mcp add --scope user --transport http <name> <endpoint> --header …`).
Every site offers the same tool names; Claude Code keeps them apart by
prefixing each with its server's name. So that results are attributed to the
right site, each server names its site (title and home URL, `SiteIdentity`)
at the top of its instructions, in `serverInfo.title` and on `/mcp/health`,
and **Sentinel → MCP** suggests a server name built from the site's address
(`sentinel-aa-bristol-org-amber`), never a bare `sentinel` that a second
site's command would overwrite.

### Settings

Navigate to **Settings → Sentinel** to configure uninstall behaviour:

| Option | Default | Description |
|---|---|---|
| Drop log and journal tables on uninstall | **Off** | When checked, deleting Sentinel from the Plugins page will also drop the `sentinel_log_entries` and `sentinel_journal` tables and all stored entries. When unchecked (the default), both are preserved so other Bleeding Deacons plugins can continue to use them. |

---

## Building for Production

The included `build.php` script packages the plugin into a distributable `.zip` archive, stripping development files.

```bash
# Production build
php build.php build:production

# Development build (includes tests)
php build.php build:dev

# Clean the build directory
php build.php clean
```

You can override the version number with `--version=X.X` and add `--clean` to wipe the build directory before packaging.

---

## Testing

Install the dev dependencies and run the suite from the plugin directory:

```bash
composer install
```

| Command | Description |
|---|---|
| `composer test` | Run the Pest test suite |
| `composer phpstan` | Run PHPStan static analysis |

The suite is written in [**Pest**](https://pestphp.com) (on PHPUnit) with **Mockery** and
[**bleedingdeacons/wp-mocks**](https://github.com/bleedingdeacons/wp-mocks) —
the suite's shared WordPress test doubles, a state-backed stub layer over Brain
Monkey. Line coverage is
reported to [Coveralls](https://coveralls.io/github/bleedingdeacons/sentinel?branch=main)
on every CI run — see the coverage badge at the top of this file.

---

## License

MIT License (Modified) — Copyright © 2025 The Bleeding Deacons.

This software is provided under the standard MIT license with one additional restriction: the licensee may not sell the Software, alone or as part of an aggregate software distribution containing the Software.

See [LICENSE](./LICENSE) for the full text.

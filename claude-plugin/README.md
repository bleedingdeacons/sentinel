# Sentinel for Claude Code

A Claude Code plugin that connects Claude to a WordPress site's **Sentinel log
and journal**, through the MCP server Sentinel serves at
`/wp-json/sentinel/v1/mcp`.

## Install

1. On the site, open **Sentinel → MCP** and generate an API key. Copy it — it
   is shown once.
2. In Claude Code:

   ```
   /plugin install sentinel --marketplace bleedingdeacons/sentinel
   ```

   or, from a local checkout:

   ```
   /plugin marketplace add C:\Data\dev\sentinel
   /plugin install sentinel@sentinel
   ```

3. Claude Code asks for the two settings when the plugin is enabled:

   | Setting | Value |
   |---|---|
   | Sentinel MCP endpoint | The URL shown on Sentinel → MCP |
   | API key | The `snt_…` key (stored as a secret) |

   Change them later with `claude plugin configure sentinel`.

The plugin connects **one** site. To connect several, skip it and add each
site as its own server, as below.

## Several sites in one session

Add each Sentinel as a separate MCP server with its own name and key. Each
site's **Sentinel → MCP** page shows the command, already filled in, with a
name taken from the site's address (so a test copy and the live site never
share one):

```
claude mcp add --scope user --transport http sentinel-test https://aa-bristol.org/amber/wp-json/sentinel/v1/mcp --header "Authorization: Bearer snt_…"
claude mcp add --scope user --transport http sentinel-live https://aa-bristol.org/wp-json/sentinel/v1/mcp --header "Authorization: Bearer snt_…"
```

Any names work, as long as they differ. Claude Code prefixes every tool with
its server's name — `mcp__sentinel-test__sentinel_log_query`,
`mcp__sentinel-live__sentinel_log_query` — so one session can query each site
separately or compare them. Every server also opens its instructions with the
site it belongs to (from 3.8.0), and `/mcp/health` reports it, so results are
attributed to the right site.

`claude mcp list` shows each server and whether it connects; new servers
appear in sessions started after they are added. Remove one with
`claude mcp remove sentinel-test -s user`.

## Tools

| Tool | What it does |
|---|---|
| `sentinel_log_summary` | Entries per channel and level, and how far back the log reaches |
| `sentinel_log_query` | Search the log by channel, minimum level, text, UTC time window or request id |
| `sentinel_log_get` | One log entry with its full, decoded context |
| `sentinel_journal_summary` | Journal channels with counts and first/last times |
| `sentinel_journal_query` | Search the journal by channel, text in the JSON, or site-time window |
| `sentinel_journal_get` | One journal entry by uuid |
| `sentinel_journal_record` | Add an entry on the `mcp` channel — only when **Allow journal entries** is ticked on Sentinel → MCP |

Log times are UTC; journal times are the site's timezone. The server tells
Claude so in its instructions.

The endpoint must be `https://`: plain HTTP is refused. After 20 failed key
checks in 15 minutes, an address is refused (429) until the 15 minutes are up.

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

Without the plugin, the same server can be added directly:

```
claude mcp add --transport http sentinel https://example.org/wp-json/sentinel/v1/mcp --header "Authorization: Bearer snt_…"
```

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

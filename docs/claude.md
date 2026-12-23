# Claude access (v1.22.0)

Lets Claude (or any script) work in Leads without the browser login, through an **access key**. One list of tools
(`src/Api.php`) is served two ways:

- **MCP server**: `POST https://leads.4-return.com/mcp` (JSON-RPC, "streamable HTTP", answers are plain JSON, no event stream).
- **JSON API**: `POST https://leads.4-return.com/api/v1/<tool>` with a JSON object of arguments; `GET /api/v1/tools` lists them.

Both need `Authorization: Bearer lk_…` (or `X-Api-Key: lk_…`). Tool errors come back as HTTP 200 with
`{"ok": false, "error": …}` (MCP: `isError: true`), because IIS replaces the body of 4xx/5xx answers.

## Keys

Admin › **Claude access**: name a key, tick **Can approve Tracerfy traces** only for a key that may spend, and copy
the key (shown once; only its SHA-256 is stored, migration 027). Revoke stops it at once. A key acts as the admin who
made it: changes go to the activity log as `api_<tool>` with the key's first characters.

## Tools

| Tool | Kind | What |
|---|---|---|
| `dashboard` | read | Counts, credits, auto mode, pipeline, top 10 leads (per workspace, 1 = Home Detroit, 2 = Kortwin) |
| `search_leads` | read | The Leads page filters (motivators all/any/none, stack, score, status, view, traced, texted, county, zip, saved list), paged, max 100 |
| `get_lead` | read | Property, signals, owners with phones (DNC/opt-out) and emails, last 30 texts, status/notes timeline |
| `saved_lists`, `jobs`, `sms_status`, `sms_failures`, `sms_by_source`, `tracerfy_status`, `dm_retry_status`, `dm_credits` | read | Lists with counts; scheduled jobs; today's texting, goal, budget, follow-ups due; one day's failed texts by Telnyx error, step, phone type and hour; texts, delivery, replies and Podio by number source (Tracerfy vs DealMachine); Tracerfy misses, balance, jobs, Claude's spend today; the DealMachine retry that runs before Tracerfy |
| `update_lead` | write | Status and/or note (same as the lead page) |
| `tracerfy_quote` | read | At-most cost of tracing the best N misses (nothing approved) |
| `tracerfy_approve` | spend | Approves that trace; the cron sends it within 10 minutes |
| `tracerfy_cancel` | write | Cancels a job not sent yet |

Not offered: texting sellers, auto mode, deleting, Podio, DealMachine traces, admin settings and keys.

## Spending rules

`tracerfy_approve` works only when all of these hold:

1. the key has **can spend**;
2. `max_cost` equals the current `tracerfy_quote` (so a yes given to one quote can't approve a bigger job);
3. today's Claude-approved at-most cost plus this job stays under **Claude daily spending cap** (Admin, setting
   `api_spend_daily_cap`, default $25, Detroit day; cancelled jobs don't count).

The tool descriptions and the MCP `instructions` tell Claude to show the quote and get the person's yes in chat first.

## Connecting

- **Claude Code projects (cloud)**: leads.4-return.com is already on the environment's network allowlist. Put the key
  in the project's cloud environment (Network secrets for `leads.4-return.com`, or an environment variable
  `LEADS_API_KEY`); Claude then calls the JSON API with curl.
- **Claude Code on a computer**: `claude mcp add --transport http leads https://leads.4-return.com/mcp --header "Authorization: Bearer lk_…"`
- **claude.ai connector** (chat, phone): custom connectors sign in with OAuth, which Leads doesn't serve yet (next step).

Quick check: `curl -s -H "Authorization: Bearer $LEADS_API_KEY" -H 'Content-Type: application/json' -d '{}' https://leads.4-return.com/api/v1/dashboard`

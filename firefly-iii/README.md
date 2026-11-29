# firefly-iii

Plugin for operating a [Firefly III](https://firefly-iii.org/) personal-finance instance from an AI assistant. Covers the full agentic surface: read entities, run insight aggregates, create/update transactions safely, and audit categorization in batch.

## What it ships

- **MCP server registration** (`.mcp.json`) — HTTP transport, Bearer auth via `${FIREFLY_PAT}`, URL via `${FIREFLY_URL}`, plus optional Cloudflare Access service-token headers.
- **Skill** `firefly-iii` (`skills/firefly-iii/`) — teaches the assistant when to consult Firefly (any finance / money / spending / budget / balance / transaction question) and how to wield the 61-tool surface efficiently. Includes references for the full tool catalog, common workflow recipes, and known gotchas.
- **Slash commands** namespaced under `/firefly-iii:`:
  - `/firefly-iii:summary [period]` — one-shot financial digest
  - `/firefly-iii:spending <period> [category]` — spending breakdown
  - `/firefly-iii:budget [period]` — budget vs actual
  - `/firefly-iii:new` — guided transaction creation
- **Agent** `firefly-iii:transaction-reviewer` — batch categorization audit with deterministic idempotency keys.

## Tool surface

61 tools: entity reads (`list-*` / `get-*` for accounts, transactions, budgets, categories, tags, rules, rule groups, bills, piggy banks, webhooks), `search-transactions`, `match-transactions` (match already-parsed external rows to existing transactions), aggregates (`summary-basic`, `insight-expense`, `insight-income`, `chart-data`, `account-balance`), `health` (versions, user, features, write access), transaction writes (create withdrawal/deposit/transfer, update, convert, delete, bulk create with dry run and duplicate skipping), `classify-transactions` (bulk category/budget/bill/tags/notes edits with a dry-run preview), rule tooling (`create-rule`, `update-rule`, `delete-rule`, `create-rule-group`, `update-rule-group`, `test-rule`, `apply-rule`), and account/category delete. Every other area has an `<area>-read` (list/get) and `<area>-write` (create/update/delete) pair on Firefly's own REST API: budgets (with budget limits and available budgets), bills/subscriptions, piggy banks (add/remove money), recurring transactions (trigger), currencies and exchange rates, attachments, transaction links and link types, object groups, plus `tags-write`, `categories-write` and `accounts-write` (each with merge), `webhooks-write` and `export-transactions` (CSV). The full per-tool reference lives in [`skills/firefly-iii/references/tools.md`](skills/firefly-iii/references/tools.md).

Four workflow prompts, offered by most clients as slash commands: `classify-transactions-prompt` (search, dry-run preview, apply), `import-transactions-prompt` (match file rows, bulk-create dry run, create, reconcile), `monthly-audit-prompt` (read-only month review) and `data-cleanup-prompt` (duplicate and unused categories, tags and counterparties, unclassified transactions). See the Prompts section of [`tools.md`](skills/firefly-iii/references/tools.md).

Output is tuned for token budgets:

- Transactions, accounts, rules and rule groups return compact rows; nulls and empty values are omitted everywhere. `compact: false` returns every attribute, `verbose: true` the raw JSON:API document, `include_nulls: true` keeps nulls.
- Transaction reads take `fields` (pick row keys) and `description_max` (default 120, 0 = no cap).
- `search-transactions` and `list-transactions` take `aggregate: true` (count and per-currency sums over every match, optional `group_by`, `include_categories` / `exclude_categories`, `rows: false` for the aggregate only). `list-tags` / `get-tag` take `with_stats: true`.
- Lists page with `page` / `limit` (default 25, max 200) and report `meta.has_more` / `meta.next_page`. Out-of-range or unknown arguments return `{"error":"invalid_argument",...}`.
- Writes report any account, category or tag they created in `meta.created`; `create_missing: false` makes an unknown name an error instead. `update-transaction` and `classify-transactions` take `if_unmodified_since` (the `updated_at` you read via `fields: ["updated_at"]`) and refuse to overwrite a newer change.
- Resources: catalogs (`firefly-iii://catalogs/*`), user snapshots (`firefly-iii://user/*`, with a paged `firefly-iii://user/accounts?page=&limit=&type=&query=` variant), and `firefly-iii://help/search` for the search syntax.

## Requirements

A Firefly III instance with the MCP endpoint enabled (`allow_mcp=true`, default). The endpoint ships with Firefly III v6.7.0+; if you're on v6.6.x or earlier, upgrade to pick it up.

The server speaks MCP revision `2026-07-28` (stateless: `server/discover`, protocol version and client capabilities in every request's `_meta`) and still serves clients that open with `initialize` on `2025-11-25`, `2025-06-18` or `2025-03-26` (a `2024-11-05` client is offered `2025-11-25`). A reverse proxy in front of the endpoint must forward the `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name` request headers unchanged: on `2026-07-28` requests a missing or mismatched header is a `400` with JSON-RPC error `-32020`. Requests carrying a browser `Origin` other than loopback or `APP_URL` get a `403`; list extra origins in `MCP_ALLOWED_ORIGINS` (comma-separated).

There is one endpoint, `$FIREFLY_URL/api/v1/mcp`, with every tool: connect one connector to it and delete any `?toolset=admin` connector.

**Tokens need an MCP scope.** `mcp:use` allows every tool; `mcp:read` allows read-only tools and resources; `mcp:write` allows every other tool. A call outside the token's scope gets a `403` with `WWW-Authenticate: Bearer error="insufficient_scope", scope="…"`; every token still sees the full tool list. A new Personal Access Token (Firefly → Options → Profile → OAuth) carries `mcp:use` automatically, and so does an OAuth sign-in that asks for no scope. **Breaking change:** a PAT created before this version has no scope and gets a `401` on `/api/v1/mcp`. Create a new PAT once after deploying, and replace `FIREFLY_PAT` with it. The REST API checks no scopes, so it accepts both old and new PATs.

**Do not cache routes** (`php artisan route:cache`). `routes/ai.php` sets the default `mcp:use` scope and registers `mcp:read` / `mcp:write`. With cached routes it does not run on web requests, so new tokens get no `mcp:use` and are refused with a `401`.

An MCP-aware AI assistant capable of loading plugin bundles (skills, commands, agents, `.mcp.json`). The plugin content itself is assistant-agnostic.

## Install

The bundle uses the open Claude Code plugin marketplace layout (`.claude-plugin/marketplace.json` + `firefly-iii/`). Install commands depend on your assistant client. Example (a client supporting `/plugin marketplace`):

```
/plugin marketplace add firefly-iii/firefly-iii
/plugin install firefly-iii@firefly-iii
```

Before launching the assistant, export the connection variables in your shell (typically in `~/.zshrc` or `~/.bashrc`):

```sh
# Firefly III instance
export FIREFLY_URL="https://firefly.example.com"   # base URL, no trailing slash
export FIREFLY_PAT="<your-personal-access-token>"  # from Firefly → Options → Profile → OAuth

# Cloudflare Access service-token credentials (only required if your Firefly host
# sits behind Cloudflare Zero Trust; otherwise leave unset). The FIREFLY_ prefix
# scopes the values to this service so other plugins (e.g. n8n) can use their
# own service tokens via N8N_CF_ACCESS_* etc.
export FIREFLY_CF_ACCESS_CLIENT_ID="<service-token-client-id>"
export FIREFLY_CF_ACCESS_CLIENT_SECRET="<service-token-client-secret>"
```

The plugin's `.mcp.json` references these four variables directly, so the assistant reads them from your environment at MCP-server boot. No keychain prompt, no per-install state.

Restart the assistant session — the MCP server registers automatically and the skill triggers on any finance question.

## Verify

```
curl -sS "$FIREFLY_URL/api/v1/mcp" \
  -H "Authorization: Bearer $FIREFLY_PAT" \
  -H "Accept: application/json, text/event-stream" \
  -H "Content-Type: application/json" \
  -H "MCP-Protocol-Version: 2026-07-28" \
  -H "Mcp-Method: server/discover" \
  -d '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'
```

Success → `result.supportedVersions` contains `"2026-07-28"` and `result._meta["io.modelcontextprotocol/serverInfo"].name = "Firefly III MCP"`.

Older clients use the `initialize` handshake, which still works without the extra headers:

```
curl -sS "$FIREFLY_URL/api/v1/mcp" \
  -H "Authorization: Bearer $FIREFLY_PAT" \
  -H "Accept: application/json, text/event-stream" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"curl","version":"0"}}}'
```

Success → `result.protocolVersion = "2025-11-25"` and `result.serverInfo.name = "Firefly III MCP"`.

## License

MIT.

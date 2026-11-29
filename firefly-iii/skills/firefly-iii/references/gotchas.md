# Gotchas

Edge cases and known quirks. Skim once; come back when something behaves unexpectedly.

## Currency

- **Currency is inherited from the source account on every create-*.** There is no `currency_code` arg. The server uses the asset (or revenue) account's currency. This is intentional — it removes a category of "I accidentally created a USD txn on my EUR account" mistakes.
- **Cross-currency transfers are explicitly rejected.** `create-transfer` errors when source and destination accounts have different currencies. The MCP MVP doesn't support the exchange-rate side of the conversation; cross-currency belongs in the Firefly web UI.
- **Aggregate tools emit per-row currency.** `insight-expense`, `insight-income`, and `chart-data` rows each carry their own `currency_code`. Don't sum across currencies blindly — use `group_by: currency` or surface the multi-currency case to the user. No tool returns a cross-currency grand total.
- **`aggregate` and tag `stats` sums are per currency and positive.** Each `totals` row is `{currency, count, withdrawal, deposit, transfer?, <other type>?, net}`: every type sum is a positive magnitude in the transaction's own currency (foreign amounts are not converted), `net` = deposit − withdrawal, transfers are not in `net`.

## Dates

- **All date args are ISO 8601 (`YYYY-MM-DD`).** No timestamps, no timezones. Convert natural-language inputs ("last Tuesday", "May 17", "yesterday") before calling.
- **`start` and `end` are inclusive.** A range covering one day = `start=2026-05-17 end=2026-05-17`.
- **`search-transactions` injects date operators automatically** when you pass `start`/`end` AND those operators aren't already in the query string. Don't pass them both ways.

## Idempotency

- The key is opt-in. **Always provide one on retries** of a failed `create-*` call. Without it, retries duplicate.
- Keys are scoped per-user. Reusing your key under a different user doesn't collide (Firefly never leaks cross-user data).
- Keys are stored as `mcp_idempotency_key` journal meta — they survive across MCP sessions and across server restarts.
- Max length 128 chars, must be printable ASCII. Server rejects malformed keys.
- Replay returns the original transaction's reduced envelope; the response carries `idempotent_replay: true` so you know it was a replay vs a fresh create.
- **After a timeout on `bulk-create-transactions`**, resend the identical batch with the same keys: if the first call committed, every keyed item comes back `replayed: true` with its original transaction; if it rolled back, the items are created now. Nothing is duplicated either way.
- `update-transaction` is marked `IsIdempotent` by MCP spec, but it does NOT use the idempotency-key mechanism — repeated calls just re-apply the same patch. `delete-transaction` is NOT idempotent: a second call on the same id returns "Transaction not found".

## Account roles

- **Withdrawal:** source must be `asset`, destination must be `expense`. If the destination name doesn't exist, Firefly auto-creates an expense account with that name.
- **Deposit:** source must be `revenue`, destination must be `asset`. Source auto-creation works the same way.
- **Auto-created names are reported.** Every write lists the accounts, categories and tags it created in `meta.created` (absent when nothing was created) — a typo shows up there. Pass `create_missing: false` to get a `missing_names` error instead; nothing is written. Budgets and bills are never auto-created.
- **Transfer:** both source and destination must be `asset`, **same currency**.
- Passing wrong roles surfaces a validation error from `StoreTransactionRequest::rules()`. Surface that error verbatim to the user — it's actionable.

## Concurrent edits

- `update-transaction` (`if_unmodified_since: "<updated_at>"`) and `classify-transactions` (`if_unmodified_since: {"<id>": "<updated_at>"}`) refuse to write a transaction changed after the `updated_at` you read; the error / row status is `conflict`. Get `updated_at` from any transaction read with `fields: ["updated_at"]` (not in the default row). Precision is one second. The check covers that transaction's own row only: an account balance moved by other transactions is not a conflict.

## Deleting accounts

- `delete-account` without `move_to_account_id` on an account that has transactions errors with the transaction count unless `delete_transactions: true` is passed. Prefer `move_to_account_id` to merge duplicates.

## Pagination

- Default page size is 25, maximum 200. `limit` above 200, `page`/`limit` below 1, unknown enum values (e.g. `type=zzz`) and malformed dates are rejected with `{"error":"invalid_argument","field":..,"message":..}` — never silently coerced.
- `meta.pagination` is preserved verbatim. To page forward: when `meta.has_more` is true, refetch with `page=<meta.next_page>`.
- `search-transactions` ignores unknown operators and unbalanced parentheses and lists them in `meta.warnings`; check it before concluding there are no matches. An amount operator with a non-numeric value (`amount_more:abc`) is an error, not a filter on 0.
- `list-transactions` without `type` covers withdrawals, deposits and transfers only; `search-transactions` also finds opening balances and reconciliations. Use `type: all` when comparing their totals.
- Don't iterate every page when an aggregate tool would answer the question — see [recipes.md](recipes.md). `aggregate: true` sums every match, not just the returned page.
- `include_categories` / `exclude_categories` filter the aggregate only; to filter the rows, use query operators (`category_is:`, `-category_is:`).
- `group_by: tag` counts a transaction once in each of its tags, so tag groups can add up to more than the total. Uncategorized / untagged rows fall in the `(none)` group.

## Bulk-create semantics

- Hard cap: 100 items per call. Chunk larger sets.
- All-or-nothing: a single item failure rolls back the whole batch (zero inserts).
- Error response shape: `{ errors: [{ index, errors: { field: [messages] } }, ...] }` — the `index` matches the position in the input array.
- Each item can carry its own `idempotency_key`. If item 5 in a batch was successfully created in a prior partial-retry attempt (impossible under all-or-nothing, but theoretically with future server changes), its key gates the replay.
- `dry_run` and `skip_duplicates` are off by default. An idempotent replay wins over a duplicate skip. With `duplicate_check=amount_date_account`, two items that tie for one existing transaction are both reported `possible_duplicate` and both skipped — check the dry-run plan before writing.

## Matching external rows

- `match-transactions` takes structured rows only; parsing a statement and choosing references is the caller's job.
- Amounts are signed from the account's point of view: a withdrawal matches a negative row amount, a deposit a positive one. A transfer between two scoped accounts matches on the side whose sign agrees.
- A row with an `external_id` that matches nothing falls back to amount + date + account matching.
- Ties are never broken arbitrarily: identical rows against identical transactions come back `ambiguous`.

## Aggregate-tool response shape

- `summary-basic`, `insight-*`, and `chart-data` return `{ data: ..., meta: { ... } }` envelopes **directly** — NOT through the standard JsonApiReducer pipeline.
- `verbose: true` has no effect on aggregate tools (no JSON:API to fall back to); `include_nulls: true` keeps null values.
- Don't expect `meta.pagination` on aggregates — they're not paginated.

## Rules

- Rule triggers are search operators (`firefly-iii://help/search`); a `-` prefix on the type, or `prohibited: true`, negates one. `strict: true` = all triggers must match, `false` (default) = any.
- `create-rule` / `update-rule` reject unknown trigger or action types, missing values for operators and actions that need one, and rules without an active trigger and action.
- `apply-rule` needs a scope (`start`, `end`, `transaction_ids` or `account_ids`) and returns `affected` = transactions it changed. A rule group runs its active rules in order, each on its own: `stop_processing` does not stop the group here (same as the REST API and the web UI's "execute").
- Firefly stores source/destination account changes without `before`; `get-audit-log` fills it from the previous change of the same field on the same transaction and marks it `before_inferred: true`. The first such change stays `null`.

## Feature flags

- `allow_mcp` (instance-wide): when `false`, every MCP call returns `404`. If you start getting 404s on every tool, surface "the admin appears to have disabled MCP on this Firefly instance."
- `allow_webhooks` (instance-wide): when `false`, `list-webhooks` and `webhooks-write` return the same "Webhooks are not enabled" error. Other tools are unaffected.

## Authentication

- Bearer Personal Access Token. The plugin's `.mcp.json` injects `Authorization: Bearer ${user_config.firefly_token}`.
- Token expiry is per Firefly's own PAT lifetime (effectively non-expiring unless revoked). A `401` means the user revoked it or rotated their secret, or the PAT predates the MCP scopes (created before `mcp:use` became the default): tell the user to create a new Personal Access Token.
- Scopes: `mcp:use` = everything, `mcp:read` = read-only tools and resources, `mcp:write` = every other tool. A `403` with `insufficient_scope` names the scope the call needs; the token has to be re-issued with it.
- Tools are scoped to the token owner. The only instance-admin actions are the ones the REST API reserves for owners (currency create/delete, link-type writes).

## Audit logging

Every write logs one line to Firefly's `audit` channel: `{ tool, user_id, transaction_id, idempotent_replay }`. The payload is NOT included. Forensic reconstruction needs DB access — surface this when the user asks "what did the AI do last week".

## Field that's NOT in the schema

The README in places references `currency_code` on create-* — **it is not in the schema** (see "Currency" above). Don't try to pass it.

The MCP surface doesn't expose:
- Available-budget writes (the REST API has none either)
- User / admin operations, OAuth client management

## Area tools (`*-read` / `*-write`)

- They call Firefly's REST API internally, so its rules apply as-is. Where the API insists on fields an update does not change, the tool sends the current ones along so only the passed fields change: `recurrences-write` (the current `transactions`, by id; passing `transactions` replaces the set), `webhooks-write` (`triggers`, `responses`, `deliveries`), exchange-rate updates in `currencies-write` (`rate`), and `links-write` (journal / link-type ids, which the API's link update would otherwise reset).
- **Deletes with dependants need `confirm: true`.** The first call returns the dependant counts (`dependants`) and deletes nothing; ask the user, then repeat with `confirm: true`.
- Transaction links and attachments on transactions use **journal ids**, not the transaction (group) id; take it from `get-transaction` with `compact: false` (`transaction_journal_id` on each split).
- Creating or deleting currencies and writing link types is for instance owners only (REST `api-admin`); other users get an authorization error.
- Merges (`tags-write`, `categories-write`, `accounts-write`) are irreversible: the source is deleted after its transactions move. Accounts merge only into an account of the same type.
- `attachments-write` takes at most 512 KiB of decoded content; `export-transactions` output is capped by `max_bytes` and ends with a `# truncated` line when cut.

For any of those, the user has to go to the Firefly web UI.

## Known MVP limitations (documented in upstream `docs/mcp.md`)

- Cross-currency transfers — see "Currency" above
- English-only — tool descriptions, schema field descriptions, error messages all en_US
- No streaming, no MCP prompts, no admin tools
- No OAuth discovery / dynamic client registration — clients must use a Bearer header
- No rate limiting — inherits REST API posture

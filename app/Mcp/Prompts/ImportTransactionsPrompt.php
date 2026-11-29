<?php

/*
 * ImportTransactionsPrompt.php
 * Copyright (c) 2026 james@firefly-iii.org
 *
 * This file is part of Firefly III (https://github.com/firefly-iii).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace FireflyIII\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

/**
 * Import statement rows into one asset account: the assistant parses the rows, matches them
 * against stored transactions, plans the rest with a bulk-create dry run and writes only after
 * the user confirms; optionally reconciles against the statement's closing balance.
 */
#[Description('Import statement or file rows into one asset account: match existing transactions, dry-run the rest, create after confirmation, optionally reconcile the balance.')]
final class ImportTransactionsPrompt extends Prompt
{
    public function handle(Request $request): Response
    {
        $input = $request->validate([
            'account'           => ['required', 'string'],
            'rows'              => ['required', 'string'],
            'statement_balance' => ['nullable', 'numeric'],
        ]);
        $reconcile = null === ($input['statement_balance'] ?? null)
            ? 'No closing balance was given: skip reconciliation, but offer it at the end.'
            : sprintf('Reconcile: call `account-balance-tool` for the account on the date of the last row and compare it with the statement balance %s. If they differ, list the likely causes: rows left unmatched or ambiguous, and transactions Firefly has on the account in the statement period that no row matched.', $input['statement_balance']);

        return Response::text(<<<MARKDOWN
            Import transactions into Firefly III.

            Account: {$input['account']}

            Rows:
            ```
            {$input['rows']}
            ```

            1. Resolve the account with `get-account-tool` (by name, or by id when it is a number). It must be an asset account; note its currency.
            2. Parse the rows yourself into `{ ref, date (YYYY-MM-DD), amount (signed: negative = money out), currency?, description, external_id? }`. Use the source's own reference as `external_id` when it has one. If a date format is ambiguous (day/month order) or a row does not parse, ask me instead of guessing.
            3. Call `match-transactions-tool` with the rows (at most 200 per call) and `account`. `matched` rows are already in Firefly and are left alone; show `ambiguous` rows with their candidates and ask me; `unmatched` rows are the ones to create.
            4. Build `bulk-create-transactions-tool` items for the unmatched rows (at most 100 per call): money out → `withdrawal` with this account as source and the counterparty as `destination_name`; money in → `deposit` with this account as destination and the counterparty as `source_name`. Give every item its `external_id` when there is one and a deterministic `idempotency_key` (for example a hash of account, date, amount and description).
            5. Call it with `dry_run: true`, `skip_duplicates: true` and `duplicate_check: amount_date_account`. Show would-create and would-skip counts and the planned items; fix or drop rejected items with me.
            6. After my explicit confirmation, repeat the same call with `dry_run: false`. After a timeout, resend the same batch with the same keys: committed items replay instead of duplicating.
            7. {$reconcile}
            MARKDOWN);
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('account', 'Asset account the rows belong to (name or id).', true),
            new Argument('rows', 'The rows to import: CSV with a header, or one transaction per line with date, amount and description.', true),
            new Argument('statement_balance', 'Optional closing balance of the statement, to reconcile the account after the import.'),
        ];
    }
}

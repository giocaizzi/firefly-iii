<?php

/*
 * ClassifyTransactionsPrompt.php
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
 * Bulk classification with a dry-run preview: select by search query, show before/after,
 * apply only after the user confirms, guarded by if_unmodified_since.
 */
#[Description('Classify the transactions a search query selects (category, budget, bill, tags, notes): preview before/after, then apply after confirmation.')]
final class ClassifyTransactionsPrompt extends Prompt
{
    public function handle(Request $request): Response
    {
        ['query' => $query, 'change' => $change] = $request->validate([
            'query'  => ['required', 'string'],
            'change' => ['required', 'string'],
        ]);

        return Response::text(<<<MARKDOWN
            Classify Firefly III transactions.

            Selection (search query): `{$query}`
            Requested change: {$change}

            1. Call `search-transactions-tool` with this query, `aggregate: true` and `fields` including `updated_at`. Report how many transactions match and show a short sample. More than 200 matches: stop and ask me to narrow the query.
            2. Map the requested change onto `classify-transactions-tool` arguments: `category_name`, `budget_name`, `bill_name`, `tags` / `add_tags` / `remove_tags`, `notes` / `append_notes`, `destination_name`, `source_name` or the `clear_*` flags. If a category or tag does not exist yet, say so and pass `create_missing: true` only after I agree.
            3. Call `classify-transactions-tool` with the matched `ids` and `dry_run: true`. Show how many rows would change and a table of before → after per changed field; list rows with status `error` separately with their message.
            4. Wait for my explicit confirmation. Then call `classify-transactions-tool` with the same `ids`, `dry_run: false` and `if_unmodified_since` built from the `updated_at` values of step 1, so a transaction edited in the meantime is reported as a conflict instead of overwritten.
            5. Report the changed, unchanged, conflict and error counts. Totals are per currency; never add amounts of different currencies together.
            MARKDOWN);
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('query', 'Search query selecting the transactions, in Firefly search syntax (resource firefly-iii://help/search).', true),
            new Argument('change', 'What to set, in plain words: e.g. "category Groceries, add tag weekly-shop".', true),
        ];
    }
}

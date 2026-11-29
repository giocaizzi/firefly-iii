<?php

/*
 * DataCleanupPrompt.php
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
 * Find duplicate or unused categories, tags and counterparty accounts and unclassified
 * transactions; every merge or delete is previewed and needs the user's confirmation.
 */
#[Description('Find duplicate or unused categories, tags and expense/revenue accounts and unclassified transactions; preview every merge or delete and apply only after confirmation.')]
final class DataCleanupPrompt extends Prompt
{
    public const array AREAS = ['all', 'categories', 'tags', 'accounts', 'transactions'];

    private const array STEPS = [
        'categories'   => 'Categories: `list-categories-tool` (page through all). Find near-duplicates (case, spelling, singular/plural, language variants) and check their use with `get-category-tool` and `with_stats: true`. Propose merges with `categories-write-tool` `action: merge` and `into`: call it first without `confirm` to get the preview. Unused categories can go with `delete-category-tool`.',
        'tags'         => 'Tags: `list-tags-tool` with `with_stats: true`. Find near-duplicate and unused tags. Merges go through `tags-write-tool` `action: merge` and `into` (preview first, without `confirm`); deletes through `tags-write-tool` `action: delete`.',
        'accounts'     => 'Accounts: `list-accounts-tool` with `type: expense`, then `type: revenue`. Find counterparties that are the same payee under different names. Merges go through `accounts-write-tool` `action: merge` and `into` (same account type only; preview first, without `confirm`).',
        'transactions' => 'Transactions: `search-transactions-tool` with `has_no_category` and `aggregate: true` and `group_by: destination`, to find unclassified transactions and the counterparties they share. Propose a category per counterparty, preview it with `classify-transactions-tool` `dry_run: true`, and suggest a rule (`create-rule-tool`, checked with `test-rule-tool`) for counterparties that keep coming back.',
    ];

    public function handle(Request $request): Response
    {
        $input = $request->validate([
            'area' => ['nullable', 'string', 'in:'.implode(',', self::AREAS)],
        ]);
        $area  = $input['area'] ?? 'all';
        $steps = 'all' === $area ? self::STEPS : [$area => self::STEPS[$area]];
        $list  = implode("\n", array_map(
            static fn (int $index, string $step): string => sprintf('%d. %s', $index + 1, $step),
            array_keys(array_values($steps)),
            array_values($steps)
        ));

        return Response::text(<<<MARKDOWN
            Clean up my Firefly III data ({$area}).

            Look first, change nothing yet:

            {$list}

            Then show one list of proposed changes, grouped by kind (merge, delete, classify, new rule), each with the objects involved and how many transactions it touches. Apply only the changes I confirm, one at a time: repeat each merge with `confirm: true`, run each classification with `dry_run: false`, and report what changed. Never merge accounts of different types or currencies.
            MARKDOWN);
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('area', sprintf('What to clean up: %s (default all).', implode(', ', self::AREAS))),
        ];
    }
}

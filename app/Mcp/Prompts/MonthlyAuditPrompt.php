<?php

/*
 * MonthlyAuditPrompt.php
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

use Carbon\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

/**
 * Read-only review of one month: totals, category breakdown, uncategorized transactions,
 * budgets against their limits and bills that were expected but not paid.
 */
#[Description('Read-only review of one month: income and spending per currency, categories, uncategorized transactions, budgets over their limit and unpaid bills.')]
final class MonthlyAuditPrompt extends Prompt
{
    public function handle(Request $request): Response
    {
        $input = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $month = null === ($input['month'] ?? null)
            ? Carbon::now()->subMonthNoOverflow()->startOfMonth()
            : Carbon::createFromFormat('!Y-m', $input['month']);
        $start = $month->copy()->startOfMonth()->format('Y-m-d');
        $end   = $month->copy()->endOfMonth()->format('Y-m-d');
        $label = $month->format('F Y');

        return Response::text(<<<MARKDOWN
            Audit my Firefly III finances for {$label} ({$start} to {$end}). This is read-only: do not change anything; suggest fixes and let me decide.

            1. `summary-basic-tool` with `start: {$start}` and `end: {$end}`: income, spending, net and bills due.
            2. `list-transactions-tool` with `start: {$start}`, `end: {$end}`, `rows: false` and `group_by: category`: spending and income per category. Then the same with `group_by: currency` when more than one currency shows up.
            3. `search-transactions-tool` with query `has_no_category transaction_type:withdrawal`, `start: {$start}`, `end: {$end}` and `aggregate: true`: how many expenses have no category, with a few examples.
            4. `budgets-read-tool` with `kind: limit`, `start: {$start}` and `end: {$end}`: budgets whose spending exceeds the limit, and by how much.
            5. `bills-read-tool` with `start: {$start}` and `end: {$end}`: bills with a `pay_dates` entry in the month but no matching `paid_dates`.
            6. `summary-basic-tool` for the previous month, to compare spending and income.

            Report: totals per currency (never add amounts of different currencies together), the largest categories, the change against the previous month, the uncategorized count, budgets over their limit and unpaid bills. End with up to five concrete follow-ups (for example a rule for recurring uncategorized descriptions).
            MARKDOWN);
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('month', 'Month to audit as YYYY-MM; default the previous calendar month.'),
        ];
    }
}

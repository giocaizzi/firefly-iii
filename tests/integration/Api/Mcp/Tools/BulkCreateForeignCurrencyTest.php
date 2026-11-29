<?php

/*
 * BulkCreateForeignCurrencyTest.php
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

namespace Tests\integration\Api\Mcp\Tools;

use FireflyIII\Enums\AccountTypeEnum;
use FireflyIII\Mcp\Tools\BulkCreateTransactionsTool;
use FireflyIII\Mcp\Tools\GetTransactionTool;
use FireflyIII\Models\Account;
use FireflyIII\Models\TransactionJournal;
use FireflyIII\User;
use Tests\integration\Api\Mcp\Concerns\EnsuresPassportKeys;
use Tests\integration\Api\Mcp\Concerns\InvokesMcpServer;
use Tests\integration\Api\Mcp\Concerns\SeedsFireflyData;
use Tests\integration\TestCase;

/**
 * bulk-create-transactions with a foreign amount: dry run, write, and the validation that keeps a
 * malformed foreign line from writing anything.
 *
 * @internal
 *
 * @covers \FireflyIII\Mcp\Tools\BulkCreateTransactionsTool
 */
final class BulkCreateForeignCurrencyTest extends TestCase
{
    use EnsuresPassportKeys;
    use InvokesMcpServer;
    use SeedsFireflyData;

    private Account $checking;

    private Account $shop;

    private User $user;

    public function testGivenForeignAmountWhenDryRunningThenPlansWithoutWriting(): void
    {
        $before = TransactionJournal::count();

        $payload = $this->decodeJson($this->invokeTool($this->user, BulkCreateTransactionsTool::class, [
            'dry_run'      => true,
            'transactions' => [$this->item()]
        ]));

        self::assertTrue($payload['data']['dry_run']);
        self::assertSame(1, $payload['data']['would_create']);
        self::assertSame($before, TransactionJournal::count());
    }

    public function testGivenForeignAmountWhenWritingThenTheForeignFieldsAreStored(): void
    {
        $payload = $this->decodeJson($this->invokeTool($this->user, BulkCreateTransactionsTool::class, ['transactions' => [$this->item()]]));
        self::assertSame(1, $payload['data']['created']);

        $id    = $payload['data']['transactions'][0]['transaction']['id'];
        $split = $this->decodeJson($this->invokeTool($this->user, GetTransactionTool::class, ['id' => $id, 'compact' => false]))['data']['transactions'][0];

        self::assertSame('USD', $split['foreign_currency_code']);
        self::assertSame(0, bccomp('27.50', (string) $split['foreign_amount'], 2));
        self::assertSame('EUR', $split['currency_code']);
        self::assertSame(0, bccomp('25.00', (string) $split['amount'], 2));
    }

    public function testGivenForeignAmountWithoutCurrencyWhenBulkCreatingThenNothingIsWritten(): void
    {
        $before = TransactionJournal::count();
        $item   = $this->item();
        unset($item['foreign_currency_code']);

        $this->invokeTool($this->user, BulkCreateTransactionsTool::class, ['transactions' => [$this->item(), $item]])
            ->assertHasErrors(['foreign_currency_code']);
        self::assertSame($before, TransactionJournal::count());
    }

    public function testGivenUnknownForeignCurrencyWhenBulkCreatingThenTheItemIsRejected(): void
    {
        $before = TransactionJournal::count();

        $this->invokeTool($this->user, BulkCreateTransactionsTool::class, [
            'transactions' => [$this->item(), [...$this->item(), 'foreign_currency_code' => 'XXZ']]
        ])->assertHasErrors(['"index":1', 'foreign_currency_code']);
        self::assertSame($before, TransactionJournal::count());
    }

    public function testGivenNonPositiveAmountOrMissingSourceWhenBulkCreatingThenTheItemsAreRejected(): void
    {
        $before = TransactionJournal::count();
        $noSource = $this->item();
        unset($noSource['source_id']);

        $this->invokeTool($this->user, BulkCreateTransactionsTool::class, [
            'dry_run'      => true,
            'transactions' => [[...$this->item(), 'amount' => '0'], [...$this->item(), 'foreign_amount' => '-3'], $noSource]
        ])->assertHasErrors(['"index":0', '"index":1', '"index":2']);
        self::assertSame($before, TransactionJournal::count());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePassportKeysExist();
        $this->user     = $this->createAuthenticatedUser();
        $this->checking = $this->createAccount($this->user, AccountTypeEnum::ASSET, 'Checking');
        $this->shop     = $this->createAccount($this->user, AccountTypeEnum::EXPENSE, 'Shop abroad');
    }

    /**
     * @return array<string, mixed>
     */
    private function item(): array
    {
        return [
            'type'                  => 'withdrawal',
            'source_id'             => $this->checking->id,
            'destination_id'        => $this->shop->id,
            'amount'                => '25.00',
            'foreign_amount'        => '27.50',
            'foreign_currency_code' => 'USD',
            'date'                  => '2026-05-17',
            'description'           => 'Souvenir'
        ];
    }
}

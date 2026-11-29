<?php

/*
 * AdminToolsetWritesHttpTest.php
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

namespace Tests\integration\Api\Mcp;

use Carbon\Carbon;
use FireflyIII\Enums\AccountTypeEnum;
use FireflyIII\Enums\TransactionTypeEnum;
use FireflyIII\Models\Budget;
use FireflyIII\Models\Recurrence;
use FireflyIII\Models\RuleGroup;
use FireflyIII\Models\Webhook;
use FireflyIII\Support\Facades\AppConfiguration;
use FireflyIII\User;
use Tests\integration\Api\Mcp\Concerns\CallsMcpEndpoint;
use Tests\integration\Api\Mcp\Concerns\EnsuresPassportKeys;
use Tests\integration\Api\Mcp\Concerns\SeedsFireflyData;
use Tests\integration\TestCase;

/**
 * The admin-toolset write paths over the real HTTP endpoint (`?toolset=admin`, 2026-07-28
 * requests), as a connector calls them: rule groups, piggy bank money and updates, recurrence,
 * budget and webhook updates.
 *
 * @internal
 *
 * @coversNothing
 */
final class AdminToolsetWritesHttpTest extends TestCase
{
    use CallsMcpEndpoint;
    use EnsuresPassportKeys;
    use SeedsFireflyData;

    private User $user;

    public function testRuleGroupsAreCreatedAndUpdated(): void
    {
        $created = $this->admin('create-rule-group-tool', ['title' => 'Imports', 'description' => 'bank imports']);
        $id      = $created['data']['id'];

        $updated = $this->admin('update-rule-group-tool', ['rule_group_id' => $id, 'title' => 'Bank imports', 'active' => false]);
        self::assertSame('Bank imports', $updated['data']['title']);
        self::assertFalse($updated['data']['active']);
        self::assertSame('Bank imports', RuleGroup::findOrFail($id)->title);
    }

    public function testPiggyBankMoneyAndUpdate(): void
    {
        $savings = $this->createAccount($this->user, AccountTypeEnum::ASSET, 'Savings');
        $revenue = $this->createAccount($this->user, AccountTypeEnum::REVENUE, 'Employer');
        $this->storeTransaction($this->user, [
            'type'           => TransactionTypeEnum::DEPOSIT->value,
            'date'           => Carbon::now()->subDay(),
            'amount'         => '500',
            'description'    => 'Salary',
            'source_id'      => $revenue->id,
            'destination_id' => $savings->id
        ]);
        $id = $this->admin('piggy-banks-write-tool', [
            'action' => 'create',
            'data'   => [
                'name'                      => 'Bike',
                'target_amount'             => '300',
                'start_date'                => '2026-01-01',
                'transaction_currency_code' => 'EUR',
                'accounts'                  => [['account_id' => $savings->id]]
            ]
        ])['data']['id'];

        self::assertSame('40', $this->admin('piggy-banks-write-tool', ['action' => 'add', 'id' => $id, 'account_id' => $savings->id, 'amount' => '40'])['data']['current_amount']);
        self::assertSame('25', $this->admin('piggy-banks-write-tool', ['action' => 'remove', 'id' => $id, 'account_id' => $savings->id, 'amount' => '15'])['data']['current_amount']);
        self::assertSame('25', $this->admin('piggy-banks-read-tool', ['action' => 'get', 'id' => $id])['data']['current_amount']);

        $tooMuch = $this->adminCall('piggy-banks-write-tool', ['action' => 'remove', 'id' => $id, 'account_id' => $savings->id, 'amount' => '26']);
        self::assertTrue($tooMuch['result']['isError']);

        $renamed = $this->admin('piggy-banks-write-tool', ['action' => 'update', 'id' => $id, 'data' => ['name' => 'Road bike', 'target_amount' => '350']]);
        self::assertSame('Road bike', $renamed['data']['name']);
        self::assertSame('350', $renamed['data']['target_amount']);
    }

    public function testRecurrenceIsUpdated(): void
    {
        $asset   = $this->createAccount($this->user, AccountTypeEnum::ASSET, 'Checking');
        $expense = $this->createAccount($this->user, AccountTypeEnum::EXPENSE, 'Landlord');
        $lines   = [['description' => 'Rent', 'amount' => '800', 'source_id' => $asset->id, 'destination_id' => $expense->id]];
        $id      = $this->admin('recurrences-write-tool', [
            'action' => 'create',
            'data'   => [
                'type'         => 'withdrawal',
                'title'        => 'Rent',
                'first_date'   => now()->addDay()->format('Y-m-d'),
                'repeat_until' => now()->addYear()->format('Y-m-d'),
                'repetitions'  => [['type' => 'daily', 'moment' => '']],
                'transactions' => $lines
            ]
        ])['data']['id'];

        $updated = $this->admin('recurrences-write-tool', ['action' => 'update', 'id' => $id, 'data' => ['title' => 'Flat rent', 'transactions' => $lines]]);
        self::assertSame('Flat rent', $updated['data']['title']);
        self::assertSame('Flat rent', Recurrence::findOrFail($id)->title);
    }

    public function testBudgetAndBudgetLimitAreUpdated(): void
    {
        $budget = $this->createBudget($this->user, 'Fun');

        $renamed = $this->admin('budgets-write-tool', ['action' => 'update', 'id' => $budget->id, 'data' => ['name' => 'Leisure']]);
        self::assertSame('Leisure', $renamed['data']['name']);
        self::assertSame('Leisure', Budget::findOrFail($budget->id)->name);

        $limit   = $this->admin('budgets-write-tool', [
            'action'    => 'create',
            'kind'      => 'limit',
            'budget_id' => $budget->id,
            'data'      => ['start' => '2026-01-01', 'end' => '2026-01-31', 'amount' => '150']
        ]);
        $updated = $this->admin('budgets-write-tool', [
            'action'    => 'update',
            'kind'      => 'limit',
            'budget_id' => $budget->id,
            'id'        => $limit['data']['id'],
            'data'      => ['amount' => '200']
        ]);
        self::assertSame('200', $updated['data']['amount']);
    }

    public function testWebhookIsUpdatedOnlyWhenWebhooksAreEnabled(): void
    {
        $data = [
            'title'      => 'Notify',
            'url'        => 'https://1.1.1.1/hook',
            'triggers'   => ['STORE_TRANSACTION'],
            'responses'  => ['TRANSACTIONS'],
            'deliveries' => ['JSON']
        ];

        AppConfiguration::set('allow_webhooks', false);
        self::assertTrue($this->adminCall('webhooks-write-tool', ['action' => 'create', 'data' => $data])['result']['isError']);

        AppConfiguration::set('allow_webhooks', true);
        $id      = $this->admin('webhooks-write-tool', ['action' => 'create', 'data' => $data])['data']['id'];
        $updated = $this->admin('webhooks-write-tool', ['action' => 'update', 'id' => $id, 'data' => [...$data, 'title' => 'Notify me', 'active' => false]]);
        self::assertSame('Notify me', $updated['data']['title']);
        self::assertFalse(Webhook::findOrFail($id)->active);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePassportKeysExist();
        $this->enableMcp();
        $this->user = $this->createAuthenticatedUser();
        $this->actingAs($this->user, 'api');
    }

    /**
     * Call an admin tool over HTTP; it must succeed. Returns the decoded tool payload.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function admin(string $name, array $arguments): array
    {
        $body = $this->adminCall($name, $arguments);
        self::assertFalse($body['result']['isError'] ?? true, sprintf('%s failed: %s', $name, json_encode($body)));
        self::assertSame('complete', $body['result']['resultType']);

        return $this->decodeToolPayload($body);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function adminCall(string $name, array $arguments): array
    {
        return $this->mcpCall('tools/call', ['name' => $name, 'arguments' => $arguments], 'admin')->assertOk()->json();
    }
}

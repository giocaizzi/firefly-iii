<?php

/*
 * TestRuleToolTest.php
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

use Carbon\Carbon;
use FireflyIII\Enums\AccountTypeEnum;
use FireflyIII\Enums\TransactionTypeEnum;
use FireflyIII\Mcp\Tools\TestRuleTool;
use FireflyIII\Models\Account;
use FireflyIII\Models\Rule;
use FireflyIII\Models\RuleGroup;
use FireflyIII\Models\TransactionGroup;
use FireflyIII\Models\TransactionJournal;
use FireflyIII\Repositories\Rule\RuleRepositoryInterface;
use FireflyIII\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use FireflyIII\User;
use Tests\integration\Api\Mcp\Concerns\EnsuresPassportKeys;
use Tests\integration\Api\Mcp\Concerns\InvokesMcpServer;
use Tests\integration\Api\Mcp\Concerns\SeedsFireflyData;
use Tests\integration\TestCase;

/**
 * test-rule's preview: what each matching transaction would look like after the rule's actions.
 *
 * @internal
 *
 * @covers \FireflyIII\Mcp\Support\RulePreview
 * @covers \FireflyIII\Mcp\Tools\TestRuleTool
 */
final class TestRuleToolTest extends TestCase
{
    use EnsuresPassportKeys;
    use InvokesMcpServer;
    use SeedsFireflyData;

    private Account $cafe;

    private Account $checking;

    private User $user;

    public function testGivenAlreadyCategorisedMatchWhenTestingThenOnlyTheOtherOneChanges(): void
    {
        $done = $this->withdrawal('coffee beans', 'Coffee');
        $todo = $this->withdrawal('coffee to go', 'Snacks');
        $this->withdrawal('tea');
        $rule = $this->rule($this->createRuleGroup($this->user), 'Coffee', [['set_category', 'Coffee']]);

        $payload = $this->test(['rule_id' => $rule->id]);
        self::assertSame(2, $payload['meta']['count']);
        self::assertSame(1, $payload['meta']['changing']);

        $rows = $this->byId($payload['data']);
        self::assertTrue($rows[$done->id]['unchanged']);
        self::assertSame([$rule->id], $rows[$done->id]['rules']);
        self::assertSame(['category' => 'Snacks'], $rows[$todo->id]['before']);
        self::assertSame(['category' => 'Coffee'], $rows[$todo->id]['after']);
        self::assertArrayNotHasKey('unchanged', $rows[$todo->id]);

        $changingOnly = $this->test(['rule_id' => $rule->id, 'changing_only' => true]);
        self::assertSame([$todo->id], array_column($changingOnly['data'], 'id'));
        self::assertSame(1, $changingOnly['meta']['pagination']['total']);
        self::assertSame(2, $changingOnly['meta']['count']);

        self::assertSame('Snacks', TransactionJournal::where('transaction_group_id', $todo->id)->first()?->categories()->first()?->name, 'test-rule wrote to the database.');
    }

    public function testGivenTagAndNoteActionsWhenTestingThenAfterShowsTheResult(): void
    {
        $group = $this->withdrawal('coffee beans', null, ['morning', 'old']);
        $rule  = $this->rule($this->createRuleGroup($this->user), 'Tags', [
            ['add_tag', 'caffeine'],
            ['remove_tag', 'old'],
            ['set_notes', 'checked by rule'],
            ['set_description', 'Coffee beans']
        ]);

        $row = $this->test(['rule_id' => $rule->id])['data'][0];
        self::assertSame($group->id, $row['id']);
        self::assertSame(['description' => 'coffee beans', 'tags' => ['morning', 'old'], 'notes' => null], $row['before']);
        self::assertSame(['description' => 'Coffee beans', 'tags' => ['caffeine', 'morning'], 'notes' => 'checked by rule'], $row['after']);
    }

    public function testGivenStopProcessingWhenTestingThenLaterActionsOfThatRuleAreSkipped(): void
    {
        $this->withdrawal('coffee beans');
        $ruleGroup = $this->createRuleGroup($this->user);
        $first     = $this->rule($ruleGroup, 'First', [['set_category', 'Coffee', true], ['add_tag', 'skipped']]);
        $second    = $this->rule($ruleGroup, 'Second', [['add_tag', 'caffeine']]);

        $row = $this->test(['rule_group_id' => $ruleGroup->id])['data'][0];
        self::assertSame([$first->id, $second->id], $row['rules']);
        self::assertSame(['category' => 'Coffee', 'tags' => ['caffeine']], $row['after']);
    }

    public function testGivenUnpredictableActionsWhenTestingThenTheyAreReportedAsEffects(): void
    {
        $group = $this->withdrawal('coffee beans');
        $rule  = $this->rule($this->createRuleGroup($this->user), 'Effects', [['set_budget', 'No such budget'], ['update_piggy', 'Holiday']]);

        $payload = $this->test(['rule_id' => $rule->id]);
        $row     = $payload['data'][0];
        self::assertSame($group->id, $row['id']);
        self::assertArrayNotHasKey('after', $row);
        self::assertArrayNotHasKey('unchanged', $row);
        self::assertCount(2, $row['effects']);
        self::assertStringContainsString('no such budget', $row['effects'][0]);
        self::assertSame(0, $payload['meta']['changing']);
        self::assertSame(1, $payload['meta']['uncertain']);
        self::assertSame(0, $this->test(['rule_id' => $rule->id, 'changing_only' => true])['meta']['pagination']['total']);

        $delete = $this->rule($this->createRuleGroup($this->user, 'Deletes'), 'Delete', [['delete_transaction', 'true']]);
        self::assertSame(['deleted' => true], $this->test(['rule_id' => $delete->id])['data'][0]['after']);
        self::assertSame(1, TransactionGroup::where('id', $group->id)->count());
    }

    public function testGivenAccountAndCategoryAlreadySetWhenTestingThenNothingChanges(): void
    {
        $first  = $this->withdrawal('coffee beans', 'Coffee');
        $second = $this->withdrawal('coffee to go', 'Coffee');
        $rule   = $this->rule($this->createRuleGroup($this->user), 'Cafe', [
            ['set_source_account', 'Checking'],
            ['set_destination_account', 'Cafe'],
            ['set_category', 'Coffee']
        ]);

        $payload = $this->test(['rule_id' => $rule->id]);
        self::assertSame(2, $payload['meta']['count']);
        self::assertSame(0, $payload['meta']['changing']);
        self::assertSame(0, $payload['meta']['uncertain']);
        foreach ([$first->id, $second->id] as $id) {
            $row = $this->byId($payload['data'])[$id];
            self::assertTrue($row['unchanged']);
            self::assertArrayNotHasKey('effects', $row);
            self::assertArrayNotHasKey('after', $row);
        }

        $changingOnly = $this->test(['rule_id' => $rule->id, 'changing_only' => true]);
        self::assertSame([], $changingOnly['data']);
        self::assertSame(0, $changingOnly['meta']['pagination']['total']);
    }

    public function testGivenOtherDestinationAndCategoryWhenTestingThenBeforeAndAfterShowThem(): void
    {
        $this->createAccount($this->user, AccountTypeEnum::EXPENSE, 'Bakery');
        $todo = $this->withdrawal('coffee and croissant', 'Snacks');
        $rule = $this->rule($this->createRuleGroup($this->user), 'Bakery', [['set_destination_account', 'Bakery'], ['set_category', 'Coffee']]);

        $payload = $this->test(['rule_id' => $rule->id]);
        self::assertSame(1, $payload['meta']['changing']);
        $row = $payload['data'][0];
        self::assertSame($todo->id, $row['id']);
        self::assertSame(['destination' => 'Cafe', 'category' => 'Snacks'], $row['before']);
        self::assertSame(['destination' => 'Bakery', 'category' => 'Coffee'], $row['after']);
        self::assertArrayNotHasKey('effects', $row);
        self::assertSame([$todo->id], array_column($this->test(['rule_id' => $rule->id, 'changing_only' => true])['data'], 'id'));

        $create = $this->rule($this->createRuleGroup($this->user, 'Creates'), 'Corner shop', [['set_destination_account', 'Corner shop']]);
        $row    = $this->test(['rule_id' => $create->id])['data'][0];
        self::assertSame(['destination' => 'Corner shop'], $row['after']);
        self::assertStringContainsString('creates expense account "Corner shop"', $row['effects'][0]);
        self::assertSame(0, Account::where('name', 'Corner shop')->count(), 'test-rule created an account.');
    }

    public function testGivenMissingOrUnfitAccountWhenTestingThenTheRefusalIsReported(): void
    {
        $group = $this->withdrawal('coffee beans');
        $rule  = $this->rule($this->createRuleGroup($this->user), 'Missing', [['set_source_account', 'No such account']]);

        $payload = $this->test(['rule_id' => $rule->id]);
        $row     = $payload['data'][0];
        self::assertSame($group->id, $row['id']);
        self::assertTrue($row['unchanged']);
        self::assertArrayNotHasKey('after', $row);
        self::assertStringContainsString('set_source_account "No such account" is refused', $row['effects'][0]);
        self::assertSame(0, $payload['meta']['changing']);
        self::assertSame(0, $payload['meta']['uncertain']);

        // an expense account cannot be a withdrawal's source
        $unfit = $this->rule($this->createRuleGroup($this->user, 'Unfit'), 'Unfit', [['set_source_account', 'Cafe']]);
        self::assertStringContainsString('is refused', $this->test(['rule_id' => $unfit->id])['data'][0]['effects'][0]);
    }

    public function testGivenSplitGroupWhenTestingThenEachSplitHasItsPreview(): void
    {
        $group = app(TransactionGroupRepositoryInterface::class)->store([
            'user'         => $this->user,
            'user_group'   => $this->user->userGroup,
            'group_title'  => 'coffee run',
            'transactions' => [$this->line('coffee beans', '4.00'), $this->line('coffee cups', '2.00')]
        ]);
        $rule  = $this->rule($this->createRuleGroup($this->user), 'Split', [['set_category', 'Coffee']]);

        $row = $this->test(['rule_id' => $rule->id])['data'][0];
        self::assertSame($group->id, $row['group_id']);
        self::assertSame([$rule->id], $row['rules']);
        self::assertCount(2, $row['splits']);
        foreach ($row['splits'] as $split) {
            self::assertSame(['category' => 'Coffee'], $split['after']);
        }
    }

    public function testGivenVerboseWhenTestingThenTheDocumentHasNoPreview(): void
    {
        $this->withdrawal('coffee beans');
        $rule = $this->rule($this->createRuleGroup($this->user), 'Coffee', [['set_category', 'Coffee']]);

        $verbose = $this->test(['rule_id' => $rule->id, 'verbose' => true]);
        self::assertSame('transactions', $verbose['data'][0]['type']);
        self::assertSame(1, $verbose['meta']['count']);
        self::assertArrayNotHasKey('changing', $verbose['meta']);
        self::assertStringNotContainsString('"before"', json_encode($verbose, JSON_THROW_ON_ERROR));

        $full = $this->test(['rule_id' => $rule->id, 'compact' => false]);
        self::assertStringNotContainsString('"before"', json_encode($full['data'], JSON_THROW_ON_ERROR));
        self::assertSame(1, $full['meta']['changing']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePassportKeysExist();
        $this->user     = $this->createAuthenticatedUser();
        $this->checking = $this->createAccount($this->user, AccountTypeEnum::ASSET, 'Checking');
        $this->cafe     = $this->createAccount($this->user, AccountTypeEnum::EXPENSE, 'Cafe');
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function byId(array $rows): array
    {
        return array_column($rows, null, 'id');
    }

    /**
     * @return array<string, mixed>
     */
    private function line(string $description, string $amount, null|string $category = null, array $tags = []): array
    {
        return [
            'type'           => TransactionTypeEnum::WITHDRAWAL->value,
            'date'           => Carbon::parse('2026-04-02'),
            'amount'         => $amount,
            'description'    => $description,
            'source_id'      => $this->checking->id,
            'destination_id' => $this->cafe->id,
            'category_name'  => $category,
            'tags'           => $tags,
            'reconciled'     => false
        ];
    }

    /**
     * A strict rule on "description contains coffee".
     *
     * @param list<array{0: string, 1: string, 2?: bool}> $actions type, value, stop_processing
     */
    private function rule(RuleGroup $group, string $title, array $actions): Rule
    {
        $repository = app(RuleRepositoryInterface::class);
        $repository->setUser($this->user);

        return $repository->store([
            'rule_group_id'   => $group->id,
            'title'           => $title,
            'description'     => '',
            'trigger'         => 'store-journal',
            'strict'          => true,
            'active'          => true,
            'stop_processing' => false,
            'triggers'        => [['type' => 'description_contains', 'value' => 'coffee', 'active' => true, 'stop_processing' => false]],
            'actions'         => array_map(static fn(array $action): array => [
                'type'            => $action[0],
                'value'           => $action[1],
                'active'          => true,
                'stop_processing' => $action[2] ?? false
            ], $actions)
        ]);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function test(array $args): array
    {
        return $this->decodeJson($this->invokeTool($this->user, TestRuleTool::class, $args));
    }

    /**
     * @param list<string> $tags
     */
    private function withdrawal(string $description, null|string $category = null, array $tags = []): TransactionGroup
    {
        return $this->storeTransaction($this->user, $this->line($description, '4.00', $category, $tags));
    }
}

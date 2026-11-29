<?php

/*
 * IncludeNullsTest.php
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
use FireflyIII\Mcp\Tools\HealthTool;
use FireflyIII\Mcp\Tools\InsightExpenseTool;
use FireflyIII\Mcp\Tools\ListTransactionsTool;
use FireflyIII\Mcp\Tools\PiggyBanksReadTool;
use FireflyIII\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\integration\Api\Mcp\Concerns\EnsuresPassportKeys;
use Tests\integration\Api\Mcp\Concerns\InvokesMcpServer;
use Tests\integration\Api\Mcp\Concerns\SeedsFireflyData;
use Tests\integration\TestCase;

/**
 * `include_nulls` across output paths: compact transaction rows, an aggregate tool, an admin
 * read tool on the REST bridge and health. Without it no null reaches the client; with it the
 * output keeps every key it had and adds the null ones.
 *
 * @internal
 *
 * @coversNothing
 */
final class IncludeNullsTest extends TestCase
{
    use EnsuresPassportKeys;
    use InvokesMcpServer;
    use SeedsFireflyData;

    /**
     * @return iterable<string, array{class-string, array<string, mixed>, bool}>
     */
    public static function provideTools(): iterable
    {
        yield 'compact transaction rows' => [ListTransactionsTool::class, [], true];

        yield 'aggregate tool' => [InsightExpenseTool::class, ['start' => '2020-01-01', 'end' => '2030-12-31'], false];

        yield 'admin read tool' => [PiggyBanksReadTool::class, ['action' => 'list'], true];

        yield 'health' => [HealthTool::class, [], false];
    }

    /**
     * @param class-string         $tool
     * @param array<string, mixed> $args
     */
    #[DataProvider('provideTools')]
    public function testGivenIncludeNullsWhenCallingThenNullsAppearOnlyOnRequest(string $tool, array $args, bool $expectsNull): void
    {
        $user = $this->seedLedger();

        $without = $this->decodeJson($this->invokeTool($user, $tool, $args));
        $with    = $this->decodeJson($this->invokeTool($user, $tool, [...$args, 'include_nulls' => true]));

        self::assertFalse(self::containsNull($without), sprintf('%s returned a null without include_nulls.', $tool));
        self::assertSame([], array_diff(self::paths($without), self::paths($with)), sprintf('%s dropped keys with include_nulls.', $tool));
        if ($expectsNull) {
            self::assertTrue(self::containsNull($with), sprintf('%s kept no null with include_nulls.', $tool));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePassportKeysExist();
    }

    /**
     * @param array<mixed> $payload
     */
    private static function containsNull(array $payload): bool
    {
        foreach ($payload as $value) {
            if (null === $value || (is_array($value) && self::containsNull($value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Key paths of every leaf, list indexes collapsed.
     *
     * @param array<mixed> $payload
     *
     * @return list<string>
     */
    private static function paths(array $payload, string $prefix = ''): array
    {
        $paths = [];
        foreach ($payload as $key => $value) {
            $path = '' === $prefix ? (string) $key : sprintf('%s.%s', $prefix, is_int($key) ? '*' : $key);
            if (is_array($value) && [] !== $value) {
                $paths = [...$paths, ...self::paths($value, $path)];

                continue;
            }
            $paths[] = $path;
        }

        return array_values(array_unique($paths));
    }

    private function seedLedger(): User
    {
        $user     = $this->createAuthenticatedUser();
        $checking = $this->createAccount($user, AccountTypeEnum::ASSET, 'Checking');
        $shop     = $this->createAccount($user, AccountTypeEnum::EXPENSE, 'Shop');
        $this->createWithdrawal($user, $checking, $shop, '12.50', 'no category, no tags');
        $this->createPiggyBank($user);

        return $user;
    }
}

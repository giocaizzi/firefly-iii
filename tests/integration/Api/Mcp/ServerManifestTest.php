<?php

/*
 * ServerManifestTest.php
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

use Tests\integration\Api\Mcp\Concerns\CallsMcpEndpoint;
use Tests\integration\Api\Mcp\Concerns\EnsuresPassportKeys;
use Tests\integration\TestCase;

/**
 * Pins the discovery surface clients actually see over `tools/list` and `resources/list`.
 *
 * The per-tool tests invoke each tool class directly, so they stay green even if a tool
 * falls out of the FireflyServer registry or is hidden past a pagination cursor. This
 * suite is the contract: it fails the moment the advertised surface drifts — exactly the
 * regression an upstream rebase is most likely to introduce silently.
 *
 * @internal
 *
 * @coversNothing
 */
final class ServerManifestTest extends TestCase
{
    use CallsMcpEndpoint;
    use EnsuresPassportKeys;

    /**
     * The complete tool surface, by registered name. Changing this set is a deliberate,
     * reviewable act — adding or removing a tool must update this list.
     */
    private const array EXPECTED_TOOLS = [
        'account-balance-tool',
        'accounts-write-tool',
        'apply-rule-tool',
        'attachments-read-tool',
        'attachments-write-tool',
        'bills-read-tool',
        'bills-write-tool',
        'budgets-read-tool',
        'budgets-write-tool',
        'bulk-create-transactions-tool',
        'categories-write-tool',
        'chart-data-tool',
        'classify-transactions-tool',
        'convert-transaction-tool',
        'create-deposit-tool',
        'create-rule-group-tool',
        'create-rule-tool',
        'create-transfer-tool',
        'create-withdrawal-tool',
        'currencies-read-tool',
        'currencies-write-tool',
        'delete-account-tool',
        'delete-category-tool',
        'delete-rule-tool',
        'delete-transaction-tool',
        'export-transactions-tool',
        'get-account-tool',
        'get-audit-log-tool',
        'get-budget-tool',
        'get-category-tool',
        'get-rule-tool',
        'get-tag-tool',
        'get-transaction-tool',
        'health-tool',
        'insight-expense-tool',
        'insight-income-tool',
        'links-read-tool',
        'links-write-tool',
        'list-accounts-tool',
        'list-budgets-tool',
        'list-categories-tool',
        'list-rule-groups-tool',
        'list-rules-tool',
        'list-tags-tool',
        'list-transactions-tool',
        'list-webhooks-tool',
        'match-transactions-tool',
        'object-groups-read-tool',
        'object-groups-write-tool',
        'piggy-banks-read-tool',
        'piggy-banks-write-tool',
        'recurrences-read-tool',
        'recurrences-write-tool',
        'search-transactions-tool',
        'summary-basic-tool',
        'tags-write-tool',
        'test-rule-tool',
        'update-rule-group-tool',
        'update-rule-tool',
        'update-transaction-tool',
        'webhooks-write-tool'
    ];

    private const array EXPECTED_RESOURCES = [
        'account-types-catalog-resource',
        'currencies-catalog-resource',
        'link-types-catalog-resource',
        'search-help-resource',
        'transaction-types-catalog-resource',
        'user-accounts-resource',
        'user-budgets-resource',
        'user-categories-resource',
        'user-tags-resource'
    ];

    /**
     * Write tools that only add records. Every other write tool deletes, merges or overwrites
     * something and must say so with destructiveHint=true.
     */
    private const array ADDITIVE_WRITE_TOOLS = [
        'bulk-create-transactions-tool',
        'create-deposit-tool',
        'create-rule-group-tool',
        'create-rule-tool',
        'create-transfer-tool',
        'create-withdrawal-tool',
    ];

    /**
     * Clients group tools and ask for confirmation by their annotations, so every tool must carry
     * a title and explicit readOnlyHint, idempotentHint and openWorldHint (false: every tool only
     * touches this Firefly instance), and every write tool an explicit destructiveHint. Deletes,
     * merges and overwrites are destructive; only the record-adding tools are not.
     *
     * @covers \FireflyIII\Mcp\Tools\AbstractMcpTool
     */
    public function testEveryToolIsAnnotated(): void
    {
        $tools = $this->listedTools();
        self::assertCount(61, $tools);

        foreach ($tools as $tool) {
            $name        = $tool['name'];
            $annotations = $tool['annotations'] ?? [];

            self::assertNotEmpty($tool['title'] ?? '', sprintf('Tool %s has no title.', $name));
            self::assertStringEndsNotWith(' Tool', $tool['title'], sprintf('Tool %s title keeps the class suffix.', $name));
            self::assertSame($tool['title'], $annotations['title'] ?? null, sprintf('Tool %s has no annotations.title.', $name));
            self::assertIsBool($annotations['readOnlyHint'] ?? null, sprintf('Tool %s has no readOnlyHint.', $name));
            self::assertIsBool($annotations['idempotentHint'] ?? null, sprintf('Tool %s has no idempotentHint.', $name));
            self::assertFalse($annotations['openWorldHint'] ?? null, sprintf('Tool %s must declare openWorldHint=false.', $name));

            $readOnly = str_starts_with($name, 'list-') || str_starts_with($name, 'get-') || str_starts_with($name, 'search-')
                || str_ends_with($name, '-read-tool') || str_starts_with($name, 'export-');
            if ($readOnly) {
                self::assertTrue($annotations['readOnlyHint'], sprintf('Tool %s should be read-only.', $name));
            }
            if (true === $annotations['readOnlyHint']) {
                self::assertTrue($annotations['idempotentHint'], sprintf('Read-only tool %s should be idempotent.', $name));
                self::assertArrayNotHasKey('destructiveHint', $annotations, sprintf('Read-only tool %s declares destructiveHint.', $name));

                continue;
            }

            self::assertIsBool($annotations['destructiveHint'] ?? null, sprintf('Write tool %s has no destructiveHint.', $name));
            self::assertSame(
                !in_array($name, self::ADDITIVE_WRITE_TOOLS, true),
                $annotations['destructiveHint'],
                sprintf('Tool %s has the wrong destructiveHint.', $name)
            );
            $actions = $tool['inputSchema']['properties']['action']['enum'] ?? [];
            if (str_starts_with($name, 'delete-') || in_array('merge', $actions, true) || in_array('delete', $actions, true)) {
                self::assertTrue($annotations['destructiveHint'], sprintf('Tool %s deletes or merges and must be destructive.', $name));
            }
        }
    }

    /**
     * @covers \FireflyIII\Mcp\Servers\FireflyServer
     */
    public function testResourcesListExposesEntireResourceSurface(): void
    {
        $body = $this->mcpCall('resources/list')->assertOk()->json();

        $names = array_column($body['result']['resources'] ?? [], 'name');
        sort($names);
        $expected = self::EXPECTED_RESOURCES;
        sort($expected);

        self::assertSame($expected, $names, 'Advertised resource surface drifted from the expected set.');
        self::assertArrayNotHasKey('nextCursor', $body['result'], 'resources/list paginated; trailing resources would be invisible to clients.');
    }

    /**
     * @covers \FireflyIII\Mcp\Servers\FireflyServer
     */
    public function testToolsListExposesEntireSurfaceInOneResponse(): void
    {
        // Every tool must arrive in a single page (listedTools asserts it); this guards
        // FireflyServer::$defaultPaginationLength against an upstream default reset.
        $tools = $this->listedTools();
        $names = array_column($tools, 'name');
        sort($names);
        $expected = self::EXPECTED_TOOLS;
        sort($expected);

        self::assertSame($expected, $names, 'Advertised tool surface drifted from the expected set.');

        foreach ($tools as $tool) {
            self::assertNotEmpty($tool['description'] ?? '', sprintf('Tool %s has no description.', $tool['name']));
            self::assertArrayHasKey('inputSchema', $tool, sprintf('Tool %s exposes no input schema.', $tool['name']));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePassportKeysExist();
        $this->enableMcp();
        $this->actingAs($this->createAuthenticatedUser(), 'api');
    }
}

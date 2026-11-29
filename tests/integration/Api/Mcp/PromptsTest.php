<?php

/*
 * PromptsTest.php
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
use Tests\integration\Api\Mcp\Concerns\CallsMcpEndpoint;
use Tests\integration\Api\Mcp\Concerns\EnsuresPassportKeys;
use Tests\integration\TestCase;

/**
 * The workflow prompts over HTTP: listed with their arguments, rendered with the given values,
 * naming only tools the server registers, and rejecting invalid arguments.
 *
 * @internal
 *
 * @coversNothing
 */
final class PromptsTest extends TestCase
{
    use CallsMcpEndpoint;
    use EnsuresPassportKeys;

    private const array PROMPTS = [
        'classify-transactions-prompt' => ['query' => true, 'change' => true],
        'import-transactions-prompt'   => ['account' => true, 'rows' => true, 'statement_balance' => false],
        'monthly-audit-prompt'         => ['month' => false],
        'data-cleanup-prompt'          => ['area' => false],
    ];

    /**
     * @covers \FireflyIII\Mcp\Servers\FireflyServer
     */
    public function testPromptsAreListedWithTheirArguments(): void
    {
        $prompts = $this->mcpCall('prompts/list')->assertOk()->json('result.prompts');
        $listed  = [];
        foreach ($prompts as $prompt) {
            self::assertNotEmpty($prompt['description'], sprintf('Prompt %s has no description.', $prompt['name']));
            $listed[$prompt['name']] = array_column($prompt['arguments'], 'required', 'name');
        }

        self::assertSame(self::PROMPTS, $listed);
        self::assertArrayHasKey('prompts', $this->mcpCall('server/discover')->assertOk()->json('result.capabilities'));
    }

    /**
     * Every `*-tool` name a prompt mentions must be a registered tool, so a renamed tool cannot
     * leave a prompt pointing at nothing.
     *
     * @covers \FireflyIII\Mcp\Prompts\ClassifyTransactionsPrompt
     * @covers \FireflyIII\Mcp\Prompts\DataCleanupPrompt
     * @covers \FireflyIII\Mcp\Prompts\ImportTransactionsPrompt
     * @covers \FireflyIII\Mcp\Prompts\MonthlyAuditPrompt
     */
    public function testPromptsNameOnlyRegisteredTools(): void
    {
        $tools     = array_column($this->listedTools(), 'name');
        $arguments = [
            'classify-transactions-prompt' => ['query' => 'description_contains:coffee', 'change' => 'category Coffee'],
            'import-transactions-prompt'   => ['account' => 'Checking', 'rows' => "date,amount,description\n2026-01-02,-4.50,Coffee", 'statement_balance' => '100.00'],
            'monthly-audit-prompt'         => ['month' => '2026-02'],
            'data-cleanup-prompt'          => [],
        ];

        foreach ($arguments as $name => $values) {
            $text = $this->promptText($name, $values);
            preg_match_all('/`([a-z-]+-tool)`/', $text, $matches);

            self::assertNotEmpty($matches[1], sprintf('Prompt %s names no tool.', $name));
            self::assertSame([], array_values(array_diff($matches[1], $tools)), sprintf('Prompt %s names unregistered tools.', $name));
            foreach ($values as $value) {
                self::assertStringContainsString($value, $text, sprintf('Prompt %s dropped an argument.', $name));
            }
        }
    }

    /**
     * @covers \FireflyIII\Mcp\Prompts\MonthlyAuditPrompt
     */
    public function testMonthlyAuditCoversTheRequestedOrPreviousMonth(): void
    {
        $text = $this->promptText('monthly-audit-prompt', ['month' => '2024-02']);
        self::assertStringContainsString('2024-02-01 to 2024-02-29', $text);

        $previous = Carbon::now()->subMonthNoOverflow();
        $text     = $this->promptText('monthly-audit-prompt', []);
        self::assertStringContainsString(sprintf('%s to %s', $previous->copy()->startOfMonth()->format('Y-m-d'), $previous->copy()->endOfMonth()->format('Y-m-d')), $text);
    }

    /**
     * @covers \FireflyIII\Mcp\Prompts\DataCleanupPrompt
     * @covers \FireflyIII\Mcp\Prompts\ImportTransactionsPrompt
     */
    public function testOptionalArgumentsNarrowTheWorkflow(): void
    {
        $tags = $this->promptText('data-cleanup-prompt', ['area' => 'tags']);
        self::assertStringContainsString('`tags-write-tool`', $tags);
        self::assertStringNotContainsString('`accounts-write-tool`', $tags);

        $import = $this->promptText('import-transactions-prompt', ['account' => '1', 'rows' => '2026-01-02 -4.50 Coffee']);
        self::assertStringContainsString('skip reconciliation', $import);
        self::assertStringNotContainsString('`account-balance-tool`', $import);
    }

    /**
     * @covers \FireflyIII\Mcp\Prompts\ClassifyTransactionsPrompt
     * @covers \FireflyIII\Mcp\Prompts\DataCleanupPrompt
     * @covers \FireflyIII\Mcp\Prompts\MonthlyAuditPrompt
     */
    public function testInvalidArgumentsAreRejected(): void
    {
        $cases = [
            ['classify-transactions-prompt', ['query' => 'coffee']],
            ['monthly-audit-prompt', ['month' => '2026-13']],
            ['data-cleanup-prompt', ['area' => 'budgets']],
            ['import-transactions-prompt', ['account' => 'Checking', 'rows' => 'x', 'statement_balance' => 'lots']],
        ];

        foreach ($cases as [$name, $arguments]) {
            $body = $this->mcpCall('prompts/get', ['name' => $name, 'arguments' => $arguments])->json();
            self::assertArrayNotHasKey('messages', $body['result'] ?? [], sprintf('Prompt %s rendered invalid arguments.', $name));
            self::assertArrayHasKey('error', $body, sprintf('Prompt %s did not reject invalid arguments.', $name));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePassportKeysExist();
        $this->enableMcp();
        $this->actingAs($this->createAuthenticatedUser(), 'api');
    }

    /**
     * @param array<string, string> $arguments
     */
    private function promptText(string $name, array $arguments): string
    {
        $result = $this->mcpCall('prompts/get', ['name' => $name, 'arguments' => [] === $arguments ? new \stdClass() : $arguments])->assertOk()->json('result');

        self::assertCount(1, $result['messages']);
        self::assertSame('user', $result['messages'][0]['role']);

        return (string) $result['messages'][0]['content']['text'];
    }
}

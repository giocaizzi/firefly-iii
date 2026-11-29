<?php

/*
 * ToolScopeTest.php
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

namespace Tests\integration\Api\Mcp\Auth;

use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\integration\Api\Mcp\Concerns\CallsMcpEndpoint;
use Tests\integration\Api\Mcp\Concerns\EnsuresPassportKeys;
use Tests\integration\TestCase;

/**
 * Per-call MCP scopes (RequireToolScope): `mcp:read` covers read-only tools and resources,
 * `mcp:write` every other tool, `mcp:use` both. Every token sees the same tool list; a call
 * outside the token's scope is a 403 with an `insufficient_scope` challenge.
 *
 * @internal
 *
 * @coversNothing
 */
final class ToolScopeTest extends TestCase
{
    use CallsMcpEndpoint;
    use EnsuresPassportKeys;

    private const array READ_TOOLS  = ['health-tool', 'list-accounts-tool', 'search-transactions-tool'];
    private const array WRITE_TOOLS = ['create-withdrawal-tool', 'delete-transaction-tool', 'classify-transactions-tool', 'tags-write-tool'];

    /**
     * A Personal Access Token minted the way Firefly's profile page mints it (createToken with
     * no scopes) gets the default scope `mcp:use` and works on the MCP endpoint end to end.
     *
     * @covers \FireflyIII\Mcp\Http\Middleware\RequireToolScope
     */
    public function testNewPersonalAccessTokenCarriesMcpUseAndPassesTheGate(): void
    {
        app(ClientRepository::class)->createPersonalAccessGrantClient('MCP test personal access client', 'users');
        $user   = $this->createAuthenticatedUser();
        $result = $user->createToken('MCP test');

        self::assertSame(['mcp:use'], $result->getToken()->scopes);

        $headers = ['Authorization' => 'Bearer '.$result->accessToken];
        foreach (['health-tool', 'create-withdrawal-tool'] as $tool) {
            $body = $this->rawMcpPost($this->toolCallBody($tool), [...$this->modernHeaders($tool), ...$headers])->assertOk()->json();
            self::assertArrayHasKey('content', $body['result'] ?? [], sprintf('%s did not reach the tool with a new PAT.', $tool));
        }
    }

    /**
     * @covers \FireflyIII\Mcp\Http\Middleware\RequireToolScope
     */
    public function testReadScopeCallsReadToolsAndResourcesButNoWriteTools(): void
    {
        $this->actingAsMcpUser($this->createAuthenticatedUser(), ['mcp:read']);

        self::assertCount(61, $this->listedTools(), 'A mcp:read token must see every tool.');
        foreach (self::READ_TOOLS as $tool) {
            $this->assertReachesTool($tool);
        }
        $this->mcpCall('resources/read', ['uri' => 'firefly-iii://user/accounts'])->assertOk();

        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertInsufficientScope($this->callTool($tool), 'mcp:write');
        }
    }

    /**
     * @covers \FireflyIII\Mcp\Http\Middleware\RequireToolScope
     */
    public function testWriteScopeCallsWriteToolsButNoReadTools(): void
    {
        $this->actingAsMcpUser($this->createAuthenticatedUser(), ['mcp:write']);

        self::assertCount(61, $this->listedTools(), 'A mcp:write token must see every tool.');
        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertReachesTool($tool);
        }
        foreach (self::READ_TOOLS as $tool) {
            $this->assertInsufficientScope($this->callTool($tool), 'mcp:read');
        }
        $this->assertInsufficientScope($this->mcpCall('resources/read', ['uri' => 'firefly-iii://user/accounts']), 'mcp:read');
    }

    /**
     * @covers \FireflyIII\Mcp\Http\Middleware\RequireToolScope
     */
    public function testUseScopeAndCombinedScopesCallEverything(): void
    {
        $user = $this->createAuthenticatedUser();
        foreach ([['mcp:use'], ['mcp:read', 'mcp:write']] as $scopes) {
            $this->actingAsMcpUser($user, $scopes);
            foreach ([...self::READ_TOOLS, ...self::WRITE_TOOLS] as $tool) {
                $this->assertReachesTool($tool);
            }
        }
    }

    /**
     * Unknown tools are left to the server's "not found" answer, whatever the scope.
     *
     * @covers \FireflyIII\Mcp\Http\Middleware\RequireToolScope
     */
    public function testUnknownToolIsNotAScopeQuestion(): void
    {
        Passport::actingAs($this->createAuthenticatedUser(), ['mcp:read']);

        $response = $this->callTool('no-such-tool');
        self::assertNotSame(403, $response->getStatusCode());
        self::assertArrayHasKey('error', $response->json());
    }

    /**
     * A non-string tool name is the server's invalid-params error, not a 500 or a 403.
     *
     * @covers \FireflyIII\Mcp\Http\Middleware\RequireToolScope
     */
    public function testNonStringToolNameIsLeftToTheServer(): void
    {
        $user = $this->createAuthenticatedUser();
        foreach ([['mcp:read'], ['mcp:write']] as $scopes) {
            Passport::actingAs($user, $scopes);

            $response = $this->rawMcpPost(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => ['x'], 'arguments' => new \stdClass()]]);
            self::assertNotContains($response->getStatusCode(), [403, 500], sprintf('Status %d for scopes %s.', $response->getStatusCode(), implode(' ', $scopes)));
            self::assertArrayHasKey('error', $response->json());
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePassportKeysExist();
        $this->enableMcp();
    }

    private function callTool(string $tool): TestResponse
    {
        return $this->mcpCall('tools/call', ['name' => $tool, 'arguments' => new \stdClass()]);
    }

    private function assertReachesTool(string $tool): void
    {
        $body = $this->callTool($tool)->assertOk()->json();
        self::assertArrayHasKey('content', $body['result'] ?? [], sprintf('%s was refused: %s', $tool, json_encode($body)));
    }

    private function assertInsufficientScope(TestResponse $response, string $scope): void
    {
        $response->assertStatus(403);
        self::assertSame('insufficient_scope', $response->json('error'));
        self::assertSame($scope, $response->json('scope'));

        $challenge = (string) $response->headers->get('WWW-Authenticate');
        self::assertStringContainsString('error="insufficient_scope"', $challenge);
        self::assertStringContainsString(sprintf('scope="%s"', $scope), $challenge);
        self::assertStringContainsString('resource_metadata="', $challenge);
    }

    /**
     * @return array<string, mixed>
     */
    private function toolCallBody(string $tool): array
    {
        return [
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'tools/call',
            'params'  => [
                'name'      => $tool,
                'arguments' => new \stdClass(),
                '_meta'     => [
                    'io.modelcontextprotocol/protocolVersion'    => self::MCP_PROTOCOL,
                    'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
                ],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function modernHeaders(string $tool): array
    {
        return ['MCP-Protocol-Version' => self::MCP_PROTOCOL, 'Mcp-Method' => 'tools/call', 'Mcp-Name' => $tool];
    }
}

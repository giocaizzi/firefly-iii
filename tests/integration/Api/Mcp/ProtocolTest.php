<?php

/*
 * ProtocolTest.php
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

use FireflyIII\Support\Facades\AppConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\integration\Api\Mcp\Concerns\CallsMcpEndpoint;
use Tests\integration\Api\Mcp\Concerns\EnsuresPassportKeys;
use Tests\integration\TestCase;

/**
 * Pins the MCP protocol surface over HTTP: revision 2026-07-28 (server/discover, `_meta`
 * protocol fields, mirrored MCP headers) and the legacy `initialize` path that older clients
 * still use.
 *
 * @internal
 *
 * @covers \FireflyIII\Mcp\Servers\FireflyServer
 */
final class ProtocolTest extends TestCase
{
    use CallsMcpEndpoint;
    use EnsuresPassportKeys;

    private const string VERSION = '2026-07-28';

    public function testServerDiscoverAdvertisesTheModernRevision(): void
    {
        $this->actingAsUser();

        $result = $this->mcpCall('server/discover')->assertOk()->json('result');

        self::assertSame([self::VERSION], $result['supportedVersions']);
        self::assertArrayHasKey('tools', $result['capabilities']);
        self::assertArrayHasKey('resources', $result['capabilities']);
        self::assertStringContainsString('Firefly III', (string) $result['instructions']);
        self::assertSame('complete', $result['resultType']);
        self::assertSame('Firefly III MCP', $result['_meta']['io.modelcontextprotocol/serverInfo']['name'] ?? null);
        self::assertSame(0, $result['ttlMs']);
        self::assertSame('private', $result['cacheScope']);
    }

    public function testModernToolsListAndCallWork(): void
    {
        $this->actingAsUser();

        $list = $this->mcpCall('tools/list')->assertOk()->json('result');
        self::assertSame('complete', $list['resultType']);
        self::assertCount(61, $list['tools']);

        $call = $this->mcpCall('tools/call', ['name' => 'health-tool', 'arguments' => new \stdClass()])->assertOk()->json('result');
        self::assertFalse($call['isError']);
        self::assertSame('complete', $call['resultType']);
    }

    public function testNoSessionHeaderIsIssued(): void
    {
        $this->actingAsUser();

        $response = $this->legacyCall('initialize', $this->initializeParams('2025-11-25'))->assertOk();
        self::assertFalse($response->headers->has('MCP-Session-Id'));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function provideMismatchedHeaders(): iterable
    {
        yield 'missing method' => [['MCP-Protocol-Version' => self::VERSION], 'Mcp-Method'];

        yield 'wrong method' => [['MCP-Protocol-Version' => self::VERSION, 'Mcp-Method' => 'tools/list'], 'Mcp-Method'];

        yield 'missing name' => [['MCP-Protocol-Version' => self::VERSION, 'Mcp-Method' => 'tools/call'], 'Mcp-Name'];

        yield 'wrong name' => [['MCP-Protocol-Version' => self::VERSION, 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'list-accounts-tool'], 'Mcp-Name'];

        yield 'wrong version' => [['MCP-Protocol-Version' => '2025-11-25', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'health-tool'], 'MCP-Protocol-Version'];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideMismatchedHeaders')]
    public function testMismatchedHeadersAreRejected(array $headers, string $header): void
    {
        $this->actingAsUser();

        $response = $this->rawMcpPost($this->modernBody('tools/call', ['name' => 'health-tool', 'arguments' => new \stdClass()]), $headers);

        $response->assertStatus(400);
        self::assertSame(-32020, $response->json('error.code'));
        self::assertStringContainsString($header, (string) $response->json('error.message'));
    }

    public function testBase64EncodedNameHeaderIsAccepted(): void
    {
        $this->actingAsUser();

        $response = $this->rawMcpPost(
            $this->modernBody('tools/call', ['name' => 'health-tool', 'arguments' => new \stdClass()]),
            ['MCP-Protocol-Version' => self::VERSION, 'Mcp-Method' => 'tools/call', 'Mcp-Name' => sprintf('=?base64?%s?=', base64_encode('health-tool'))]
        );

        $response->assertOk();
        self::assertFalse($response->json('result.isError'));
    }

    public function testUnsupportedVersionIsRejected(): void
    {
        $this->actingAsUser();

        $body                                                       = $this->modernBody('tools/list');
        $body['params']['_meta']['io.modelcontextprotocol/protocolVersion'] = '2099-01-01';
        $response                                                   = $this->rawMcpPost($body, ['MCP-Protocol-Version' => '2099-01-01', 'Mcp-Method' => 'tools/list']);

        $response->assertStatus(400);
        self::assertSame(-32022, $response->json('error.code'));
        self::assertSame([self::VERSION], $response->json('error.data.supported'));
    }

    public function testMissingClientCapabilitiesIsInvalidParams(): void
    {
        $this->actingAsUser();

        $body = $this->modernBody('tools/list');
        unset($body['params']['_meta']['io.modelcontextprotocol/clientCapabilities']);
        $response = $this->rawMcpPost($body, ['MCP-Protocol-Version' => self::VERSION, 'Mcp-Method' => 'tools/list']);

        $response->assertStatus(400);
        self::assertSame(-32602, $response->json('error.code'));
    }

    public function testLegacyOnlyMethodsAreNotServedToModernClients(): void
    {
        $this->actingAsUser();

        foreach (['initialize', 'ping'] as $method) {
            $response = $this->rawMcpPost($this->modernBody($method), ['MCP-Protocol-Version' => self::VERSION, 'Mcp-Method' => $method]);
            $response->assertStatus(404);
            self::assertSame(-32601, $response->json('error.code'), $method);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLegacyVersions(): iterable
    {
        yield '2025-11-25' => ['2025-11-25', '2025-11-25'];

        yield '2025-06-18' => ['2025-06-18', '2025-06-18'];

        yield '2025-03-26' => ['2025-03-26', '2025-03-26'];

        yield '2024-11-05 is offered 2025-11-25' => ['2024-11-05', '2025-11-25'];
    }

    #[DataProvider('provideLegacyVersions')]
    public function testLegacyInitializeNegotiatesAVersion(string $requested, string $answered): void
    {
        $this->actingAsUser();

        $result = $this->legacyCall('initialize', $this->initializeParams($requested))->assertOk()->json('result');

        self::assertSame($answered, $result['protocolVersion']);
        self::assertSame('Firefly III MCP', $result['serverInfo']['name']);
    }

    public function testLegacyRequestsNeedNoMetadataOrHeaders(): void
    {
        $this->actingAsUser();

        $result = $this->legacyCall('tools/list')->assertOk()->json('result');

        self::assertCount(61, $result['tools']);
        self::assertArrayNotHasKey('resultType', $result);
    }

    public function testLegacyRequestNamingTheModernVersionNeedsMetadata(): void
    {
        $this->actingAsUser();

        $response = $this->rawMcpPost(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new \stdClass()], ['MCP-Protocol-Version' => self::VERSION]);

        $response->assertStatus(400);
        self::assertSame(-32602, $response->json('error.code'));
    }

    public function testUnknownResourceUriIsInvalidParams(): void
    {
        $this->actingAsUser();

        $response = $this->mcpCall('resources/read', ['uri' => 'firefly-iii://nope']);

        $response->assertStatus(400);
        self::assertSame(-32602, $response->json('error.code'));
    }

    public function testForeignBrowserOriginIsRejected(): void
    {
        $this->actingAsUser();

        $headers = ['MCP-Protocol-Version' => self::VERSION, 'Mcp-Method' => 'tools/list'];
        $this->rawMcpPost($this->modernBody('tools/list'), [...$headers, 'Origin' => 'https://evil.example'])->assertStatus(403);
        $this->rawMcpPost($this->modernBody('tools/list'), [...$headers, 'Origin' => 'http://localhost'])->assertOk();

        config(['mcp.allowed_origins' => ['https://allowed.example']]);
        $this->rawMcpPost($this->modernBody('tools/list'), [...$headers, 'Origin' => 'https://allowed.example'])->assertOk();
    }

    /**
     * The feature flag runs before laravel/mcp's header validation, so a disabled endpoint stays
     * a 404 even for a malformed request.
     */
    public function testDisabledEndpointIs404EvenWithBadHeaders(): void
    {
        $this->actingAsUser();
        AppConfiguration::set('allow_mcp', false);

        $this->rawMcpPost($this->modernBody('tools/list'), ['MCP-Protocol-Version' => self::VERSION, 'Mcp-Method' => 'wrong'])->assertStatus(404);
        $this->mcpCall('server/discover')->assertStatus(404);
    }

    public function testModernRequestWithoutTokenGetsTheOAuthChallenge(): void
    {
        $response = $this->mcpCall('server/discover');

        $response->assertStatus(401);
        self::assertStringContainsString('resource_metadata=', (string) $response->headers->get('WWW-Authenticate'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePassportKeysExist();
        $this->enableMcp();
    }

    private function actingAsUser(): void
    {
        $this->actingAs($this->createAuthenticatedUser(), 'api');
    }

    /**
     * @return array<string, mixed>
     */
    private function initializeParams(string $version): array
    {
        return [
            'protocolVersion' => $version,
            'capabilities'    => new \stdClass(),
            'clientInfo'      => ['name' => 'phpunit', 'version' => '0.0.0']
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function modernBody(string $method, array $params = []): array
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion'    => self::VERSION,
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass()
        ];

        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params];
    }
}

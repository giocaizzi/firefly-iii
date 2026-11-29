<?php

/*
 * CallsMcpEndpoint.php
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

namespace Tests\integration\Api\Mcp\Concerns;

use FireflyIII\Support\Facades\AppConfiguration;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * Drives the MCP server over its real HTTP mount (`/api/v1/mcp`) rather than the
 * in-process laravel/mcp harness, so the route, the `auth:api` + feature-flag
 * middleware, the MCP header validation, JSON-RPC dispatch and envelope serialisation
 * are all exercised.
 *
 * Requests speak protocol revision 2026-07-28 (protocol metadata in `params._meta` plus the
 * mirrored MCP-Protocol-Version / Mcp-Method / Mcp-Name headers); `initialize` and
 * legacyCall() use the pre-2026 stateless path older clients still take.
 */
trait CallsMcpEndpoint
{
    private const string MCP_ENDPOINT = '/api/v1/mcp';

    private const string MCP_PROTOCOL = '2026-07-28';

    /**
     * Flip the runtime feature flag the McpFeatureFlag middleware gates on.
     */
    protected function enableMcp(): void
    {
        AppConfiguration::set('allow_mcp', true);
    }

    /**
     * POST a single JSON-RPC request to the MCP endpoint as a 2026-07-28 client. Empty params
     * are encoded as a JSON object (`{}`) rather than an array so the server's schema
     * coercion sees the shape it expects. `initialize` only exists for legacy clients, so it
     * is sent without protocol metadata.
     *
     * `$toolset` is sent as the `toolset` query parameter; null leaves it off (the everyday default).
     *
     * @param array<string, mixed> $params
     */
    protected function mcpCall(string $method, array $params = [], ?string $toolset = null): TestResponse
    {
        if ('initialize' === $method) {
            return $this->legacyCall($method, $params, $toolset);
        }
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion'    => self::MCP_PROTOCOL,
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ...(array) ($params['_meta'] ?? [])
        ];
        $headers         = ['MCP-Protocol-Version' => self::MCP_PROTOCOL, 'Mcp-Method' => $method];
        $name            = match ($method) {
            'tools/call', 'prompts/get' => $params['name'] ?? null,
            'resources/read'            => $params['uri'] ?? null,
            default                     => null
        };
        if (is_string($name)) {
            $headers['Mcp-Name'] = $name;
        }

        return $this->rawMcpPost(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $headers, $toolset);
    }

    /**
     * POST a JSON-RPC request the way a pre-2026-07-28 client does: no `_meta` protocol fields
     * and no MCP request headers.
     *
     * @param array<string, mixed> $params
     */
    protected function legacyCall(string $method, array $params = [], ?string $toolset = null): TestResponse
    {
        return $this->rawMcpPost(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => [] === $params ? new \stdClass() : $params], [], $toolset);
    }

    /**
     * POST an arbitrary JSON-RPC body with extra headers (for header/metadata negative cases).
     *
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    protected function rawMcpPost(array $body, array $headers = [], ?string $toolset = null): TestResponse
    {
        $url = null === $toolset ? self::MCP_ENDPOINT : sprintf('%s?toolset=%s', self::MCP_ENDPOINT, urlencode($toolset));

        return $this->postJson($url, $body, ['Accept' => 'application/json, text/event-stream', ...$headers]);
    }

    /**
     * `tools/list` for each toolset, keyed by toolset name. Each set must arrive in one page;
     * many clients do not follow nextCursor.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    protected function toolsByToolset(): array
    {
        $tools = [];
        foreach (['everyday', 'admin'] as $toolset) {
            $result = $this->mcpCall('tools/list', [], $toolset)->assertOk()->json('result');
            Assert::assertArrayNotHasKey('nextCursor', $result, sprintf('tools/list paginated the %s toolset; trailing tools would be invisible to clients.', $toolset));
            $tools[$toolset] = $result['tools'] ?? [];
        }

        return $tools;
    }

    /**
     * Invoke a tool by its registered name and return the decoded JSON-RPC body.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    protected function callTool(string $name, array $arguments = []): array
    {
        return $this->mcpCall('tools/call', [
            'name'      => $name,
            'arguments' => [] === $arguments ? new \stdClass() : $arguments,
        ])->assertOk()->json();
    }

    /**
     * Decode the `result.content[0].text` JSON document a tool emits.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    protected function decodeToolPayload(array $body): array
    {
        $text = $body['result']['content'][0]['text'] ?? null;
        Assert::assertIsString($text, 'Tool response carries no text content.');

        /** @var array<string, mixed> */
        return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    }
}

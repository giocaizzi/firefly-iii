<?php

/*
 * RequireToolScope.php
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

namespace FireflyIII\Mcp\Http\Middleware;

use Closure;
use FireflyIII\Mcp\Servers\FireflyServer;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\Contracts\ScopeAuthorizable;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-call scope check on the MCP endpoint, after auth:api and the any-MCP-scope gate.
 *
 * `mcp:use` grants everything. Otherwise a `tools/call` of a read-only tool (readOnlyHint
 * true) or a `resources/read` needs `mcp:read`, and any other `tools/call` needs `mcp:write`.
 * Discovery and listing (server/discover, initialize, tools/list, prompts) need only the gate,
 * so every token sees the same tool list. A refused call gets HTTP 403 with an RFC 6750
 * `insufficient_scope` challenge naming the scope to ask for.
 */
final class RequireToolScope
{
    public const string SCOPE_READ  = 'mcp:read';
    public const string SCOPE_USE   = 'mcp:use';
    public const string SCOPE_WRITE = 'mcp:write';

    /**
     * Scopes a token may carry on the MCP endpoint, with their consent-screen descriptions.
     *
     * @var array<string, string>
     */
    public const array SCOPES = [
        self::SCOPE_USE   => 'Use MCP server',
        self::SCOPE_READ  => 'Read your Firefly III data through MCP',
        self::SCOPE_WRITE => 'Change your Firefly III data through MCP',
    ];

    /**
     * Tool name => readOnlyHint, built once from FireflyServer::TOOLS.
     *
     * @var null|array<string, bool>
     */
    private static ?array $readOnly = null;

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if (!$token instanceof ScopeAuthorizable || $token->can(self::SCOPE_USE)) {
            return $next($request);
        }

        // One JSON-RPC message per POST: laravel/mcp rejects batches.
        $message = $request->json()->all();
        $scope   = $this->requiredScope($message);
        if (null !== $scope && $token->cant($scope)) {
            return $this->insufficientScope($request, $scope, $message);
        }

        return $next($request);
    }

    /**
     * @param array<array-key, mixed> $message
     */
    private function requiredScope(array $message): ?string
    {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $name   = is_string($params['name'] ?? null) ? $params['name'] : '';

        return match ($message['method'] ?? null) {
            // missing or non-string name: the server answers with its own invalid-params error
            'tools/call'     => match (self::readOnlyTools()[$name] ?? null) {
                true    => self::SCOPE_READ,
                false   => self::SCOPE_WRITE,
                default => null, // unknown tool: the server answers "not found"
            },
            'resources/read' => self::SCOPE_READ,
            default          => null,
        };
    }

    /**
     * @param array<array-key, mixed> $message
     */
    private function insufficientScope(Request $request, string $scope, array $message): JsonResponse
    {
        $what        = 'tools/call' === ($message['method'] ?? null) ? sprintf('Tool [%s]', (string) ($message['params']['name'] ?? '')) : 'Reading resources';
        $description = sprintf('%s needs the %s or %s scope; this token has neither.', $what, $scope, self::SCOPE_USE);
        $challenge   = sprintf('Bearer realm="mcp", error="insufficient_scope", scope="%s", error_description="%s"', $scope, $description);
        $metadata    = app('router')->getRoutes()->getByName('mcp.oauth.protected-resource.nested');
        if ($metadata instanceof Route) {
            $challenge .= sprintf(', resource_metadata="%s"', route('mcp.oauth.protected-resource.nested', ['path' => $request->path()]));
        }

        return new JsonResponse(['error' => 'insufficient_scope', 'error_description' => $description, 'scope' => $scope], 403, ['WWW-Authenticate' => $challenge]);
    }

    /**
     * @return array<string, bool>
     */
    private static function readOnlyTools(): array
    {
        if (null === self::$readOnly) {
            self::$readOnly = [];
            foreach (FireflyServer::TOOLS as $class) {
                /** @var Tool $tool */
                $tool                          = Container::getInstance()->make($class);
                self::$readOnly[$tool->name()] = true === ($tool->annotations()['readOnlyHint'] ?? false);
            }
        }

        return self::$readOnly;
    }
}

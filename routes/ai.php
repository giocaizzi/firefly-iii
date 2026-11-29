<?php

/*
 * ai.php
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

use FireflyIII\Http\Middleware\McpFeatureFlag;
use FireflyIII\Mcp\Servers\FireflyServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
// TEMP: re-enable together with the CheckToken middleware below.
// use Laravel\Passport\Http\Middleware\CheckToken;

// MCP-spec OAuth discovery (WIP_MCP.md D-039). Registers:
//   GET /.well-known/oauth-protected-resource             (RFC 9728)
//   GET /.well-known/oauth-authorization-server           (RFC 8414)
//   POST /oauth/register                                  (RFC 7591 — Dynamic Client Registration)
// Auto-injects the `mcp:use` scope into Passport via Mcp::ensureMcpScope().
Mcp::oauthRoutes();

// MCP server mount. The path is literal (Laravel\Mcp\Server\Registrar::web()
// registers it as-is; routes/ai.php is loaded outside the api/ group, so the
// final URL is exactly /api/v1/mcp).
//
// Middleware order (top-down). Registrar::web() attaches laravel/mcp's own
// middleware when it creates the route, so anything added with ->middleware()
// runs after it; the feature flag sits in a surrounding group to run first.
//   1. McpFeatureFlag — if `allow_mcp` is off, return 404. The route simply
//      doesn't exist for that instance (POST, GET and DELETE alike), so clients
//      shouldn't try to OAuth in, and a malformed request can't reveal it.
//   2. laravel/mcp: ValidateOrigin (403 for a browser Origin other than loopback,
//      APP_URL or mcp.allowed_origins), ReorderJsonAccept, ValidateMcpHeaders
//      (2026-07-28 requests: MCP-Protocol-Version / Mcp-Method / Mcp-Name must
//      match the body, else 400 + JSON-RPC -32020), AddWwwAuthenticateHeader.
//   3. auth:api — Passport bearer auth; missing/invalid token returns 401 +
//      WWW-Authenticate (added by AddWwwAuthenticateHeader, which must wrap it),
//      which is what kicks MCP clients into the OAuth discovery flow.
//   4. CheckToken (scope=mcp:use) — token is valid but lacks the MCP scope.
//
// TEMP: the mcp:use scope gate is disabled for now. Firefly mints Personal
// Access Tokens with empty scopes, and Token::can() returns false on empty
// scopes, so CheckToken would 401 every existing PAT. Until PATs carry the
// scope (or OAuth becomes the only client path), any valid bearer is accepted.
// Re-enable by uncommenting the CheckToken import + line below and dropping the
// skip in McpScopeTest::testGivenTokenWithoutMcpUseScopeThenRequestIsRejected.
Route::middleware(McpFeatureFlag::class)->group(static function (): void {
    Mcp::web('/api/v1/mcp', FireflyServer::class)->middleware([
        'auth:api',
        // CheckToken::using('mcp:use'),
    ]);
});

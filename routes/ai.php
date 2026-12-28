<?php

use App\Http\Middleware\EnsureMcpAccess;
use App\Http\Middleware\NoIndex;
use App\Mcp\Servers\TeamPmServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
 * The OAuth metadata (.well-known) and dynamic client registration (POST /oauth/register) Claude uses to connect.
 * Passport serves /oauth/authorize and /oauth/token itself. Only Claude's redirect domains may register (config/mcp.php).
 */
Route::middleware(['throttle:10,1', NoIndex::class])->group(function (): void {
    Mcp::oauthRoutes();
});

Mcp::web('/mcp', TeamPmServer::class)
    ->middleware(['auth:api', EnsureMcpAccess::class, 'throttle:mcp', NoIndex::class])
    ->name('mcp');

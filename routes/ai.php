<?php

use App\Http\Middleware\AuthenticateMcp;
use App\Http\Middleware\EnsureApiUserIsActive;
use App\Mcp\Servers\TaskTrackerServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Mcp::oauthRoutes();

foreach (Route::getRoutes()->getRoutes() as $route) {
    if ($route->uri() === 'oauth/register' && in_array('POST', $route->methods(), true)) {
        $route->middleware('throttle:10,1');
    }
}

Mcp::web('/mcp', TaskTrackerServer::class)
    ->middleware([AuthenticateMcp::class, EnsureApiUserIsActive::class, 'throttle:60,1']);

Mcp::local('tasktracker', TaskTrackerServer::class);

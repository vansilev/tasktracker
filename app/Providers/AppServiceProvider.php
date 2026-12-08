<?php

namespace App\Providers;

use App\Http\Controllers\McpOAuthRegisterController;
use App\Listeners\LogSuccessfulLogin;
use App\Models\BillingItem;
use App\Models\Task;
use App\Policies\BillingItemPolicy;
use App\Policies\TaskPolicy;
use App\Services\SettingsService;
use DateInterval;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(SettingsService::class);

        // Set before routes/ai.php runs, so dynamic registration keeps this scope.
        Passport::tokensExpireIn(new DateInterval('PT12H'));
        Passport::refreshTokensExpireIn(new DateInterval('P30D'));
        Passport::tokensCan([
            'mcp:use' => 'Use Task Tracker through an AI client',
        ]);

        $this->app->bind(OAuthRegisterController::class, McpOAuthRegisterController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::authorizationView('mcp.authorize');

        Gate::policy(Task::class, TaskPolicy::class);
        Gate::policy(BillingItem::class, BillingItemPolicy::class);

        Event::listen(Login::class, LogSuccessfulLogin::class);
    }
}

<?php

namespace App\Providers;

use App\Models\User;
use App\Services\JalaliDate;
use App\Services\RustEngineClient;
use App\Services\SettingService;
use App\Services\TelegramClient;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(JalaliDate::class);
        $this->app->singleton(SettingService::class);
        $this->app->scoped(TelegramClient::class);
        $this->app->scoped(RustEngineClient::class);
    }

    public function boot(): void
    {
        Paginator::useTailwind();

        Gate::define('owner', fn (User $user): bool => $user->isOwner());
        Gate::define('admin', fn (User $user): bool => $user->isAdmin());
        Gate::define('permission', fn (User $user, string $permission): bool => $user->hasPermission($permission));
    }
}

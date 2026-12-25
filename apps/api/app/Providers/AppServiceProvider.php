<?php

namespace App\Providers;

use App\Auth\DevelopmentActor;
use App\Models\User;
use App\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CurrentCompany::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->refuseDevDriverInProduction();

        Auth::viaRequest(DevelopmentActor::DRIVER, DevelopmentActor::resolve(...));

        // The development actor may do everything. Anyone else is refused until M6 adds the role rules.
        Gate::before(fn (User $user): ?bool => DevelopmentActor::isActive() ? true : null);
    }

    private function refuseDevDriverInProduction(): void
    {
        if ($this->app->isProduction() && DevelopmentActor::isActive()) {
            throw new RuntimeException('AUTH_DRIVER=dev is not allowed in production.');
        }
    }
}

<?php

namespace App\Providers;

use App\Auth\DevelopmentActor;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->refuseDevDriverInProduction();

        Auth::viaRequest(DevelopmentActor::DRIVER, DevelopmentActor::resolve(...));
    }

    private function refuseDevDriverInProduction(): void
    {
        if ($this->app->isProduction() && DevelopmentActor::isActive()) {
            throw new RuntimeException('AUTH_DRIVER=dev is not allowed in production.');
        }
    }
}

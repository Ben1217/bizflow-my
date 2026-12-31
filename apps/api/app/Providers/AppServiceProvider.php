<?php

namespace App\Providers;

use App\Auth\DevelopmentActor;
use App\Models\User;
use App\Tenancy\CurrentCompany;
use Illuminate\Foundation\Console\ServeCommand;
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
        $this->refuseDevDriverOutsideDevelopment();

        // "artisan serve" hides other variables of the container from the app, and the compose files set these.
        array_push(
            ServeCommand::$passthroughVariables,
            'MYINVOIS_IDENTITY_URL', 'MYINVOIS_API_URL', 'MYINVOIS_PORTAL_URL', 'MYINVOIS_ALLOW_PRODUCTION', 'INVOICE_NUMBER_PREFIX',
            'CREDIT_NOTE_NUMBER_PREFIX', 'DEBIT_NOTE_NUMBER_PREFIX', 'REDIS_HOST',
        );

        Auth::viaRequest(DevelopmentActor::DRIVER, DevelopmentActor::resolve(...));

        // The development actor may do everything. Anyone else is refused until M6 adds the role rules.
        Gate::before(fn (User $user): ?bool => DevelopmentActor::isActive() ? true : null);
    }

    private function refuseDevDriverOutsideDevelopment(): void
    {
        if (DevelopmentActor::isActive() && ! $this->app->environment('local', 'testing')) {
            throw new RuntimeException("AUTH_DRIVER=dev is not allowed in {$this->app->environment()}.");
        }
    }
}

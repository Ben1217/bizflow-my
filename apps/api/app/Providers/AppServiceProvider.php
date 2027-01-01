<?php

namespace App\Providers;

use App\Auth\DevelopmentActor;
use App\Models\User;
use App\Tenancy\CurrentCompany;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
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

        // Until other roles exist, an owner may do everything in the company of the request. Horizon has no company, so it
        // stays closed: it shows the jobs of all of them.
        Gate::before(fn (User $user): ?bool => DevelopmentActor::isActive() || $this->ownsCurrentCompany($user) ? true : null);
        Gate::define('view-current-user', fn (User $user): bool => true);

        $this->limitLogins();
    }

    private function ownsCurrentCompany(User $user): bool
    {
        $currentCompany = $this->app->make(CurrentCompany::class);

        return $currentCompany->isSet() && $user->owns($currentCompany->get());
    }

    private function limitLogins(): void
    {
        // The second limit of each stops one visitor from going through many accounts.
        RateLimiter::for('login', fn (Request $request): array => [
            Limit::perMinute(5)->by("login|{$this->emailOf($request)}|{$request->ip()}"),
            Limit::perMinute(30)->by("login|{$request->ip()}"),
        ]);
        RateLimiter::for('forgot-password', fn (Request $request): array => [
            Limit::perMinute(3)->by("forgot-password|{$this->emailOf($request)}"),
            Limit::perMinute(10)->by("forgot-password|{$request->ip()}"),
        ]);
    }

    // MySQL ignores capitals and accents when it looks for an email, so the limits must too.
    private function emailOf(Request $request): string
    {
        $email = $request->input('email');

        return is_string($email) ? Str::transliterate(Str::lower($email)) : '';
    }

    private function refuseDevDriverOutsideDevelopment(): void
    {
        if (DevelopmentActor::isActive() && ! $this->app->environment('local', 'testing')) {
            throw new RuntimeException("AUTH_DRIVER=dev is not allowed in {$this->app->environment()}.");
        }
    }
}

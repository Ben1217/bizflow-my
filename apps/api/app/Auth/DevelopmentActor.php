<?php

namespace App\Auth;

use App\Models\User;

/**
 * Stands in for a login until M6: with AUTH_DRIVER=dev, every request runs as the seeded Owner.
 */
class DevelopmentActor
{
    public const DRIVER = 'dev';

    public const EMAIL = 'owner@bizflow.test';

    public static function resolve(): ?User
    {
        return User::where('email', self::EMAIL)->first();
    }

    public static function isActive(): bool
    {
        return config('auth.guards.web.driver') === self::DRIVER;
    }
}

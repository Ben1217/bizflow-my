<?php

namespace App\Auth;

use App\Models\User;

/**
 * Stands in for a login: with AUTH_DRIVER=dev, every request runs as the seeded Owner. Most tests use it.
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

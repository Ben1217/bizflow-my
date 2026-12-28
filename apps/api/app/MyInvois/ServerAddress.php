<?php

namespace App\MyInvois;

use Illuminate\Support\Facades\App;
use LogicException;

/**
 * Where LHDN's servers are. Secrets and invoices are sent to them, and buyers trust what the portal shows, so it must be
 * a safe connection. Invoices in production are real, so its addresses need a setting of their own.
 */
class ServerAddress
{
    public const SETTINGS = ['identity_url', 'api_url', 'portal_url'];

    private const LHDN = 'hasil.gov.my';

    // How the names of LHDN's sandbox start. Any other name under its domain counts as production.
    private const SANDBOX = 'preprod';

    /**
     * @param  value-of<self::SETTINGS>  $setting
     */
    public static function of(string $setting): string
    {
        $url = config("myinvois.{$setting}");
        $name = 'MYINVOIS_'.strtoupper($setting);
        if (! is_string($url) || $url === '') {
            throw new LogicException("{$name} is not set.");
        }
        if (! str_starts_with($url, 'https://') && ! App::environment('local', 'testing')) {
            throw new LogicException("{$name} must start with https, because it needs a safe connection.");
        }

        self::refuseProductionUnlessAllowed($name, $url);

        return rtrim($url, '/');
    }

    /**
     * Whether a setting leads to LHDN itself, its sandbox included. Without a setting it leads nowhere.
     *
     * @param  value-of<self::SETTINGS>  $setting
     */
    public static function isRealLhdn(string $setting): bool
    {
        $url = config("myinvois.{$setting}");
        $host = is_string($url) ? self::host($url) : null;

        return $host !== null && self::isOfLhdn($host);
    }

    private static function refuseProductionUnlessAllowed(string $name, string $url): void
    {
        $host = self::host($url) ?? throw new LogicException("{$name} is not a web address.");
        $isProduction = self::isOfLhdn($host) && ! str_starts_with($host, self::SANDBOX);

        if ($isProduction && config('myinvois.allow_production') !== true) {
            throw new LogicException("{$name} is a production address of LHDN, and MYINVOIS_ALLOW_PRODUCTION is not true.");
        }
    }

    private static function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        // A name may end with a dot and still be the same one.
        return is_string($host) ? rtrim(strtolower($host), '.') : null;
    }

    private static function isOfLhdn(string $host): bool
    {
        return $host === self::LHDN || str_ends_with($host, '.'.self::LHDN);
    }
}

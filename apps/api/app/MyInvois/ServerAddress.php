<?php

namespace App\MyInvois;

use Illuminate\Support\Facades\App;
use LogicException;

/**
 * Where LHDN's servers are. Secrets and invoices are sent there, so it must be a safe connection.
 */
class ServerAddress
{
    /**
     * @param  'identity_url'|'api_url'  $setting
     */
    public static function of(string $setting): string
    {
        $url = config("myinvois.{$setting}");
        $name = 'MYINVOIS_'.strtoupper($setting);
        if (! is_string($url) || $url === '') {
            throw new LogicException("{$name} is not set.");
        }
        if (! str_starts_with($url, 'https://') && ! App::environment('local', 'testing')) {
            throw new LogicException("{$name} must start with https, because secrets are sent to it.");
        }

        return rtrim($url, '/');
    }
}

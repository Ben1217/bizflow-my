<?php

namespace App\MyInvois;

use SensitiveParameter;

readonly class AccessToken
{
    public function __construct(
        #[SensitiveParameter] public string $value,
        public int $secondsToLive,
    ) {}
}

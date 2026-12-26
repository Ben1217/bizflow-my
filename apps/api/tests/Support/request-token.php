<?php

// Asks for an access token in a process of its own, for AccessTokenConcurrencyTest.

use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\MyInvois\AccessTokens;
use App\Tenancy\CurrentCompany;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$app->make(CurrentCompany::class)->set(Company::query()->findOrFail($argv[1]));
$connection = MyInvoisConnection::query()->sole();

echo "ready\n";
echo $app->make(AccessTokens::class)->of($connection);

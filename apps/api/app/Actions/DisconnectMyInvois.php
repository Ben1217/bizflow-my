<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\MyInvoisConnection;
use App\Models\User;
use App\MyInvois\AccessTokens;
use Illuminate\Support\Facades\DB;

/**
 * Deletes what a company logs in to LHDN with. Asking twice is not a mistake.
 */
class DisconnectMyInvois
{
    public function __construct(private readonly AccessTokens $accessTokens) {}

    public function handle(User $user): void
    {
        $connection = DB::transaction(function () use ($user): ?MyInvoisConnection {
            $connection = MyInvoisConnection::query()->lockForUpdate()->first();
            if ($connection !== null) {
                $connection->delete();
                AuditLog::ofMyInvoisConnection('disconnected', $connection, $user);
            }

            return $connection;
        });

        if ($connection !== null) {
            // The details are gone by now, and the token runs out by itself.
            rescue(fn () => $this->accessTokens->forget($connection));
        }
    }
}

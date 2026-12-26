<?php

namespace App\Models;

use App\Tenancy\BelongsToCompany;
use Database\Factories\MyInvoisConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a company logs in to LHDN's MyInvois with. Only ConnectMyInvois may write the details, because it checks them.
 *
 * @property Carbon $last_verified_at when LHDN last accepted them
 */
#[Hidden(['client_secret_1', 'client_secret_2'])]
class MyInvoisConnection extends Model
{
    /** @use HasFactory<MyInvoisConnectionFactory> */
    use BelongsToCompany, HasFactory, HasUlids;

    // Laravel would call it my_invois_connections.
    protected $table = 'myinvois_connections';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'client_secret_1' => 'encrypted',
            'client_secret_2' => 'encrypted',
            'last_verified_at' => 'datetime',
        ];
    }
}

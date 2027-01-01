<?php

namespace App\Http\Controllers;

use App\Http\Resources\DashboardResource;
use App\Invoicing\Dashboard;
use App\Models\SalesDocument;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class DashboardController extends Controller
{
    #[Authorize('viewAny', SalesDocument::class)]
    public function __invoke(Dashboard $dashboard): DashboardResource
    {
        return new DashboardResource($dashboard);
    }
}

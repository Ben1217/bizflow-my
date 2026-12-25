<?php

namespace App\Http\Controllers;

use App\Http\Resources\CurrentUserResource;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class CurrentUserController extends Controller
{
    #[Authorize('view-current-user')]
    public function __invoke(Request $request): CurrentUserResource
    {
        return new CurrentUserResource($request->user());
    }
}

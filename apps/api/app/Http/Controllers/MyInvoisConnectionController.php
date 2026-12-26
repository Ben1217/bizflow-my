<?php

namespace App\Http\Controllers;

use App\Actions\ConnectMyInvois;
use App\Actions\DisconnectMyInvois;
use App\Http\Requests\ConnectMyInvoisRequest;
use App\Http\Resources\MyInvoisConnectionResource;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use App\MyInvois\MyInvoisUnavailableException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class MyInvoisConnectionController extends Controller
{
    #[Authorize('view', 'company')]
    public function show(Company $company): JsonResponse
    {
        $connection = MyInvoisConnection::query()->first();

        return response()->json(['data' => $connection === null ? null : new MyInvoisConnectionResource($connection)]);
    }

    #[Authorize('update', 'company')]
    public function update(ConnectMyInvoisRequest $request, Company $company, ConnectMyInvois $connectMyInvois): MyInvoisConnectionResource
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $connection = $connectMyInvois->handle($company, $request->details(), $user);
        } catch (MyInvoisUnavailableException $exception) {
            report($exception);
            abort(Response::HTTP_BAD_GATEWAY, 'LHDN could not be reached, so nothing was saved. Try again later.');
        }

        return new MyInvoisConnectionResource($connection);
    }

    #[Authorize('update', 'company')]
    public function destroy(Request $request, Company $company, DisconnectMyInvois $disconnectMyInvois): Response
    {
        /** @var User $user */
        $user = $request->user();
        $disconnectMyInvois->handle($user);

        return response()->noContent();
    }
}

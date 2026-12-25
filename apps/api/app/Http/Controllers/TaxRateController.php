<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveTaxRateRequest;
use App\Http\Resources\TaxRateResource;
use App\Models\Company;
use App\Models\TaxRate;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class TaxRateController extends Controller
{
    private const PER_PAGE = 20;

    // MySQL's error when other rows still point to the row that is deleted.
    private const ROW_IS_REFERENCED = 1451;

    #[Authorize('viewAny', TaxRate::class)]
    public function index(): AnonymousResourceCollection
    {
        // The ID makes the order stable when names repeat, so no rate is skipped between pages.
        return TaxRateResource::collection(
            TaxRate::query()->orderBy('name')->orderBy('id')->paginate(self::PER_PAGE),
        );
    }

    #[Authorize('create', TaxRate::class)]
    public function store(SaveTaxRateRequest $request): TaxRateResource
    {
        return new TaxRateResource(TaxRate::create($request->validated()));
    }

    #[Authorize('view', 'taxRate')]
    public function show(Company $company, TaxRate $taxRate): TaxRateResource
    {
        return new TaxRateResource($taxRate);
    }

    #[Authorize('update', 'taxRate')]
    public function update(SaveTaxRateRequest $request, Company $company, TaxRate $taxRate): TaxRateResource
    {
        $taxRate->update($request->validated());

        return new TaxRateResource($taxRate);
    }

    #[Authorize('delete', 'taxRate')]
    public function destroy(Company $company, TaxRate $taxRate): Response|JsonResponse
    {
        try {
            $taxRate->delete();
        } catch (QueryException $exception) { // @phpstan-ignore catch.neverThrown (delete() runs a query, so it can)
            // Asking the database, instead of looking first, leaves no gap for a product saved at the same moment.
            if (($exception->errorInfo[1] ?? null) !== self::ROW_IS_REFERENCED) {
                throw $exception;
            }

            return response()->json(
                ['message' => 'Products still use this tax rate, so it cannot be deleted.'],
                Response::HTTP_CONFLICT,
            );
        }

        return response()->noContent();
    }
}

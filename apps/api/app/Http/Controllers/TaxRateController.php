<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveTaxRateRequest;
use App\Http\Resources\TaxRateResource;
use App\Models\Company;
use App\Models\TaxRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class TaxRateController extends Controller
{
    private const PER_PAGE = 20;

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
        return $this->deleteUnlessUsed($taxRate, 'Products or invoices still use this tax rate, so it cannot be deleted.');
    }
}

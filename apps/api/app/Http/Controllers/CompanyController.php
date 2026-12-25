<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateCompanyRequest;
use App\Http\Resources\CompanyResource;
use App\Models\Company;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class CompanyController extends Controller
{
    #[Authorize('view', 'company')]
    public function show(Company $company): CompanyResource
    {
        return new CompanyResource($company);
    }

    #[Authorize('update', 'company')]
    public function update(UpdateCompanyRequest $request, Company $company): CompanyResource
    {
        $company->update($request->validated());

        return new CompanyResource($company);
    }
}

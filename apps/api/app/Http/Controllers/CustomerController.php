<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveCustomerRequest;
use App\Http\Resources\CustomerListResource;
use App\Http\Resources\CustomerResource;
use App\Models\Company;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class CustomerController extends Controller
{
    private const PER_PAGE = 20;

    // The ID value is missing here, because encrypted text cannot be searched.
    private const SEARCHABLE = ['name', 'tin', 'phone', 'email'];

    #[Authorize('viewAny', Customer::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['search' => ['nullable', 'string', 'max:300']]);
        // In LIKE, % and _ stand for any text, so they are escaped to search for the characters themselves.
        $search = addcslashes($request->string('search')->value(), '\\%_');

        // The ID makes the order stable when names repeat, so no customer is skipped between pages.
        return CustomerListResource::collection(
            Customer::query()
                ->when($search !== '', fn (Builder $query) => $query->whereAny(self::SEARCHABLE, 'like', "%{$search}%"))
                ->orderBy('name')
                ->orderBy('id')
                ->paginate(self::PER_PAGE),
        );
    }

    #[Authorize('create', Customer::class)]
    public function store(SaveCustomerRequest $request): CustomerResource
    {
        return new CustomerResource(Customer::create($request->validated()));
    }

    #[Authorize('view', 'customer')]
    public function show(Company $company, Customer $customer): CustomerResource
    {
        return new CustomerResource($customer);
    }

    #[Authorize('update', 'customer')]
    public function update(SaveCustomerRequest $request, Company $company, Customer $customer): CustomerResource
    {
        $customer->update($request->validated());

        return new CustomerResource($customer);
    }

    #[Authorize('delete', 'customer')]
    public function destroy(Company $company, Customer $customer): Response|JsonResponse
    {
        return $this->deleteUnlessUsed($customer, 'Invoices still use this customer, so it cannot be deleted.');
    }
}

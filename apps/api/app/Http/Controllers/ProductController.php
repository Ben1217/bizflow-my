<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveProductRequest;
use App\Http\Resources\ProductListResource;
use App\Http\Resources\ProductResource;
use App\Models\Company;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class ProductController extends Controller
{
    private const PER_PAGE = 20;

    private const SEARCHABLE = ['sku', 'name'];

    #[Authorize('viewAny', Product::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['search' => ['nullable', 'string', 'max:300']]);
        // In LIKE, % and _ stand for any text, so they are escaped to search for the characters themselves.
        $search = addcslashes($request->string('search')->value(), '\\%_');

        // The ID makes the order stable when names repeat, so no product is skipped between pages.
        return ProductListResource::collection(
            Product::query()
                ->with('defaultTaxRate')
                ->when($search !== '', fn (Builder $query) => $query->whereAny(self::SEARCHABLE, 'like', "%{$search}%"))
                ->orderBy('name')
                ->orderBy('id')
                ->paginate(self::PER_PAGE),
        );
    }

    #[Authorize('create', Product::class)]
    public function store(SaveProductRequest $request): ProductResource
    {
        return new ProductResource(Product::create($request->validated()));
    }

    #[Authorize('view', 'product')]
    public function show(Company $company, Product $product): ProductResource
    {
        return new ProductResource($product);
    }

    #[Authorize('update', 'product')]
    public function update(SaveProductRequest $request, Company $company, Product $product): ProductResource
    {
        $product->update($request->validated());

        return new ProductResource($product);
    }

    #[Authorize('delete', 'product')]
    public function destroy(Company $company, Product $product): Response
    {
        $product->delete();

        return response()->noContent();
    }
}

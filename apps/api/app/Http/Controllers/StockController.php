<?php

namespace App\Http\Controllers;

use App\Http\Resources\StockResource;
use App\Models\Product;
use App\Models\StockLevel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class StockController extends Controller
{
    private const PER_PAGE = 20;

    #[Authorize('viewAny', StockLevel::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['search' => ['nullable', 'string', 'max:300']]);

        // The ID makes the order stable when names repeat, so no product is skipped between pages.
        return StockResource::collection(
            Product::query()
                ->with('stockLevel')
                ->where('track_stock', true)
                ->matching($request->string('search')->value())
                ->orderBy('name')
                ->orderBy('id')
                ->paginate(self::PER_PAGE),
        );
    }
}

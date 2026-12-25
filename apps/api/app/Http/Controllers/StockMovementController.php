<?php

namespace App\Http\Controllers;

use App\Actions\ChangeStock;
use App\Enums\StockReason;
use App\Http\Requests\AdjustStockRequest;
use App\Http\Resources\StockMovementResource;
use App\Models\Company;
use App\Models\Product;
use App\Models\StockMovement;
use App\Stock\StockChangeRefusedException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\Validation\ValidationException;

class StockMovementController extends Controller
{
    private const PER_PAGE = 20;

    #[Authorize('viewAny', StockMovement::class)]
    public function index(Company $company, Product $product): AnonymousResourceCollection
    {
        // The ID makes the order stable when times repeat, so no movement is skipped between pages.
        return StockMovementResource::collection(
            StockMovement::query()
                ->with('user')
                ->where('product_id', $product->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(self::PER_PAGE),
        )->additional(['stock_level' => $product->currentStock()]);
    }

    #[Authorize('create', StockMovement::class)]
    public function store(
        AdjustStockRequest $request,
        Company $company,
        Product $product,
        ChangeStock $changeStock,
    ): StockMovementResource {
        try {
            $movement = $changeStock->handle(
                $product,
                StockReason::from($request->validated('reason')),
                $request->validated('quantity'),
                $request->validated('note'),
                $request->user(),
            );
        } catch (StockChangeRefusedException $exception) {
            throw ValidationException::withMessages([$exception->field => $exception->getMessage()]);
        }

        return new StockMovementResource($movement);
    }
}

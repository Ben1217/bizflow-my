<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

abstract class Controller
{
    // MySQL's error when other rows still point to the row that is deleted.
    private const ROW_IS_REFERENCED = 1451;

    /**
     * Asking the database, instead of looking first, leaves no gap for a record saved at the same moment.
     */
    protected function deleteUnlessUsed(Model $record, string $refusal): Response|JsonResponse
    {
        try {
            $record->delete();
        } catch (QueryException $exception) { // @phpstan-ignore catch.neverThrown (delete() runs a query, so it can)
            if (($exception->errorInfo[1] ?? null) !== self::ROW_IS_REFERENCED) {
                throw $exception;
            }

            return response()->json(['message' => $refusal], Response::HTTP_CONFLICT);
        }

        return response()->noContent();
    }
}

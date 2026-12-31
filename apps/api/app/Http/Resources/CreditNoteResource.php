<?php

namespace App\Http\Resources;

use App\Models\SalesDocumentLine;

class CreditNoteResource extends NoteResource
{
    /**
     * @return array<string, mixed>
     */
    protected function kindOfLine(SalesDocumentLine $line): array
    {
        return [
            'credits' => $line->goods_returned === null ? 'amount' : 'quantity',
            'goods_returned' => $line->goods_returned,
        ];
    }
}

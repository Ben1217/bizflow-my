@use('App\Enums\DocumentType')
@use('App\Invoicing\PrintedNumber')
{{-- The lines of a credit or debit note, for pdf/invoice.blade.php. "Line" is the number of the line on the invoice. --}}
@php($isCredit = $note->type === DocumentType::CreditNote)
<table class="lines">
    <thead>
        <tr>
            <th style="width: 8%">Invoice line</th>
            <th style="width: {{ $isCredit ? 38 : 53 }}%">Description</th>
            @if ($isCredit)
                <th style="width: 15%" class="number">Credited</th>
            @endif
            <th style="width: 13%" class="number">Before tax (RM)</th>
            <th style="width: 12%" class="number">Tax (RM)</th>
            <th style="width: 14%" class="number">Total (RM)</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($note->lines as $line)
            <tr>
                <td>{{ $line->originalLine?->position }}</td>
                <td>
                    {{ $line->description }}
                    <div class="small">{{ $line->tax_name }}</div>
                    @if ($line->tax_exemption_reason)
                        <div class="small">{{ $line->tax_exemption_reason }}</div>
                    @endif
                </td>
                @if ($isCredit)
                    {{-- Only a quantity says whether the goods came back. --}}
                    <td class="number">{{ $line->goods_returned === null ? 'Amount only' : PrintedNumber::quantity($line->quantity).' '.$line->unit_code }}</td>
                @endif
                <td class="number">{{ PrintedNumber::money($line->taxable) }}</td>
                <td class="number">{{ PrintedNumber::money($line->tax) }}</td>
                <td class="number">{{ PrintedNumber::money($line->total) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

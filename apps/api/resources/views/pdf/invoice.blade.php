@use('App\Invoicing\PrintedNumber')
@use('App\Models\SalesDocument')
{{-- Prints an invoice, or a credit or debit note, which is then both $invoice and $note.
     Printed by App\Invoicing\InvoicePdf, with the CSS that Dompdf knows: no grid or flex, and tables for columns.
     Text of the user is never bold, because the font for Chinese has no bold. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $name }} {{ $invoice->number }}</title>
    <style>
        /* Widths are a share of the table, on the cells of its first row. Dompdf ignores them in <col>. */
        @page { margin: 15mm 15mm 20mm; }
        body { margin: 0; font-family: 'DejaVu Sans', 'Noto Sans SC', sans-serif; font-size: 8.5pt; line-height: 1.35; color: #111; }
        h1 { margin: 0 0 3mm; font-size: 18pt; line-height: 1.1; }
        .cancelled { margin: 0 0 3mm; font-size: 14pt; font-weight: bold; color: #b91c1c; }
        h2 { margin: 0 0 1mm; font-size: 8.5pt; color: #444; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { padding: 0; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
        th { font-weight: normal; color: #444; }
        .number { text-align: right; }
        .top { margin-bottom: 6mm; }
        .top .main { width: 80%; }
        .top .facts th { width: 24%; }
        .top .facts td { width: 76%; }
        .qr { width: 20%; height: 32mm; }
        /* The white border is a part of the image. Without it the code is still wider than 32 mm. */
        .with-qr .main { width: 77%; }
        .with-qr .qr { width: 23%; text-align: right; }
        .qr img { width: 40mm; height: 40mm; }
        .parties { margin-bottom: 6mm; }
        .parties td { width: 48%; }
        .parties .gap { width: 4%; }
        .name { font-size: 10pt; }
        .lines { margin-bottom: 5mm; font-size: 7.5pt; }
        .lines th { padding: 1.5mm 1mm; border-bottom: 0.3mm solid #111; font-weight: bold; color: #111; vertical-align: bottom; overflow-wrap: normal; }
        .lines td { padding: 1.5mm 1mm; border-bottom: 0.1mm solid #999; }
        .small { font-size: 6.5pt; color: #444; }
        .sums { page-break-inside: avoid; }
        .sums .left { width: 51%; }
        .sums .gap { width: 6%; }
        .sums .right { width: 43%; }
        .taxes th { width: 30%; }
        .taxes .type { width: 40%; }
        .totals th { width: 48%; }
        .totals td { width: 52%; }
        .taxes th, .taxes td, .totals th, .totals td { padding: 0.8mm 0; }
        .taxes thead th { border-bottom: 0.1mm solid #999; }
        .totals .payable th, .totals .payable td { padding-top: 1.5mm; border-top: 0.3mm solid #111; font-size: 10pt; font-weight: bold; color: #111; }
        .notes { margin-top: 6mm; }
        .reason { margin-bottom: 6mm; }
        .notes div, .reason div { white-space: pre-line; overflow-wrap: anywhere; }
    </style>
</head>
<body>
<table class="top {{ $qrCode ? 'with-qr' : '' }}">
    <tr>
        <td class="main">
            <h1>{{ $name }}</h1>
            @if ($invoice->cancelled_at)
                <div class="cancelled">CANCELLED</div>
            @endif
            <table class="facts">
                <tr><th>{{ $name }} number</th><td>{{ $invoice->number }}</td></tr>
                @if ($note)
                    <tr><th>For invoice</th><td>{{ $note->invoice->number }}</td></tr>
                @endif
                <tr><th>Issue date</th><td>{{ $invoice->issue_date?->format('j M Y') }}</td></tr>
                @if ($invoice->due_date)
                    <tr><th>Due date</th><td>{{ $invoice->due_date->format('j M Y') }}</td></tr>
                @endif
                @if ($invoice->payment_terms)
                    <tr><th>Payment terms</th><td>{{ $invoice->payment_terms }}</td></tr>
                @endif
                @if ($invoice->cancelled_at)
                    <tr><th>Cancelled on</th><td>{{ $invoice->cancelled_at->timezone(SalesDocument::TIME_ZONE)->format('j M Y, g:i a') }}</td></tr>
                @endif
                @if ($acceptedSubmission)
                    {{-- The time in the document that LHDN has, which is in UTC. --}}
                    <tr><th>Sent to LHDN</th><td>{{ $acceptedSubmission->issued_at->utc()->format('j M Y, g:i a') }} UTC ({{ $acceptedSubmission->issued_at->copy()->timezone(SalesDocument::TIME_ZONE)->format('j M Y, g:i a') }} Malaysian time)</td></tr>
                @endif
                @if ($validSubmission)
                    <tr><th>LHDN document ID</th><td>{{ $validSubmission->document_uuid }}</td></tr>
                    @if ($validSubmission->validated_at)
                        <tr><th>Validated by LHDN</th><td>{{ $validSubmission->validated_at->timezone(SalesDocument::TIME_ZONE)->format('j M Y, g:i a') }}</td></tr>
                    @endif
                @endif
            </table>
        </td>
        {{-- Empty until LHDN finds it valid. --}}
        <td class="qr">@if ($qrCode)<img src="{{ $qrCode }}" alt="QR code of this document at LHDN">@endif</td>
    </tr>
</table>

<table class="parties">
    <tr>
        @foreach (['Seller' => $seller, 'Buyer' => $buyer] as $heading => $party)
            @if (! $loop->first)
                <td class="gap"></td>
            @endif
            <td>
                <h2>{{ $heading }}</h2>
                <div class="name">{{ $party['name'] }}</div>
                @foreach ($party['address'] as $addressLine)
                    <div>{{ $addressLine }}</div>
                @endforeach
                @foreach ($party['details'] as $label => $value)
                    <div>{{ $label }}: {{ $value }}</div>
                @endforeach
            </td>
        @endforeach
    </tr>
</table>

@if ($note)
    <div class="reason">
        <h2>Reason</h2>
        <div>{{ $note->note_reason }}</div>
    </div>
    @include('pdf.note-lines')
@else
<table class="lines">
    <thead>
        <tr>
            <th style="width: 4%">No.</th>
            <th style="width: 30%">Description</th>
            <th style="width: 10%" class="number">Quantity</th>
            <th style="width: 11%" class="number">Price (RM)</th>
            <th style="width: 10%" class="number">Discount (RM)</th>
            <th style="width: 12%" class="number">Before tax (RM)</th>
            <th style="width: 10%" class="number">Tax (RM)</th>
            <th style="width: 13%" class="number">Total (RM)</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($invoice->lines as $line)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>
                    {{ $line->description }}
                    <div class="small">{{ $line->tax_name }}</div>
                    @if ($line->tax_exemption_reason)
                        <div class="small">{{ $line->tax_exemption_reason }}</div>
                    @endif
                </td>
                <td class="number">{{ PrintedNumber::quantity($line->quantity) }} {{ $line->unit_code }}</td>
                <td class="number">{{ PrintedNumber::price($line->unit_price) }}</td>
                <td class="number">{{ PrintedNumber::money($line->discount) }}</td>
                <td class="number">{{ PrintedNumber::money($line->taxable) }}</td>
                <td class="number">{{ PrintedNumber::money($line->tax) }}</td>
                <td class="number">{{ PrintedNumber::money($line->total) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@endif

<table class="sums">
    <tr>
        <td class="left">
            <h2>Tax by type</h2>
            <table class="taxes">
                <thead>
                    <tr><th class="type">Type</th><th class="number">Before tax (RM)</th><th class="number">Tax (RM)</th></tr>
                </thead>
                <tbody>
                    @foreach ($invoice->taxSubtotals() as $subtotal)
                        <tr>
                            <td>{{ $subtotal->taxType->label() }}</td>
                            <td class="number">{{ PrintedNumber::money((string) $subtotal->taxable) }}</td>
                            <td class="number">{{ PrintedNumber::money((string) $subtotal->tax) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </td>
        <td class="gap"></td>
        <td class="right">
            <table class="totals">
                <tr><th>Total excluding tax</th><td class="number">RM {{ PrintedNumber::money($invoice->total_excluding_tax) }}</td></tr>
                <tr><th>Tax</th><td class="number">RM {{ PrintedNumber::money($invoice->total_tax) }}</td></tr>
                <tr><th>Total including tax</th><td class="number">RM {{ PrintedNumber::money($invoice->total_including_tax) }}</td></tr>
                @if ($note ? (float) $invoice->rounding !== 0.0 : $invoice->round_to_five_sen)
                    <tr><th>Rounding</th><td class="number">RM {{ PrintedNumber::money($invoice->rounding) }}</td></tr>
                @endif
                <tr class="payable"><th>{{ $totalLabel }}</th><td class="number">RM {{ PrintedNumber::money($invoice->total_payable) }}</td></tr>
            </table>
        </td>
    </tr>
</table>

@if ($invoice->notes)
    <div class="notes">
        <h2>Notes</h2>
        <div>{{ $invoice->notes }}</div>
    </div>
@endif
</body>
</html>

<?php

namespace App\Invoicing;

use App\Actions\IssueInvoice;
use App\Models\Company;
use App\Models\SalesDocument;
use Illuminate\Support\Str;

/**
 * Finds text on a draft that its PDF would leave out or print wrongly, because an issued invoice can no longer be
 * corrected. It looks at the same text as resources/views/pdf/invoice.blade.php prints.
 */
class UnprintableText
{
    private const LONGEST_EXAMPLE = 30;

    public function __construct(private readonly InvoicePdf $invoicePdf) {}

    /**
     * @return list<array{field: string, message: string}>
     */
    public function handle(SalesDocument $draft, Company $company): array
    {
        $places = $this->places($draft, $company);
        $characters = $this->invoicePdf->unprintableCharacters(implode('', array_column($places, 'text')));
        if ($characters === []) {
            return [];
        }

        $unprintable = '/['.implode('', array_map(fn (string $character): string => preg_quote($character, '/'), $characters)).']+/u';
        $found = [];
        foreach ($places as ['field' => $field, 'label' => $label, 'text' => $text]) {
            if (preg_match($unprintable, $text, $match) === 1) {
                $example = Str::limit($match[0], self::LONGEST_EXAMPLE, '…');
                $found[] = ['field' => $field, 'message' => "{$label}: “{$example}”"];
            }
        }

        return $found;
    }

    /**
     * @return list<array{field: string, label: string, text: string}>
     */
    private function places(SalesDocument $draft, Company $company): array
    {
        return [
            ...$this->ofParty('company', 'your company', $company->only(IssueInvoice::COMPANY_DETAILS)),
            ...($draft->customer === null
                ? []
                : $this->ofParty('customer', 'the customer', $draft->customer->only(IssueInvoice::CUSTOMER_DETAILS))),
            $this->place('payment_terms', 'Payment terms', $draft->payment_terms),
            $this->place('notes', 'Notes', $draft->notes),
            ...$this->ofLines($draft),
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @return list<array{field: string, label: string, text: string}>
     */
    private function ofParty(string $prefix, string $owner, array $details): array
    {
        $party = $this->invoicePdf->party($details);

        return [
            $this->place("{$prefix}.name", "Name of {$owner}", $party['name']),
            $this->place("{$prefix}.address", "Address of {$owner}", implode(' ', $party['address'])),
            $this->place("{$prefix}.details", "Contact details of {$owner}", implode(' ', $party['details'])),
        ];
    }

    /**
     * @return list<array{field: string, label: string, text: string}>
     */
    private function ofLines(SalesDocument $draft): array
    {
        $places = [];
        foreach ($draft->lines->values() as $index => $line) {
            $label = 'Line '.($index + 1);
            $places[] = $this->place("lines.{$index}.description", "{$label}, description", $line->description);
            $places[] = $this->place("lines.{$index}.tax_name", "{$label}, tax rate", $line->tax_name);
            $places[] = $this->place("lines.{$index}.tax_exemption_reason", "{$label}, reason for the exemption", $line->tax_exemption_reason);
        }

        return $places;
    }

    /**
     * @return array{field: string, label: string, text: string}
     */
    private function place(string $field, string $label, ?string $text): array
    {
        return ['field' => $field, 'label' => $label, 'text' => $text ?? ''];
    }
}

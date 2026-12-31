<?php

namespace App\Invoicing;

use App\Enums\DocumentType;
use App\Models\DocumentSequence;
use App\Tenancy\CurrentCompany;
use LogicException;

/**
 * Gives each new document of a type the next number of the company. Call it in a transaction, so that a document that
 * fails leaves no gap.
 */
class DocumentNumbers
{
    private const NUMBER_FORMAT = '%s-%06d';

    // Short enough for our column, which holds 50 characters.
    private const PREFIX_PATTERN = '/\A[A-Za-z0-9-]{1,20}\z/';

    public function __construct(private readonly CurrentCompany $currentCompany) {}

    public function take(DocumentType $type): string
    {
        $this->addMissingSequence($type);
        $sequence = DocumentSequence::query()
            ->where('document_type', $type)
            ->lockForUpdate()
            ->firstOrFail();

        $number = $sequence->next_number;
        $sequence->forceFill(['next_number' => $number + 1])->save();

        return sprintf(self::NUMBER_FORMAT, $this->prefix($type), $number);
    }

    private function prefix(DocumentType $type): string
    {
        $prefixes = [
            DocumentType::Invoice->value => $this->configured('number_prefix', 'INVOICE_NUMBER_PREFIX'),
            DocumentType::CreditNote->value => $this->configured('credit_note_number_prefix', 'CREDIT_NOTE_NUMBER_PREFIX'),
            DocumentType::DebitNote->value => $this->configured('debit_note_number_prefix', 'DEBIT_NOTE_NUMBER_PREFIX'),
        ];
        // The database ignores capitals when it compares numbers.
        if (count(array_unique(array_map(strtolower(...), $prefixes))) !== count($prefixes)) {
            throw new LogicException('INVOICE_NUMBER_PREFIX, CREDIT_NOTE_NUMBER_PREFIX and DEBIT_NOTE_NUMBER_PREFIX must differ.');
        }

        return $prefixes[$type->value];
    }

    private function configured(string $setting, string $variable): string
    {
        $prefix = config("invoicing.{$setting}");
        if (! is_string($prefix) || preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new LogicException("{$variable} must be 1 to 20 letters, digits or hyphens.");
        }

        return $prefix;
    }

    /**
     * Added before it is locked, because locking a row that is missing would block the first documents of other
     * companies. Not added again, because that locks the row for reading, and then two requests that both go on to
     * change it wait for each other.
     */
    private function addMissingSequence(DocumentType $type): void
    {
        if (DocumentSequence::query()->where('document_type', $type)->exists()) {
            return;
        }

        // "OrIgnore", because another request could have added it since.
        DocumentSequence::query()->insertOrIgnore([
            'id' => (new DocumentSequence)->newUniqueId(),
            'company_id' => $this->currentCompany->get()->id,
            'document_type' => $type->value,
            'next_number' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

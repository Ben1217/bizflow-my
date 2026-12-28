<?php

namespace App\MyInvois;

/**
 * What LHDN did with a document.
 */
readonly class Answer
{
    /**
     * @param  list<array{code: string|null, message: string}>  $errors
     */
    private function __construct(
        public AnswerKind $kind,
        public ?string $submissionUid = null,
        public ?string $documentUuid = null,
        public array $errors = [],
        public int $retryAfter = 0,
    ) {}

    public static function accepted(?string $submissionUid, string $documentUuid): self
    {
        return new self(AnswerKind::Accepted, submissionUid: $submissionUid, documentUuid: $documentUuid);
    }

    /**
     * @param  list<array{code: string|null, message: string}>  $errors
     */
    public static function rejected(array $errors): self
    {
        return new self(AnswerKind::Rejected, errors: $errors);
    }

    /**
     * Refused by the app itself, because LHDN would not take it.
     */
    public static function tooLarge(): self
    {
        return self::rejected([[
            'code' => null, 'message' => 'The app did not send this invoice, because it is larger than the 300 KB that LHDN accepts.',
        ]]);
    }

    public static function notTaken(int $retryAfter): self
    {
        return new self(AnswerKind::NotTaken, retryAfter: $retryAfter);
    }

    public static function tokenRefused(): self
    {
        return new self(AnswerKind::TokenRefused);
    }

    public static function unknown(int $retryAfter = 0): self
    {
        return new self(AnswerKind::Unknown, retryAfter: $retryAfter);
    }

    public static function notFound(): self
    {
        return new self(AnswerKind::NotFound);
    }
}

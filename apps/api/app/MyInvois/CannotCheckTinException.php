<?php

namespace App\MyInvois;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The TIN of a customer was not checked, and its status stays as it was. The message is written for the user, and never
 * holds the TIN or the ID.
 */
class CannotCheckTinException extends RuntimeException
{
    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(string $message, private readonly int $status, private readonly array $headers = [])
    {
        parent::__construct($message);
    }

    public static function incomplete(): self
    {
        return new self('Add the TIN, the ID type and the ID value of this customer first.', Response::HTTP_CONFLICT);
    }

    public static function generalPublic(): self
    {
        return new self('LHDN does not check the TIN of the general public.', Response::HTTP_CONFLICT);
    }

    public static function generalTin(): self
    {
        return new self('This is a General TIN, which many buyers share, so LHDN cannot check it.', Response::HTTP_CONFLICT);
    }

    public static function notConnected(): self
    {
        return new self('Connect this company to MyInvois first.', Response::HTTP_CONFLICT);
    }

    public static function loginRefused(): self
    {
        return new self('LHDN refused the login details of this company. Replace them in the MyInvois connection, and then check again.', Response::HTTP_CONFLICT);
    }

    public static function unavailable(): self
    {
        return new self('LHDN gave no clear answer about the TIN. Try again later.', Response::HTTP_BAD_GATEWAY);
    }

    public static function tooMany(int $retryAfter): self
    {
        return new self(
            "Too many TIN checks. Try again in {$retryAfter} seconds.",
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $retryAfter],
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->status, $this->headers);
    }

    // It is part of normal use, so it does not belong in the error log.
    public function report(): bool
    {
        return true;
    }
}

<?php

namespace App\Models;

use App\Enums\SubmissionProblem;
use App\Enums\SubmissionStatus;
use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One attempt to get an invoice to LHDN. SubmitToMyInvois writes it, and CheckValidation once LHDN accepted it.
 *
 * @property SubmissionStatus $status
 * @property Carbon $issued_at the moment of issue in the document
 * @property Carbon|null $sent_at set while LHDN may have it without our knowing
 * @property Carbon|null $locked_until
 * @property Carbon|null $retry_at
 * @property SubmissionProblem|null $problem
 * @property Carbon|null $answered_at
 * @property Carbon|null $validated_at
 * @property list<array{code: string|null, message: string}>|null $errors
 */
class MyInvoisSubmission extends Model
{
    use BelongsToCompany, HasUlids;

    // Laravel would call it my_invois_submissions.
    protected $table = 'myinvois_submissions';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubmissionStatus::class,
            'issued_at' => 'datetime',
            'sent_at' => 'datetime',
            'locked_until' => 'datetime',
            'retry_at' => 'datetime',
            'problem' => SubmissionProblem::class,
            'answered_at' => 'datetime',
            'validated_at' => 'datetime',
            'errors' => 'encrypted:array',
        ];
    }
}

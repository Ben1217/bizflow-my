<?php

namespace App\Console\Commands;

use App\Actions\EncryptCompanyDetails;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * It prints only counts, row IDs and kinds of errors. The values are TINs and MyKad numbers, and the message of a
 * failed query has them in it.
 */
#[Signature('company-details:encrypt
    {--database= : The name of the database that you mean, or nothing happens}
    {--undo : Decrypt the values again}
    {--verify : Only check that every value can be read}
    {--against= : With --verify, another database on the same server that must say the same}')]
#[Description('Encrypt the TIN, registration number and saved details of companies')]
class EncryptCompanyDetailsCommand extends Command
{
    private const DATABASE_NAME = '/\A[A-Za-z0-9_]+\z/';

    public function handle(EncryptCompanyDetails $details): int
    {
        try {
            $refusal = $this->refusal();
            if ($refusal !== null) {
                $this->error("Stopped: {$refusal}");

                return self::FAILURE;
            }

            return match (true) {
                $this->option('verify') => $this->verify($details),
                $this->option('undo') => $this->report($details->undo(), 'decrypted'),
                default => $this->report($details->encrypt(), 'encrypted'),
            };
        } catch (Throwable $exception) {
            // Not thrown on, because Laravel would log and print its message.
            $place = $details->position === null ? '' : " at {$details->position}";
            $this->error(class_basename($exception).$place.'. Nothing was changed.');

            return self::FAILURE;
        }
    }

    private function refusal(): ?string
    {
        // Asked from the server, because the settings may say something else.
        $connected = DB::selectOne('select database() as name')->name;
        $against = $this->option('against');

        return match (true) {
            ! is_string($this->option('database')) => 'name the database with --database.',
            $this->option('database') !== $connected => "this is connected to {$connected}, not to {$this->option('database')}.",
            $this->option('undo') && $this->option('verify') => 'choose --undo or --verify, not both.',
            $against === null => null,
            ! $this->option('verify') => '--against only works with --verify.',
            preg_match(self::DATABASE_NAME, $against) !== 1 => '--against is not the name of a database.',
            $against === $connected => '--against needs another database.',
            default => null,
        };
    }

    /**
     * @param  array<string, array{changed: int, unchanged: int, empty: int}>  $counts
     */
    private function report(array $counts, string $done): int
    {
        foreach ($counts as $column => ['changed' => $changed, 'unchanged' => $unchanged, 'empty' => $empty]) {
            $this->line("{$column}: {$changed} {$done}, {$unchanged} already done, {$empty} empty");
        }

        return self::SUCCESS;
    }

    private function verify(EncryptCompanyDetails $details): int
    {
        foreach ($details->count() as $column => ['encrypted' => $encrypted, 'plain' => $plain, 'empty' => $empty]) {
            $this->line("{$column}: {$encrypted} encrypted and readable, {$plain} plain, {$empty} empty");
        }

        $against = $this->option('against');
        if ($against === null) {
            return self::SUCCESS;
        }

        $values = $details->read();
        $differences = EncryptCompanyDetails::differences($values, $details->read($against));
        foreach ($differences as $position) {
            $this->error("Not the same: {$position}");
        }
        $this->line('Compared with '.$against.': '.count($values).' values, '.count($differences).' not the same');

        return $differences === [] ? self::SUCCESS : self::FAILURE;
    }
}

<?php

namespace App\Actions;

use Closure;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Encrypts the details of older companies and invoices, checks them, and takes it back. It works on the raw columns of
 * all companies at once, so that nothing else in a row changes, not even updated_at.
 */
class EncryptCompanyDetails
{
    private const COLUMNS = [
        'companies' => ['tin', 'registration_number'],
        'sales_documents' => ['company_snapshot'],
    ];

    private const ROWS_AT_ONCE = 200;

    /**
     * The value that is being worked on, by its table, row and column, for a message without the value itself.
     */
    public ?string $position = null;

    /**
     * All of it or nothing.
     *
     * @return array<string, array{changed: int, unchanged: int, empty: int}> by column
     */
    public function encrypt(): array
    {
        return $this->rewriteAll(isWanted: Encrypter::appearsEncrypted(...), rewrite: Crypt::encryptString(...));
    }

    /**
     * All of it or nothing.
     *
     * @return array<string, array{changed: int, unchanged: int, empty: int}> by column
     */
    public function undo(): array
    {
        return $this->rewriteAll(
            isWanted: fn (string $value): bool => ! Encrypter::appearsEncrypted($value),
            rewrite: Crypt::decryptString(...),
        );
    }

    /**
     * @return array<string, array{encrypted: int, plain: int, empty: int}> by column
     */
    public function count(): array
    {
        $counts = [];
        $this->eachValue(null, function (string $table, string $id, string $column, ?string $value) use (&$counts): void {
            $this->reveal($value);
            $kind = match (true) {
                $value === null => 'empty',
                Encrypter::appearsEncrypted($value) => 'encrypted',
                default => 'plain',
            };
            $counts["{$table}.{$column}"] ??= ['encrypted' => 0, 'plain' => 0, 'empty' => 0];
            $counts["{$table}.{$column}"][$kind]++;
        });

        return $counts;
    }

    /**
     * @param  string|null  $database  another database on the same server, or null for the one of the app
     * @return array<string, string|null> what each value says, by its position
     */
    public function read(?string $database = null): array
    {
        $values = [];
        $this->eachValue($database, function (string $table, string $id, string $column, ?string $value) use (&$values): void {
            $values["{$table} {$id} {$column}"] = $this->reveal($value);
        });

        return $values;
    }

    /**
     * @param  array<string, string|null>  $values
     * @param  array<string, string|null>  $others
     * @return list<string> the positions where they are not exactly the same, or that only one of them has
     */
    public static function differences(array $values, array $others): array
    {
        $positions = array_keys($values + $others);
        sort($positions);

        return array_values(array_filter($positions, fn (string $position): bool => ! array_key_exists($position, $values)
            || ! array_key_exists($position, $others)
            || $values[$position] !== $others[$position]));
    }

    /**
     * @param  Closure(string): bool  $isWanted  whether a value is already as it should be
     * @param  Closure(string): string  $rewrite
     * @return array<string, array{changed: int, unchanged: int, empty: int}>
     */
    private function rewriteAll(Closure $isWanted, Closure $rewrite): array
    {
        return DB::transaction(function () use ($isWanted, $rewrite): array {
            $counts = [];
            $this->eachValue(null, function (string $table, string $id, string $column, ?string $value) use ($isWanted, $rewrite, &$counts): void {
                $plain = $this->reveal($value);
                $kind = match (true) {
                    $value === null => 'empty',
                    $isWanted($value) => 'unchanged',
                    default => 'changed',
                };
                if ($value !== null && $kind === 'changed') {
                    DB::table($table)->where('id', $id)->update([$column => $rewrite($value)]);
                    $this->refuseUnlessSaved($table, $id, $column, $isWanted, $plain);
                }
                $counts["{$table}.{$column}"] ??= ['changed' => 0, 'unchanged' => 0, 'empty' => 0];
                $counts["{$table}.{$column}"][$kind]++;
            }, isLocked: true);

            return $counts;
        });
    }

    /**
     * @param  Closure(string): bool  $isWanted
     */
    private function refuseUnlessSaved(string $table, string $id, string $column, Closure $isWanted, ?string $plain): void
    {
        $saved = DB::table($table)->where('id', $id)->value($column);
        if (! is_string($saved) || ! $isWanted($saved) || $this->reveal($saved) !== $plain) {
            throw new UnexpectedValueException('A value reads differently after it was written.');
        }
    }

    /**
     * An encrypted value that the key of the app cannot open throws an exception.
     */
    private function reveal(?string $value): ?string
    {
        return Encrypter::appearsEncrypted($value) ? Crypt::decryptString((string) $value) : $value;
    }

    /**
     * @param  Closure(string, string, string, string|null): void  $visit  gets the table, the ID, the column and the raw value
     */
    private function eachValue(?string $database, Closure $visit, bool $isLocked = false): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $this->position = $table;
            $query = DB::table($database === null ? $table : "{$database}.{$table}")->select(['id', ...$columns]);
            if ($isLocked) {
                $query->lockForUpdate();
            }
            foreach ($query->lazyById(self::ROWS_AT_ONCE) as $row) {
                foreach ($columns as $column) {
                    $this->position = "{$table} {$row->id} {$column}";
                    $visit($table, $row->id, $column, $row->{$column});
                }
            }
        }
        $this->position = null;
    }
}

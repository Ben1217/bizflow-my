<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Closes the query methods that skip CompanyScope or accept another company's ID.
 *
 * Methods that already respect the scope are left alone. BelongsToCompany lists what stays unprotected.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class CompanyBuilder extends Builder
{
    // Laravel passes these straight to the database, so the rows are checked first.
    private const INSERTS = ['insert', 'insertgetid', 'insertorignore', 'insertorignorereturning'];

    // These have no condition or rows that could be checked.
    private const UNSAFE = ['truncate', 'updateorinsert', 'insertusing', 'insertorignoreusing'];

    /**
     * @param  string  $method
     * @param  array<int, mixed>  $parameters
     */
    public function __call($method, $parameters): mixed
    {
        $name = strtolower($method);

        if (in_array($name, self::UNSAFE, true)) {
            throw new UnsafeCompanyQueryException($method);
        }

        if (in_array($name, self::INSERTS, true)) {
            $this->refuseRowsOfOtherCompanies(Arr::wrap($parameters[0] ?? []));
        }

        return parent::__call($method, $parameters);
    }

    /**
     * Refused, because MySQL updates whichever row has the same unique key, also one of another company.
     *
     * @param  array<array-key, mixed>  $values
     * @param  array<int, string>|string  $uniqueBy
     * @param  array<array-key, mixed>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        throw new UnsafeCompanyQueryException('upsert');
    }

    /**
     * Laravel applies no scopes here at all. Only the company is added, so soft-deleted records are still included.
     */
    public function forceDelete(): int
    {
        return (clone $this)->withoutGlobalScopesExcept([CompanyScope::class])->toBase()->delete();
    }

    /**
     * Every bulk update, increment and decrement passes its values through here.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function addUpdatedAtColumn(array $values): array
    {
        foreach ($values as $column => $value) {
            // MySQL ignores capitals in column names and accepts "table.column".
            if (Str::lower(Str::afterLast($column, '.')) === 'company_id') {
                $this->refuseOtherCompany($value);
            }
        }

        return parent::addUpdatedAtColumn($values);
    }

    /**
     * Laravel does not put brackets around raw conditions, so an "or" inside one would escape the scope.
     *
     * @param  array<int, array<string, mixed>>  $whereSlice
     */
    protected function groupWhereSliceForScope(QueryBuilder $query, $whereSlice): void
    {
        if (collect($whereSlice)->contains('type', 'raw')) {
            $query->wheres[] = $this->createNestedWhere($whereSlice);

            return;
        }

        parent::groupWhereSliceForScope($query, $whereSlice);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function refuseRowsOfOtherCompanies(array $values): void
    {
        $rows = is_array(Arr::first($values)) ? $values : [$values];

        foreach (array_filter($rows) as $row) {
            $this->refuseOtherCompany($row['company_id'] ?? null);
        }
    }

    private function refuseOtherCompany(mixed $companyId): void
    {
        if ($companyId !== app(CurrentCompany::class)->get()->id) {
            throw new WrongCompanyException;
        }
    }
}

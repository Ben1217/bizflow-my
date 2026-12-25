<?php

namespace App\Tenancy;

use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Keeps a model inside the current company. Every model with a company_id column uses it.
 *
 * It protects queries and records of the model only. These need their own company condition:
 * - DB::table(), toBase(), getQuery() and raw SQL, which never see the model
 * - tables added with join() or union(), because only the model's own table is limited
 * - "exists" and "unique" validation rules, which query the table directly
 * - withoutGlobalScopes(), which removes the limit on purpose
 * A queued job also restores its models without a limit, so it must set the current company itself.
 *
 * @phpstan-require-extends Model
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);

        // Saving or deleting a loaded record skips global scopes, so it is checked here, before other events run.
        static::saving(function (Model $model): void {
            if (! $model->exists && $model->getAttribute('company_id') === null) {
                $model->setAttribute('company_id', app(CurrentCompany::class)->get()->id);
            }

            self::refuseOtherCompany($model);
        });

        static::deleting(self::refuseOtherCompany(...));
    }

    /**
     * @param  QueryBuilder  $query
     * @return CompanyBuilder<static>
     */
    public function newEloquentBuilder($query): CompanyBuilder
    {
        /** @var CompanyBuilder<static> $builder */
        $builder = new CompanyBuilder($query);

        return $builder;
    }

    /**
     * Every update and delete of a loaded record comes through here, also those that fire no "saving" event.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        self::refuseOtherCompany($this);
        parent::setKeysForSaveQuery($query);

        return $this->limitToCurrentCompany($query);
    }

    /**
     * Used by fresh() and refresh(), which skip global scopes.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query)
    {
        parent::setKeysForSelectQuery($query);

        return $this->limitToCurrentCompany($query);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    private function limitToCurrentCompany(Builder $query): Builder
    {
        return $query->where('company_id', app(CurrentCompany::class)->get()->id);
    }

    private static function refuseOtherCompany(Model $model): void
    {
        $companyId = app(CurrentCompany::class)->get()->id;
        $isForeign = $model->getAttribute('company_id') !== $companyId
            || ($model->exists && $model->getOriginal('company_id') !== $companyId);

        if ($isForeign) {
            throw new WrongCompanyException;
        }
    }
}

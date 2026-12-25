<?php

namespace App\Tenancy;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Keeps a model inside the current company. Every model with a company_id column uses it.
 *
 * @phpstan-require-extends Model
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);

        // Saving or deleting a loaded record skips global scopes, so these events check it instead.
        static::saving(function (Model $model): void {
            if (! $model->exists && $model->getAttribute('company_id') === null) {
                $model->setAttribute('company_id', app(CurrentCompany::class)->get()->id);
            }

            self::refuseOtherCompany($model);
        });

        static::deleting(self::refuseOtherCompany(...));
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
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

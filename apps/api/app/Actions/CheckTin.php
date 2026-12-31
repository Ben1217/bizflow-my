<?php

namespace App\Actions;

use App\Enums\TinStatus;
use App\Models\Customer;
use App\Models\MyInvoisConnection;
use App\MyInvois\AccessTokens;
use App\MyInvois\CannotCheckTinException;
use App\MyInvois\GeneralTin;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\MyInvoisUnavailableException;
use App\MyInvois\RedisUnavailableException;
use App\MyInvois\TaxpayerService;
use App\MyInvois\TinAdvice;
use App\MyInvois\TinAnswer;
use App\MyInvois\TinCheckLimit;
use App\MyInvois\TooManyChecksException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RedisException;

/**
 * Asks LHDN whether the TIN of a customer belongs to its ID. Only a clear answer changes the status.
 */
class CheckTin
{
    public function __construct(
        private readonly AccessTokens $accessTokens,
        private readonly TaxpayerService $taxpayerService,
        private readonly TinCheckLimit $limit,
    ) {}

    /**
     * Why LHDN cannot be asked, in words for the user, or null when it can.
     */
    public static function whyNot(Customer $customer): ?string
    {
        $obstacle = self::obstacle($customer)
            ?? (MyInvoisConnection::query()->exists() ? null : CannotCheckTinException::notConnected());

        return $obstacle?->getMessage();
    }

    /**
     * @return Customer as it is now, which may have other details than before
     *
     * @throws CannotCheckTinException
     * @throws RedisUnavailableException
     * @throws ValidationException
     */
    public function handle(Customer $customer): Customer
    {
        $obstacle = self::obstacle($customer);
        if ($obstacle !== null) {
            throw $obstacle;
        }
        $connection = MyInvoisConnection::query()->first() ?? throw CannotCheckTinException::notConnected();

        return match ($this->ask($connection, $customer)) {
            TinAnswer::Match => $this->save($customer, TinStatus::Valid),
            TinAnswer::NoMatch => $this->save($customer, TinStatus::Invalid),
            TinAnswer::WrongFormat => throw ValidationException::withMessages(['tin' => TinAdvice::aboutFormat($customer)]),
            TinAnswer::TokenRefused, TinAnswer::Unknown => throw CannotCheckTinException::unavailable(),
        };
    }

    private static function obstacle(Customer $customer): ?CannotCheckTinException
    {
        return match (true) {
            $customer->is_general_public => CannotCheckTinException::generalPublic(),
            blank($customer->tin), $customer->id_type === null, blank($customer->id_value) => CannotCheckTinException::incomplete(),
            GeneralTin::tryFrom($customer->tin) !== null => CannotCheckTinException::generalTin(),
            default => null,
        };
    }

    private function ask(MyInvoisConnection $connection, Customer $customer): TinAnswer
    {
        try {
            $answer = $this->askOnce($connection, $customer);
            if ($answer !== TinAnswer::TokenRefused) {
                return $answer;
            }

            // LHDN can end a token early, and a new one is then enough.
            $this->accessTokens->forget($connection);

            return $this->askOnce($connection, $customer);
        } catch (LoginRefusedException) {
            throw CannotCheckTinException::loginRefused();
        } catch (MyInvoisUnavailableException) {
            throw CannotCheckTinException::unavailable();
        } catch (TooManyChecksException $exception) {
            throw CannotCheckTinException::tooMany($exception->retryAfter);
        } catch (RedisException $exception) {
            // It has the login token and the limit, and without the limit LHDN must not be asked.
            report($exception);

            throw RedisUnavailableException::tinNotChecked();
        }
    }

    private function askOnce(MyInvoisConnection $connection, Customer $customer): TinAnswer
    {
        // Before the login, which LHDN limits too.
        $this->limit->take($connection);
        $token = $this->accessTokens->of($connection);

        try {
            return $this->taxpayerService->check(
                $token, (string) $customer->tin, (string) $customer->id_type?->value, (string) $customer->id_value,
            );
        } catch (TooManyChecksException $exception) {
            $this->limit->pause($connection, $exception->retryAfter);

            throw $exception;
        }
    }

    /**
     * The customer may have been changed while LHDN took its time, and then the answer is about other details.
     */
    private function save(Customer $asked, TinStatus $status): Customer
    {
        return DB::transaction(function () use ($asked, $status): Customer {
            $customer = Customer::query()->lockForUpdate()->findOrFail($asked->id);
            if ($customer->only(Customer::TIN_DETAILS) === $asked->only(Customer::TIN_DETAILS)) {
                $customer->forceFill(['tin_status' => $status, 'tin_checked_at' => now()])->save();
            }

            return $customer;
        });
    }
}

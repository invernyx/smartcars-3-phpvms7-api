<?php

namespace Modules\SmartCARS3phpVMS7Api\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Models\Airline;
use App\Models\Airport;
use App\Models\Enums\UserState;
use App\Models\User;
use App\Models\UserField;
use App\Services\UserService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Modules\SmartCARS3phpVMS7Api\Http\Middleware\SCSigned;
use Modules\SmartCARS3phpVMS7Api\Support\FailureLog;
use Modules\SmartCARS3phpVMS7Api\Support\PilotState;
use Modules\SmartCARS3phpVMS7Api\Support\RegisterInput;
use Modules\SmartCARS3phpVMS7Api\Support\RegisterRules;
use Modules\SmartCARS3phpVMS7Api\Support\ScSettings;
use Modules\SmartCARS3phpVMS7Api\Support\TokenInput;

/**
 * Creates the pilot of a smartCARS account that joins this VA from smartCARS. The route accepts
 * only a request smartCARS signed for this site (SCSigned), carrying the email smartCARS proved
 * and the account's name; the airline, the home airport and the state are the site's own, as on
 * its registration page. The answer hands the new pilot's API key to smartCARS, which swaps it
 * for a revocable token. An address that a pilot row still holds, soft-deleted or not, is never
 * answered with a key.
 */
class SmartcarsRegisterController extends Controller
{
    private const PASSWORD_RANDOM_BYTES = 32;

    private const SETTING_HOME_HUBS_ONLY = 'pilots.home_hubs_only';

    private const UNAVAILABLE_AIRLINE = 'airline';
    private const UNAVAILABLE_HOME_AIRPORT = 'home_airport';
    private const UNAVAILABLE_REQUIRED_FIELDS = 'required_fields';
    private const UNAVAILABLE_BUSY = 'busy';
    private const UNAVAILABLE_LOCK = 'lock';
    private const UNAVAILABLE_ERROR = 'error';
    private const UNAVAILABLE_STATE = 'state';
    private const UNAVAILABLE_API_KEY = 'api_key';

    private const STATUS_PENDING = 'pending';

    public function register(Request $request)
    {
        // The capability header only advertises: a request signed while registration was open still
        // arrives after it closed.
        $refusal = ScSettings::registrationRefusal();
        // The limits and the lock below live in the site's cache: on one that keeps nothing they
        // would all pass, so no pilot is created there, whatever the settings say.
        if ($refusal === RegisterRules::REFUSAL_CACHE) {
            return self::unavailable(RegisterRules::REFUSAL_CACHE);
        }
        if ($refusal !== null) {
            return PilotState::refusalResponse('This VA does not take registrations from smartCARS', 'registration_closed', JsonResponse::HTTP_FORBIDDEN);
        }

        $body = $request->attributes->get(SCSigned::BODY_ATTRIBUTE);
        $input = is_array($body) && TokenInput::isReadAsSent($body, $request->getContent()) ? RegisterInput::parse($body) : null;
        if ($input === null) {
            return PilotState::refusalResponse('Invalid request', 'invalid_request', JsonResponse::HTTP_BAD_REQUEST);
        }

        // Both limits answer before any address is looked up: past either, a request learns
        // nothing about who has a pilot here.
        if (
            RateLimiter::tooManyAttempts(RegisterRules::LIMITER_KEY, RegisterRules::MAX_PILOTS_PER_HOUR)
            || RateLimiter::tooManyAttempts(RegisterRules::REGISTERED_LIMITER_KEY, RegisterRules::MAX_REGISTERED_ANSWERS_PER_HOUR)
        ) {
            return self::tooManyRegistrations();
        }

        $airlineId = self::airlineId();
        if ($airlineId === null) {
            return self::unavailable(self::UNAVAILABLE_AIRLINE);
        }
        $homeAirportId = self::homeAirportId();
        if ($homeAirportId === null) {
            return self::unavailable(self::UNAVAILABLE_HOME_AIRPORT);
        }
        if (self::hasRequiredRegistrationField()) {
            return self::unavailable(self::UNAVAILABLE_REQUIRED_FIELDS);
        }

        return self::oneAtATime(fn (): JsonResponse => self::createPilot($input, $airlineId, $homeAirportId));
    }

    private static function airlineId(): ?int
    {
        try {
            $icao = ScSettings::registerAirlineIcao();
        } catch (\Throwable $e) {
            // A setting that cannot be read is not an empty one: the pilot would join another airline.
            return null;
        }
        $ids = Airline::query()
            // The configured one too, as the registration page lists only active airlines.
            ->where('active', true)
            ->when($icao !== '', fn ($query) => $query->where('icao', $icao))
            ->limit(2)
            ->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    private static function homeAirportId(): ?string
    {
        try {
            $icao = ScSettings::registerHomeAirportIcao();
            // A setting that does not exist is off, as phpVMS reads it.
            $isHubRequired = $icao === '' || (bool) ScSettings::readUncached(self::SETTING_HOME_HUBS_ONLY, false);
        } catch (\Throwable $e) {
            return null;
        }
        $ids = Airport::query()
            ->when($icao !== '', fn ($query) => $query->where('id', $icao))
            ->when($isHubRequired, fn ($query) => $query->where('hub', true))
            ->limit(2)
            ->pluck('id');

        return $ids->count() === 1 ? (string) $ids->first() : null;
    }

    /**
     * The registration page refuses a pilot who leaves such a field empty, and smartCARS has no
     * value to give for it.
     */
    private static function hasRequiredRegistrationField(): bool
    {
        return UserField::query()->where([
            'show_on_registration' => true,
            'required'             => true,
            'internal'             => false,
            'active'               => true,
        ])->exists();
    }

    /**
     * phpVMS numbers a new pilot from the highest pilot ID, so two creations at once would take the
     * same one (RegisterRules::LOCK_KEY).
     */
    private static function oneAtATime(callable $create): JsonResponse
    {
        $answer = null;
        $isLocked = false;
        try {
            Cache::lock(RegisterRules::LOCK_KEY, RegisterRules::LOCK_SECONDS)->block(
                RegisterRules::LOCK_WAIT_SECONDS,
                function () use (&$answer, &$isLocked, $create): void {
                    $isLocked = true;
                    $answer = $create();
                }
            );
        } catch (LockTimeoutException $e) {
            return self::unavailable(self::UNAVAILABLE_BUSY, 'Another registration from smartCARS is in progress, try again in a moment');
        } catch (\Throwable $e) {
            if (!$isLocked) {
                return self::unavailable(self::UNAVAILABLE_LOCK);
            }
            if ($answer === null) {
                return self::unavailable(self::UNAVAILABLE_ERROR.' '.FailureLog::describe($e));
            }
            // Only the release failed, and the lock ends by itself: the pilot exists by now, and
            // smartCARS must get the answer that says so.
            Log::warning('smartCARS registration lock not released: '.get_class($e));
        }

        return $answer;
    }

    private static function createPilot(array $input, int $airlineId, string $homeAirportId): JsonResponse
    {
        try {
            if (self::isEmailRegistered($input['email'])) {
                return self::emailRegistered();
            }
            // Counted before the pilot exists, on the count this very call gave: should the lock
            // end early, requests arriving together still cannot all pass a limit read earlier.
            if (RateLimiter::hit(RegisterRules::LIMITER_KEY, RegisterRules::LIMITER_DECAY_SECONDS) > RegisterRules::MAX_PILOTS_PER_HOUR) {
                return self::tooManyRegistrations();
            }
        } catch (\Throwable $e) {
            return self::failed($e);
        }

        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                // In a transaction: the pilot is kept only when everything createUser does went
                // through, the site's own email to the pilot included, so a failure leaves
                // nothing to link later.
                $user = DB::transaction(fn () => app(UserService::class)->createUser([
                    'name'            => $input['name'],
                    'email'           => $input['email'],
                    // Nobody knows it: the pilot signs in through smartCARS, or sets one with the
                    // site's password reset.
                    'password'        => Hash::make(bin2hex(random_bytes(self::PASSWORD_RANDOM_BYTES))),
                    'airline_id'      => $airlineId,
                    'home_airport_id' => $homeAirportId,
                ]));
                break;
            } catch (\Throwable $e) {
                $answer = self::afterFailedCreation($e, $input['email'], $attempt);
                if ($answer !== null) {
                    return $answer;
                }
            }
        }

        return self::created($user);
    }

    /**
     * Null to try the creation again (RegisterRules::afterFailedCreation).
     */
    private static function afterFailedCreation(\Throwable $e, string $email, int $attempt): ?JsonResponse
    {
        try {
            $outcome = RegisterRules::afterFailedCreation(FailureLog::sqlStateOf($e), self::isEmailRegistered($email), $attempt);
            if ($outcome === RegisterRules::OUTCOME_REGISTERED) {
                return self::emailRegistered();
            }
        } catch (\Throwable $again) {
            return self::failed($again);
        }

        return $outcome === RegisterRules::OUTCOME_RETRY ? null : self::failed($e);
    }

    private static function isEmailRegistered(string $email): bool
    {
        // The input is lowercase; the column's own comparison keeps case on some databases.
        return User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists();
    }

    private static function created(User $user): JsonResponse
    {
        $apiKey = $user->api_key;
        if (!is_string($apiKey) || $apiKey === '') {
            return self::unavailable(self::UNAVAILABLE_API_KEY);
        }

        return match ($user->state) {
            UserState::ACTIVE  => response()->json(
                ['pilotId' => $user->id, 'token' => $apiKey],
                JsonResponse::HTTP_CREATED
            ),
            UserState::PENDING => response()->json(
                ['pilotId' => $user->id, 'status' => self::STATUS_PENDING, 'token' => $apiKey],
                JsonResponse::HTTP_ACCEPTED
            ),
            default            => self::unavailable(self::UNAVAILABLE_STATE),
        };
    }

    private static function failed(\Throwable $e): JsonResponse
    {
        // Answered here, with the class and the SQLSTATE only: left to the site's handler, a query
        // or mail exception would be logged with the email, the name and the password hash in its
        // message.
        Log::error('smartCARS registration failed: '.FailureLog::describe($e));

        return PilotState::refusalResponse('The registration failed', 'registration_failed', JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
    }

    private static function emailRegistered(): JsonResponse
    {
        if (RateLimiter::hit(RegisterRules::REGISTERED_LIMITER_KEY, RegisterRules::LIMITER_DECAY_SECONDS) > RegisterRules::MAX_REGISTERED_ANSWERS_PER_HOUR) {
            return self::tooManyRegistrations();
        }

        return PilotState::refusalResponse('This email already has a pilot account at this VA', 'email_registered', JsonResponse::HTTP_CONFLICT);
    }

    private static function tooManyRegistrations(): JsonResponse
    {
        return PilotState::refusalResponse('Too many registrations from smartCARS, try again later', 'too_many_registrations', JsonResponse::HTTP_TOO_MANY_REQUESTS);
    }

    private static function unavailable(string $reason, string $message = 'This VA cannot take registrations from smartCARS as it is set up'): JsonResponse
    {
        Log::warning('smartCARS registration unavailable: '.$reason);

        return PilotState::refusalResponse($message, 'registration_unavailable', JsonResponse::HTTP_FORBIDDEN);
    }
}

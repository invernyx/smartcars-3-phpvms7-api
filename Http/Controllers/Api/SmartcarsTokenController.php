<?php

namespace Modules\SmartCARS3phpVMS7Api\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\SmartCARS3phpVMS7Api\Http\Middleware\SCSigned;
use Modules\SmartCARS3phpVMS7Api\Support\FailureLog;
use Modules\SmartCARS3phpVMS7Api\Support\PilotState;
use Modules\SmartCARS3phpVMS7Api\Support\ScSettings;
use Modules\SmartCARS3phpVMS7Api\Support\SmartcarsTokens;
use Modules\SmartCARS3phpVMS7Api\Support\TokenInput;

/**
 * Issues and revokes the tokens smartCARS holds for a pilot instead of the pilot's API key. The
 * routes accept only a request smartCARS signed for this site (SCSigned). A token is issued only
 * on proof of the pilot, a token of that pilot that still works or the pilot's API key: no request
 * names its pilot by id, so the signature alone never gives a token.
 */
class SmartcarsTokenController extends Controller
{
    public function token(Request $request)
    {
        return self::issueOnProof(
            $request,
            SmartcarsTokens::KIND_DEVICE,
            [TokenInput::class, 'parseToken'],
            fn (array $input): ?User => SmartcarsTokens::userFor($input[TokenInput::KEY_TOKEN], true)
        );
    }

    /**
     * The token smartCARS keeps for the pilot itself, from which it asks for each device's.
     */
    public function exchange(Request $request)
    {
        return self::issueOnProof(
            $request,
            SmartcarsTokens::KIND_LINK,
            [TokenInput::class, 'parseExchange'],
            fn (array $input): ?User => self::userByApiKey($input[TokenInput::KEY_API_KEY])
        );
    }

    /**
     * Not held back while tokens are off: a device that signs out meanwhile must not find its
     * token working again once they are switched back on.
     */
    public function revoke(Request $request)
    {
        $input = self::input($request, [TokenInput::class, 'parseRevoke']);
        if ($input === null) {
            return self::invalidRequest();
        }
        try {
            SmartcarsTokens::revoke($input[TokenInput::KEY_TOKEN]);
        } catch (\Throwable $e) {
            return self::failed($e);
        }

        return response()->noContent();
    }

    private static function issueOnProof(Request $request, string $kind, callable $parse, callable $findPilot): JsonResponse
    {
        // The capability header only advertises: a request signed while tokens were on still
        // arrives after they went off.
        if (!ScSettings::areTokensOn()) {
            return self::tokensDisabled();
        }
        $input = self::input($request, $parse);
        if ($input === null) {
            return self::invalidRequest();
        }

        try {
            $user = $findPilot($input);
            // Read again: a token is also nobody's while the switch reads as off, which a failed
            // read does too, and smartCARS drops what it holds for a pilot on an invalid token.
            if ($user === null && !ScSettings::areTokensOn()) {
                return self::tokensDisabled();
            }
        } catch (\Throwable $e) {
            return self::failed($e);
        }
        if ($user === null) {
            return self::invalidToken();
        }
        $refusal = PilotState::refusal($user);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $token = SmartcarsTokens::issue($user, $input[TokenInput::KEY_DEVICE_ID], $kind);
        } catch (\Throwable $e) {
            return self::afterFailedIssue($e, $user);
        }

        return response()->json(['pilotId' => $user->id, 'token' => $token]);
    }

    private static function input(Request $request, callable $parse): ?array
    {
        $body = $request->attributes->get(SCSigned::BODY_ATTRIBUTE);

        return is_array($body) && TokenInput::isReadAsSent($body, $request->getContent()) ? $parse($body) : null;
    }

    private static function userByApiKey(string $apiKey): ?User
    {
        // The database may match keys in another case or with trailing spaces, several pilots'
        // among them: only the pilot whose key is this one, letter for letter, has proved it.
        foreach (User::withTrashed()->where('api_key', $apiKey)->get() as $user) {
            $storedApiKey = $user->api_key;
            if (is_string($storedApiKey) && hash_equals($storedApiKey, $apiKey)) {
                return $user;
            }
        }

        return null;
    }

    /**
     * SmartcarsTokens::issue refuses a pilot without an API key, and one deleted for good since
     * the proof was read: by then the proof names no pilot who can hold a token. Told apart by
     * what the pilot is now, not by the exception, whose class a failure of the site may share.
     */
    private static function afterFailedIssue(\Throwable $e, User $user): JsonResponse
    {
        try {
            $apiKey = $user->api_key;
            if (!is_string($apiKey) || $apiKey === '' || !User::withTrashed()->whereKey($user->id)->exists()) {
                return self::invalidToken();
            }
        } catch (\Throwable $again) {
            return self::failed($again);
        }

        return self::failed($e);
    }

    private static function failed(\Throwable $e): JsonResponse
    {
        // Answered here, with the class and the SQLSTATE only: left to the site's handler, a query
        // exception would be logged with the API key or the hashes its statement carried.
        Log::error('smartCARS token request failed: '.FailureLog::describe($e));

        return PilotState::refusalResponse('The request failed, try again later', 'token_failed', JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
    }

    private static function tokensDisabled(): JsonResponse
    {
        return PilotState::refusalResponse('smartCARS tokens are switched off at this VA', 'tokens_disabled', JsonResponse::HTTP_FORBIDDEN);
    }

    private static function invalidRequest(): JsonResponse
    {
        return PilotState::refusalResponse('Invalid request', 'invalid_request', JsonResponse::HTTP_BAD_REQUEST);
    }

    private static function invalidToken(): JsonResponse
    {
        return PilotState::refusalResponse('Invalid Token', 'invalid_token', JsonResponse::HTTP_UNAUTHORIZED);
    }
}

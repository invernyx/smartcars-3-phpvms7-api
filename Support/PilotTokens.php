<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * The pilot a session belongs to: the pilot's API key or a smartCARS token, checked against the
 * pilot's state. Every authenticated route and each entry of a batch update go through it.
 */
class PilotTokens
{
    public static function pilotFor(?string $token): User|JsonResponse
    {
        // A missing token would match a pilot without an API key (where api_key is null)
        if (!is_string($token) || $token === '') {
            return self::invalidToken();
        }

        $pilot = SmartcarsTokens::isTokenShaped($token)
            ? SmartcarsTokens::userFor($token)
            : User::where('api_key', $token)->first();
        if ($pilot === null) {
            return self::invalidToken();
        }

        return PilotState::refusal($pilot) ?? $pilot;
    }

    private static function invalidToken(): JsonResponse
    {
        return response()->json(['message' => "Invalid Token"], 401);
    }
}

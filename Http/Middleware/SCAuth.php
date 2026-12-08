<?php

namespace Modules\SmartCARS3phpVMS7Api\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Modules\SmartCARS3phpVMS7Api\Support\PilotState;
use Modules\SmartCARS3phpVMS7Api\Support\SmartcarsTokens;

/**
 * Class SCAuth
 * @package Modules\SmartCARS3phpVMS7Api\Http\Middleware
 */
class SCAuth
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $token = $request->bearerToken();
        // A missing token would match a pilot without an API key (where api_key is null)
        if (!is_string($token) || $token === '') {
            return response()->json(['message' => "Invalid Token"], 401);
        }

        $model = SmartcarsTokens::isTokenShaped($token)
            ? SmartcarsTokens::userFor($token)
            : User::where('api_key', $token)->first();
        //dd($model);
        if (!is_null($model))
        {
            if (($refusal = PilotState::refusal($model)) !== null) {
                return $refusal;
            }
            Auth::setUser($model);
            $request->attributes->add(['pilotID' => $model->id]);
            return $next($request);
        }

        else
            return response()->json(['message' => "Invalid Token"], 401);
    }
}

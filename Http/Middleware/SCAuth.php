<?php

namespace Modules\SmartCARS3phpVMS7Api\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\SmartCARS3phpVMS7Api\Support\PilotTokens;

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
        $pilot = PilotTokens::pilotFor($request->bearerToken());
        if (!$pilot instanceof User) {
            return $pilot;
        }
        Auth::setUser($pilot);
        $request->attributes->add(['pilotID' => $pilot->id]);
        return $next($request);
    }
}

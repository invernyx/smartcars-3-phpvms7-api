<?php

namespace Modules\SmartCARS3phpVMS7Api\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\SmartCARS3phpVMS7Api\Support\NonceStore;
use Modules\SmartCARS3phpVMS7Api\Support\ScSettings;
use Modules\SmartCARS3phpVMS7Api\Support\SignedRequestVerifier;

/**
 * Lets a request through only when smartCARS signed it for this site and for the purpose the route
 * names, as in ->middleware(SCSigned::class.':register'). Every refusal of the signature answers
 * the same, whatever failed, and nothing the request names is looked up before it verified.
 */
class SCSigned
{
    public const BODY_ATTRIBUTE = 'scSignedBody';

    private const REASON_SCRIPT_URL = 'script_url';

    public function handle(Request $request, Closure $next, string $purpose)
    {
        $scriptUrl = ScSettings::scriptUrl();
        if ($scriptUrl === null) {
            Log::warning('smartCARS signed request refused: '.self::REASON_SCRIPT_URL);

            return self::signatureRefused();
        }

        // The bytes as sent: the signature covers them, and input() would give them parsed and trimmed.
        $body = $request->getContent();
        if (strlen($body) > SignedRequestVerifier::MAX_BODY_BYTES) {
            return self::invalidRequest();
        }

        $reason = SignedRequestVerifier::verify(
            [
                'keyId' => $request->header(SignedRequestVerifier::HEADER_KEY_ID),
                'signature' => $request->header(SignedRequestVerifier::HEADER_SIGNATURE),
                'nonce' => $request->header(SignedRequestVerifier::HEADER_NONCE),
                'expires' => $request->header(SignedRequestVerifier::HEADER_EXPIRES),
            ],
            $body,
            $purpose,
            $scriptUrl,
            time(),
            [NonceStore::class, 'record']
        );
        if ($reason !== null) {
            // The site's own URL, to compare with the one smartCARS lists for the VA; nothing of the request.
            Log::warning('smartCARS signed request refused: '.$reason.' for '.$scriptUrl);

            return self::signatureRefused();
        }

        $signedBody = SignedRequestVerifier::decodeBody($body);
        if ($signedBody === null) {
            return self::invalidRequest();
        }
        $request->attributes->set(self::BODY_ATTRIBUTE, $signedBody);

        return $next($request);
    }

    private static function signatureRefused(): JsonResponse
    {
        return response()->json(['message' => 'Unauthorized', 'code' => 'signature_refused'], JsonResponse::HTTP_UNAUTHORIZED);
    }

    private static function invalidRequest(): JsonResponse
    {
        return response()->json(['message' => 'Invalid request', 'code' => 'invalid_request'], JsonResponse::HTTP_BAD_REQUEST);
    }
}

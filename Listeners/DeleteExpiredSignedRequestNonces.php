<?php

namespace Modules\SmartCARS3phpVMS7Api\Listeners;

use App\Contracts\Listener;
use Illuminate\Support\Facades\Log;
use Modules\SmartCARS3phpVMS7Api\Support\NonceStore;
use Modules\SmartCARS3phpVMS7Api\Support\SignedRequestVerifier;
use Modules\SmartCARS3phpVMS7Api\Support\SmartcarsTokens;

class DeleteExpiredSignedRequestNonces extends Listener
{
    public function handle($event): void
    {
        try {
            // A margin: a web server whose clock runs behind this one's still accepts a request this
            // clock calls expired, and its nonce must still be on record then.
            NonceStore::deleteExpired(time() - SignedRequestVerifier::MAX_CLOCK_SKEW_SEC);
        } catch (\Throwable $e) {
            // Caught: an exception here would stop the event's other listeners and the rest of the cron run.
            Log::error('smartCARS request nonces not deleted: '.get_class($e));
        }
        try {
            SmartcarsTokens::deleteIdle(time());
        } catch (\Throwable $e) {
            Log::error('smartCARS idle tokens not deleted: '.get_class($e));
        }
    }
}

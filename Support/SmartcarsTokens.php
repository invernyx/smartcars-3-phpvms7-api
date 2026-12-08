<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The tokens smartCARS holds for a pilot instead of the pilot's API key. A token is only ever
 * stored as its SHA-256 hash (it is 32 random bytes, so a plain hash cannot be guessed back), and
 * each row is bound to the API key the pilot had when it was issued: a regenerated API key ends
 * every token of that pilot. The binding is an HMAC under the site's application key, since an API
 * key is short enough for a plain hash of it to be searched; a new application key therefore ends
 * every token too. A token is longer than the users.api_key column, so no API key is ever read as
 * a token. A device's token nothing used for IDLE_DAYS ends as well: a device in use presents it
 * far more often, so only a token nobody holds any more, or one that was copied, is left to end
 * this way. The token smartCARS itself holds for the pilot (KIND_LINK, issued from the API key) is
 * presented only when a new device signs in, which may be years apart, so it never ends for being
 * unused: smartCARS revokes it when the pilot leaves.
 */
class SmartcarsTokens
{
    public const PREFIX = 'sct_';
    public const MAX_PER_PILOT = 20;

    public const KIND_DEVICE = 'device';
    public const KIND_LINK = 'link';

    public const IDLE_DAYS = 90;
    // The last use is written once a day at most, not on every request of a flight.
    public const TOUCH_INTERVAL_SECONDS = 86400;

    public const RANDOM_BYTES = 32;
    // RANDOM_BYTES in base64url without padding
    public const ENCODED_LENGTH = 43;

    private const TABLE = 'sc_tokens';
    private const LAST_USE_COLUMN = 'last_used_at';
    private const LINK_COLUMN = 'is_link';
    private const SHAPE_PATTERN = '/^'.self::PREFIX.'[A-Za-z0-9_-]{'.self::ENCODED_LENGTH.'}\z/';
    private const HASH_ALGORITHM = 'sha256';
    private const SECONDS_PER_DAY = 86400;

    public static function generate(): string
    {
        return self::PREFIX.rtrim(strtr(base64_encode(random_bytes(self::RANDOM_BYTES)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash(self::HASH_ALGORITHM, $token);
    }

    public static function isTokenShaped(mixed $value): bool
    {
        return is_string($value) && preg_match(self::SHAPE_PATTERN, $value) === 1;
    }

    public static function apiKeyBinding(string $apiKey, string $appKey): string
    {
        return hash_hmac(self::HASH_ALGORITHM, $apiKey, $appKey);
    }

    /**
     * When the token was last used, in Unix seconds: the row's last_used_at, or for a row that was
     * never used its created_at as the database gives it. Null when neither tells.
     */
    public static function lastUse(mixed $lastUsedAt, mixed $createdAt): ?int
    {
        if (is_int($lastUsedAt) || (is_string($lastUsedAt) && ctype_digit($lastUsedAt))) {
            return (int) $lastUsedAt;
        }
        $created = is_string($createdAt) ? strtotime($createdAt) : (is_int($createdAt) ? $createdAt : false);

        return $created === false ? null : $created;
    }

    public static function idleCutoff(int $now): int
    {
        return $now - self::IDLE_DAYS * self::SECONDS_PER_DAY;
    }

    public static function isIdle(?int $lastUsedAt, int $now): bool
    {
        return $lastUsedAt !== null && $lastUsedAt <= self::idleCutoff($now);
    }

    /**
     * The column comes with a later migration than the table. On a site that has not run it yet a
     * token is judged as before it existed: never idle, and no last use is written.
     */
    public static function hasLastUse(object $row): bool
    {
        return property_exists($row, self::LAST_USE_COLUMN);
    }

    public static function isLink(object $row): bool
    {
        return (bool) ($row->{self::LINK_COLUMN} ?? false);
    }

    /**
     * The ids of a pilot's rows the cap removes: the devices' tokens past the MAX_PER_PILOT newest.
     * A link token is neither counted nor removed: it is the oldest row of its pilot, and without
     * it smartCARS could issue no token for the pilot's next device.
     */
    public static function idsPastCap(array $rows): array
    {
        $deviceIds = [];
        foreach ($rows as $row) {
            if (!self::isLink($row)) {
                $deviceIds[] = (int) $row->id;
            }
        }
        rsort($deviceIds);

        return array_slice($deviceIds, self::MAX_PER_PILOT);
    }

    public static function isRowIdle(object $row, int $now): bool
    {
        return self::hasLastUse($row) && !self::isLink($row) && self::isIdle(self::lastUse($row->{self::LAST_USE_COLUMN}, $row->created_at ?? null), $now);
    }

    public static function shouldTouch(?int $lastUsedAt, int $now): bool
    {
        return $lastUsedAt === null || $now - $lastUsedAt >= self::TOUCH_INTERVAL_SECONDS;
    }

    public static function sessionToAnswer(?string $presented, ?string $apiKey): ?string
    {
        // Only a token is answered as presented: the database may match an API key in another case
        // or with trailing spaces, and that spelling is not the pilot's key.
        return self::isTokenShaped($presented) ? $presented : $apiKey;
    }

    /**
     * A new token for the pilot, replacing the one of the same device. The caller has proved the
     * pilot (a live token or the API key) and that the pilot may sign in.
     */
    public static function issue(User $user, ?string $deviceId, string $kind = self::KIND_DEVICE): string
    {
        $apiKey = $user->api_key;
        if (!is_string($apiKey) || $apiKey === '') {
            throw new \LogicException('A pilot without an API key cannot hold a smartCARS token');
        }
        $token = self::generate();
        $row = [
            'user_id'      => $user->id,
            'token_hash'   => self::hash($token),
            // The key of the instance the caller proved, never read again here: were the key
            // regenerated in between, the new token would be bound to a key its requester never held.
            'api_key_hash' => self::apiKeyBinding($apiKey, self::appKey()),
            'device_id'    => $deviceId,
            'created_at'   => now(),
        ];
        // Written only where the column exists, so a site that has not run its migration yet still
        // issues tokens; there no token is idle anyway (hasLastUse).
        if ($kind === self::KIND_LINK && Schema::hasColumn(self::TABLE, self::LINK_COLUMN)) {
            $row[self::LINK_COLUMN] = true;
        }
        DB::transaction(function () use ($user, $deviceId, $row) {
            // One issue per pilot at a time: two at once for one device would both keep their row.
            if (User::withTrashed()->whereKey($user->id)->lockForUpdate()->first() === null) {
                throw new \RuntimeException('The pilot no longer exists');
            }
            if ($deviceId !== null) {
                DB::table(self::TABLE)->where('user_id', $user->id)->where('device_id', $deviceId)->delete();
            }
            DB::table(self::TABLE)->insert($row);
            $excessIds = self::idsPastCap(DB::table(self::TABLE)->where('user_id', $user->id)->get()->all());
            if ($excessIds !== []) {
                DB::table(self::TABLE)->where('user_id', $user->id)->whereIn('id', $excessIds)->delete();
            }
        });

        return $token;
    }

    public static function userFor(string $token, bool $isTrashedIncluded = false): ?User
    {
        if (!self::isTokenShaped($token)) {
            return null;
        }
        // Read before the switch: with the database down this query throws, while the switch would
        // read as off and a working device would be told its token is not valid.
        $row = DB::table(self::TABLE)->where('token_hash', self::hash($token))->first();
        if ($row === null || !ScSettings::areTokensOn()) {
            return null;
        }
        $now = time();
        if (self::isRowIdle($row, $now)) {
            return null;
        }
        $user = ($isTrashedIncluded ? User::withTrashed() : User::query())->whereKey($row->user_id)->first();
        if ($user === null) {
            return null;
        }
        $apiKey = $user->api_key;
        if (!is_string($apiKey) || $apiKey === '' || !hash_equals((string) $row->api_key_hash, self::apiKeyBinding($apiKey, self::appKey()))) {
            return null;
        }
        if (self::hasLastUse($row)) {
            self::touch((int) $row->id, $row->{self::LAST_USE_COLUMN}, $now);
        }

        return $user;
    }

    public static function revoke(string $token): void
    {
        DB::table(self::TABLE)->where('token_hash', self::hash($token))->delete();
    }

    public static function deleteIdle(int $now): int
    {
        // Asked once a run: without the columns no token is idle (hasLastUse), and the query would
        // fail at every run of the cron.
        if (!Schema::hasColumns(self::TABLE, [self::LAST_USE_COLUMN, self::LINK_COLUMN])) {
            return 0;
        }
        $cutoff = self::idleCutoff($now);

        return DB::table(self::TABLE)
            ->where(self::LINK_COLUMN, false)
            ->where(fn ($idle) => $idle
                ->where(self::LAST_USE_COLUMN, '<=', $cutoff)
                ->orWhere(fn ($unused) => $unused->whereNull(self::LAST_USE_COLUMN)->where('created_at', '<=', now()->setTimestamp($cutoff))))
            ->delete();
    }

    private static function touch(int $rowId, mixed $storedLastUse, int $now): void
    {
        if (!self::shouldTouch(self::lastUse($storedLastUse, null), $now)) {
            return;
        }
        try {
            DB::table(self::TABLE)->where('id', $rowId)->update([self::LAST_USE_COLUMN => $now]);
        } catch (\Throwable $e) {
            // The pilot proved the token: a last use that cannot be written must not sign the
            // device out. The class only, a query exception's message carries the statement.
            Log::warning('smartCARS token last use not written: '.get_class($e));
        }
    }

    private static function appKey(): string
    {
        $appKey = config('app.key');
        if (!is_string($appKey) || $appKey === '') {
            throw new \RuntimeException('The site has no application key');
        }

        return $appKey;
    }
}

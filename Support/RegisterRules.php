<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

/**
 * When smartCARS registration is open, its limits and what follows a creation that failed, kept
 * apart from the controller so they hold without a site around them.
 */
class RegisterRules
{
    public const SETTING_REGISTER = 'smartcars.register';
    public const SETTING_TOKENS = 'smartcars.tokens';
    public const SETTING_DISABLE_REGISTRATIONS = 'general.disable_registrations';
    public const SETTING_INVITE_ONLY_REGISTRATIONS = 'general.invite_only_registrations';

    public const LIMITER_KEY = 'smartcars-register';
    public const MAX_PILOTS_PER_HOUR = 30;

    // Answers that tell a signed caller an address has a pilot here, so a signing key that leaked
    // cannot be used to go through a list of addresses.
    public const REGISTERED_LIMITER_KEY = 'smartcars-register-registered';
    public const MAX_REGISTERED_ANSWERS_PER_HOUR = 60;

    public const LIMITER_DECAY_SECONDS = 3600;

    // One registration from smartCARS at a time: phpVMS gives a new pilot the highest pilot id plus
    // one, and sends its email before the pilot is committed, so two at once would take the same id.
    // Kept longer than a mail server may take to answer; a request waits far less than that.
    public const LOCK_KEY = 'smartcars-register-lock';
    public const LOCK_SECONDS = 120;
    public const LOCK_WAIT_SECONDS = 10;

    public const MAX_CREATION_ATTEMPTS = 2;

    // Stores that keep nothing from one request to the next: on them the two limits never count
    // and the lock holds nobody back, while every call still answers as if it had worked.
    private const FORGETFUL_CACHE_STORES = ['Illuminate\\Cache\\ArrayStore', 'Illuminate\\Cache\\NullStore'];

    public const OUTCOME_REGISTERED = 'registered';
    public const OUTCOME_RETRY = 'retry';
    public const OUTCOME_FAILED = 'failed';

    public const REFUSAL_CACHE = 'cache';
    public const REFUSAL_CLOSED = 'closed';

    private const INTEGRITY_VIOLATION_SQLSTATE_PATTERN = '/\A23[0-9A-Z]{3}\z/';

    /**
     * $readSwitch(string $key) gives a setting as stored now, false for one that does not exist,
     * and throws when it cannot be read. The VA's own registration switches count as much as the
     * module's: a VA that closed its registration page, or opens it by invitation only, takes no
     * pilot from smartCARS either. The new pilot's key is swapped for a token at once, hence the
     * tokens switch.
     */
    public static function isRegistrationOpen(callable $readSwitch): bool
    {
        try {
            return $readSwitch(self::SETTING_REGISTER) === true
                && $readSwitch(self::SETTING_TOKENS) === true
                && !$readSwitch(self::SETTING_DISABLE_REGISTRATIONS)
                && !$readSwitch(self::SETTING_INVITE_ONLY_REGISTRATIONS);
        } catch (\Throwable $e) {
            // A switch that cannot be read closes registration.
            return false;
        }
    }

    /**
     * $storeClass is the class of the site's default cache store.
     */
    public static function isCacheUsable(string $storeClass): bool
    {
        return !in_array(ltrim($storeClass, '\\'), self::FORGETFUL_CACHE_STORES, true);
    }

    /**
     * $storeClasses are the classes of the stores registration keeps something in: the site's
     * default store, which holds the lock, and the store of its rate limiter. One that keeps
     * nothing is enough to let a limit or the lock pass everybody.
     */
    public static function areCachesUsable(array $storeClasses): bool
    {
        foreach ($storeClasses as $storeClass) {
            if (!self::isCacheUsable($storeClass)) {
                return false;
            }
        }

        return $storeClasses !== [];
    }

    /**
     * Null while a pilot may be registered, else why not. The cache comes first: where it keeps
     * nothing no pilot is created whatever the switches say, so they are not read.
     */
    public static function registrationRefusal(bool $isCacheUsable, callable $readSwitch): ?string
    {
        if (!$isCacheUsable) {
            return self::REFUSAL_CACHE;
        }

        return self::isRegistrationOpen($readSwitch) ? null : self::REFUSAL_CLOSED;
    }

    /**
     * $sqlState is the SQLSTATE of the failure when the database gave one, $attempt counts from 1.
     * An address that has a pilot by now is answered as such whatever failed: another registration
     * of it won. A unique index refusing while the address is still free is the pilot id taken by
     * a registration on the site's own page, which the lock does not hold back: worth one more try.
     */
    public static function afterFailedCreation(?string $sqlState, bool $isEmailRegistered, int $attempt): string
    {
        if ($isEmailRegistered) {
            return self::OUTCOME_REGISTERED;
        }
        $isIntegrityViolation = $sqlState !== null && preg_match(self::INTEGRITY_VIOLATION_SQLSTATE_PATTERN, $sqlState) === 1;
        if ($isIntegrityViolation && $attempt >= 1 && $attempt < self::MAX_CREATION_ATTEMPTS) {
            return self::OUTCOME_RETRY;
        }

        return self::OUTCOME_FAILED;
    }
}

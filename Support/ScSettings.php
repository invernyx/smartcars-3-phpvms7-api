<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

use App\Exceptions\SettingNotFound;
use App\Models\Aircraft;
use App\Models\Airline;
use App\Models\Enums\AircraftStatus;
use App\Repositories\SettingRepository;
use Illuminate\Support\Facades\Cache;

/**
 * The module's VA settings, read with the upstream behavior as the fallback.
 */
class ScSettings
{
    public const AIRLINE_CODE = 'smartcars.airline_code';
    public const AIRCRAFT_NAME = 'smartcars.aircraft_name';
    public const CANCEL_MODE = 'smartcars.cancel_mode';
    public const FREE_FLIGHTS = 'smartcars.free_flights';
    public const REGISTER = RegisterRules::SETTING_REGISTER;
    public const TOKENS = RegisterRules::SETTING_TOKENS;
    public const REGISTER_AIRLINE = 'smartcars.register_airline';
    public const REGISTER_HOME_AIRPORT = 'smartcars.register_home_airport';
    public const SCRIPT_URL = 'smartcars.script_url';

    public const AIRLINE_CODE_IATA = 'iata';
    public const AIRLINE_CODE_ICAO = 'icao';
    public const AIRCRAFT_NAME_DETAILED = 'detailed';
    public const AIRCRAFT_NAME_PLAIN = 'plain';
    public const CANCEL_MODE_CANCEL = 'cancel';
    public const CANCEL_MODE_DELETE = 'delete';

    public static function airlineCode(Airline $airline): string
    {
        if (setting(self::AIRLINE_CODE, self::AIRLINE_CODE_IATA) === self::AIRLINE_CODE_ICAO) {
            return $airline->icao;
        }

        return $airline->code;
    }

    public static function aircraftName(Aircraft $aircraft): string
    {
        if (setting(self::AIRCRAFT_NAME, self::AIRCRAFT_NAME_DETAILED) === self::AIRCRAFT_NAME_PLAIN) {
            return $aircraft->name;
        }

        return "{$aircraft->name} ({$aircraft->registration}) | ".AircraftStatus::label($aircraft->status);
    }

    public static function isCancelDelete(): bool
    {
        return setting(self::CANCEL_MODE, self::CANCEL_MODE_CANCEL) === self::CANCEL_MODE_DELETE;
    }

    public static function areFreeFlightsOn(): bool
    {
        return (bool) setting(self::FREE_FLIGHTS, false);
    }

    /**
     * The one answer for the register route and for the capability that advertises it.
     */
    public static function isRegistrationOpen(): bool
    {
        return self::registrationRefusal() === null;
    }

    /**
     * Null while the register route may create a pilot, else RegisterRules::REFUSAL_CACHE or
     * RegisterRules::REFUSAL_CLOSED.
     */
    public static function registrationRefusal(): ?string
    {
        return RegisterRules::registrationRefusal(
            self::isRegistrationCacheUsable(),
            fn (string $key): mixed => self::readUncached($key, false)
        );
    }

    private static function isRegistrationCacheUsable(): bool
    {
        try {
            return RegisterRules::areCachesUsable([
                get_class(Cache::getStore()),
                // The store Laravel's rate limiter counts in, the default one while this is not set.
                get_class(Cache::store(config('cache.limiter'))->getStore()),
            ]);
        } catch (\Throwable $e) {
            // A cache that cannot be reached keeps no limit either.
            return false;
        }
    }

    public static function areTokensOn(): bool
    {
        return self::isSwitchOn(self::TOKENS);
    }

    public static function registerAirlineIcao(): string
    {
        return self::readIcao(self::REGISTER_AIRLINE);
    }

    public static function registerHomeAirportIcao(): string
    {
        return self::readIcao(self::REGISTER_HOME_AIRPORT);
    }

    /**
     * The canonical script URL signed requests must name, null when the configured one is not a
     * usable URL.
     */
    public static function scriptUrl(): ?string
    {
        // Only from the site's own configuration, never request(), url() or the Host header: the
        // caller chooses those, so a request signed for another site would verify here.
        try {
            $configured = trim((string) self::readUncached(self::SCRIPT_URL, ''));
        } catch (\Throwable $e) {
            // A failed read is not an empty setting: APP_URL may be the URL the admin overrode.
            return null;
        }
        if ($configured === '') {
            $configured = rtrim((string) config('app.url'), '/').'/api/smartcars/';
        }

        return SignedRequestVerifier::canonicalScriptUrl($configured);
    }

    private static function isSwitchOn(string $key): bool
    {
        try {
            return self::readUncached($key, false) === true;
        } catch (\Throwable $e) {
            // A switch that cannot be read is off.
            return false;
        }
    }

    private static function readIcao(string $key): string
    {
        return strtoupper(trim((string) self::readUncached($key, '')));
    }

    /**
     * Uncached: setting() keeps a value for a day in production, and SettingRepository for a minute
     * when phpVMS's CACHE_ENABLED is on, either of which would keep a switched-off feature running.
     * Only a setting that does not exist (its migration has not run) answers the default: any other
     * failure is thrown, so no caller takes a failed read for an empty setting.
     */
    public static function readUncached(string $key, mixed $default): mixed
    {
        try {
            return app(SettingRepository::class)->skipCache()->retrieve($key);
        } catch (SettingNotFound $e) {
            return $default;
        }
    }
}

<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

use Illuminate\Support\Facades\Route;

/**
 * The optional features this backend supports, declared on routes as scCapability defaults.
 */
class Capabilities
{
    /**
     * Their routes accept only requests smartCARS signed, which nothing can verify without a bundled key.
     */
    public const SIGNED_CAPABILITIES = ['smartcars-register', 'smartcars-tokens'];

    private const ROUTE_PREFIX = 'api/smartcars';

    /**
     * scCapability is a capability or a list of them; scCapabilitySetting is the setting (or the list of
     * settings) gating all of them, or a map from capability to its setting or list of settings. A
     * capability is allowed while every one of its settings is on.
     */
    public static function allowed(array $routeDefaults): array
    {
        $capability = $routeDefaults['scCapability'] ?? null;
        if ($capability === null) {
            return [];
        }
        $setting = $routeDefaults['scCapabilitySetting'] ?? null;
        $capabilities = (array) $capability;
        if (SmartcarsKeys::PUBLIC_KEYS === []) {
            $capabilities = array_diff($capabilities, self::SIGNED_CAPABILITIES);
        }
        $settings = is_array($setting) && !array_is_list($setting)
            ? $setting
            : array_fill_keys($capabilities, $setting);

        return array_values(array_filter(
            $capabilities,
            fn ($name) => self::areAllOn((array) ($settings[$name] ?? []))
        ));
    }

    public static function all(): array
    {
        $capabilities = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), self::ROUTE_PREFIX)) {
                $capabilities = array_merge($capabilities, self::allowed($route->defaults));
            }
        }
        $capabilities = array_unique($capabilities);
        sort($capabilities);

        return array_values($capabilities);
    }

    private static function areAllOn(array $settings): bool
    {
        foreach ($settings as $setting) {
            if (!self::isOn($setting)) {
                return false;
            }
        }

        return true;
    }

    private static function isOn(string $setting): bool
    {
        // setting() caches a value for a day in production: these two are read uncached, so their
        // capabilities stop being advertised as soon as a switch changes. Registration also follows
        // phpVMS's own registration switches.
        return match ($setting) {
            ScSettings::REGISTER => ScSettings::isRegistrationOpen(),
            ScSettings::TOKENS   => ScSettings::areTokensOn(),
            default              => (bool) setting($setting, false),
        };
    }
}

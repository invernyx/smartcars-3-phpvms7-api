<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

/**
 * The bodies of the signed token requests: the proof of the pilot (a smartCARS token, or the API
 * key) and the device the new token is for, and nothing else. Any other key refuses the whole
 * body, so a request can never name the pilot it wants a token for.
 */
class TokenInput
{
    public const API_KEY_MAX_BYTES = 255;
    public const DEVICE_ID_MAX_LENGTH = 64;
    public const KEY_TOKEN = 'token';
    public const KEY_API_KEY = 'apiKey';
    public const KEY_DEVICE_ID = 'deviceId';

    private const DEVICE_ID_PATTERN = '/^[A-Za-z0-9_-]{1,'.self::DEVICE_ID_MAX_LENGTH.'}\z/';
    // No API key holds one, and some databases refuse a statement carrying a NUL.
    private const API_KEY_REFUSED_PATTERN = '/[\x00-\x1f\x7f]/';

    /**
     * @return array{token: string, deviceId: string|null}|null
     */
    public static function parseToken(array $body): ?array
    {
        if (!self::hasOnlyKeys($body, self::KEY_TOKEN, true) || !SmartcarsTokens::isTokenShaped($body[self::KEY_TOKEN])) {
            return null;
        }

        return self::withDeviceId([self::KEY_TOKEN => $body[self::KEY_TOKEN]], $body);
    }

    /**
     * @return array{apiKey: string, deviceId: string|null}|null
     */
    public static function parseExchange(array $body): ?array
    {
        if (!self::hasOnlyKeys($body, self::KEY_API_KEY, true) || !self::isApiKey($body[self::KEY_API_KEY])) {
            return null;
        }

        return self::withDeviceId([self::KEY_API_KEY => $body[self::KEY_API_KEY]], $body);
    }

    /**
     * @return array{token: string}|null
     */
    public static function parseRevoke(array $body): ?array
    {
        if (!self::hasOnlyKeys($body, self::KEY_TOKEN, false) || !SmartcarsTokens::isTokenShaped($body[self::KEY_TOKEN])) {
            return null;
        }

        return [self::KEY_TOKEN => $body[self::KEY_TOKEN]];
    }

    /**
     * False when the body was not read as its text wrote it: the signed body comes with a number
     * past the integers as its digits in a string, which would pass for an API key or a device
     * made of digits.
     */
    public static function isReadAsSent(array $body, string $sentBody): bool
    {
        return json_decode($sentBody, true) === $body;
    }

    private static function hasOnlyKeys(array $body, string $requiredKey, bool $isDeviceIdAllowed): bool
    {
        if (!array_key_exists($requiredKey, $body)) {
            return false;
        }
        foreach (array_keys($body) as $key) {
            if ($key !== $requiredKey && !($isDeviceIdAllowed && $key === self::KEY_DEVICE_ID)) {
                return false;
            }
        }

        return true;
    }

    private static function isApiKey(mixed $value): bool
    {
        return is_string($value)
            && $value !== ''
            && strlen($value) <= self::API_KEY_MAX_BYTES
            && preg_match(self::API_KEY_REFUSED_PATTERN, $value) !== 1;
    }

    private static function withDeviceId(array $input, array $body): ?array
    {
        $deviceId = $body[self::KEY_DEVICE_ID] ?? null;
        if ($deviceId !== null && (!is_string($deviceId) || preg_match(self::DEVICE_ID_PATTERN, $deviceId) !== 1)) {
            return null;
        }

        return $input + [self::KEY_DEVICE_ID => $deviceId];
    }
}

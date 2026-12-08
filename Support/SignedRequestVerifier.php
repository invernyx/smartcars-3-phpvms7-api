<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

/**
 * Checks a request smartCARS signed for this site. The signed text names the site, the purpose of the
 * route, a nonce, an expiry and the body, so a request made for another site or another route, or one
 * already used, is refused here. The text starts with a prefix of its own, so a signature smartCARS
 * made for anything else (an update nudge, a flight analysis) never verifies as a request, and a
 * request's signature verifies as nothing else. The site URL in the text never comes from the request:
 * a caller chooses the Host header it sends, so a request signed for another site could name that site
 * as this one. The caller passes the URL the site is configured with.
 */
class SignedRequestVerifier
{
    public const SIGNING_PREFIX = 'smartcars-airline-v1';

    public const PURPOSE_REGISTER = 'register';
    public const PURPOSE_TOKEN = 'token';
    public const PURPOSE_EXCHANGE = 'exchange';
    public const PURPOSE_REVOKE = 'revoke';

    public const EXPIRY_WINDOW_SEC = 300;
    public const MAX_CLOCK_SKEW_SEC = 60;
    public const MAX_BODY_BYTES = 4096;

    public const HEADER_KEY_ID = 'X-SmartCARS-Key-Id';
    public const HEADER_SIGNATURE = 'X-SmartCARS-Signature';
    public const HEADER_NONCE = 'X-SmartCARS-Nonce';
    public const HEADER_EXPIRES = 'X-SmartCARS-Expires';

    public const REASON_HEADERS = 'headers';
    public const REASON_KEY = 'key';
    public const REASON_EXPIRED = 'expired';
    public const REASON_SIGNATURE = 'signature';
    public const REASON_NONCE = 'nonce';

    private const KEY_ID_PATTERN = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';
    private const MAX_KEY_ID_LENGTH = 64;
    private const NONCE_PATTERN = '/\A[0-9a-f]{32}\z/';
    private const EXPIRES_PATTERN = '/\A[0-9]{1,12}\z/';
    private const SIGNATURE_BYTES = 64;
    private const SIGNATURE_HALF_BYTES = 32;
    private const CURVE = 'prime256v1';
    private const JSON_DEPTH = 32;
    private const URL_PATTERN = '/\A[\x21-\x7e]+\z/';
    private const HOST_NAME_PATTERN = '/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\.?\z/';
    private const NUMERIC_LAST_LABEL_PATTERN = '/(?:\A|\.)(?:[0-9]+|0x[0-9a-f]*)\.?\z/';
    private const PORT_TEXT_PATTERN = '/\A(?::[0-9]*)?\z/';
    private const UNSIGNABLE_PATH_PATTERN = '/[\\\\"<>^`{}]|\/(?:\.|%2e){1,2}(?:\/|\z)/i';
    private const SCHEME_SEPARATOR = '://';
    private const URL_SCHEMES = ['http', 'https'];
    private const UNSIGNABLE_URL_PARTS = ['user', 'pass', 'query', 'fragment'];
    private const DEFAULT_PORTS = [80, 443];
    private const DER_INTEGER = "\x02";
    private const DER_SEQUENCE = "\x30";

    /**
     * The form of a script URL both sides sign and verify: host[:port]path/, without the scheme, so a
     * site reached over http behind a proxy, with or without its default port or trailing slashes, has
     * one form. Null for a URL that has none: the signing side reads URLs with another parser, and a
     * URL the two could read differently (a host that is not a plain DNS name, a signed port, a path
     * with dot segments or characters one of them rewrites) gets no form here rather than a form the
     * other side would never sign. An IP address has none either: smartCARS lists a VA under a name.
     */
    public static function canonicalScriptUrl(string $url): ?string
    {
        // parse_url rewrites control characters and keeps spaces and bytes above ASCII.
        if (preg_match(self::URL_PATTERN, $url) !== 1) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        foreach (self::UNSIGNABLE_URL_PARTS as $part) {
            if (array_key_exists($part, $parts)) {
                return null;
            }
        }
        $scheme = $parts['scheme'] ?? '';
        if (!in_array(self::lowerAscii($scheme), self::URL_SCHEMES, true)) {
            return null;
        }
        $host = self::lowerAscii($parts['host'] ?? '');
        if (preg_match(self::HOST_NAME_PATTERN, $host) !== 1) {
            return null;
        }
        // A name ending in a number is read as an IPv4 address, in any of its spellings, and
        // smartCARS lists a VA under a name, never under an address.
        if (preg_match(self::NUMERIC_LAST_LABEL_PATTERN, $host) === 1) {
            return null;
        }
        // parse_url takes a port written with a sign.
        $afterScheme = substr($url, strlen($scheme) + strlen(self::SCHEME_SEPARATOR));
        $portText = substr($afterScheme, strlen($host), strcspn($afterScheme, '/') - strlen($host));
        if (preg_match(self::PORT_TEXT_PATTERN, $portText) !== 1) {
            return null;
        }
        $port = $parts['port'] ?? null;
        $path = $parts['path'] ?? '';
        if (preg_match(self::UNSIGNABLE_PATH_PATTERN, $path) === 1) {
            return null;
        }

        return $host.($port === null || in_array($port, self::DEFAULT_PORTS, true) ? '' : ':'.$port).rtrim($path, '/').'/';
    }

    public static function signingText(string $canonicalScriptUrl, string $purpose, string $nonce, string $expires, string $body): string
    {
        return implode("\n", [self::SIGNING_PREFIX, $canonicalScriptUrl, $purpose, $nonce, $expires, $body]);
    }

    /**
     * smartCARS sends the signature as r || s, 32 bytes each; openssl_verify reads the DER form. Null
     * unless the text is exactly 64 bytes with r and s above zero.
     */
    public static function p1363ToDer(string $raw): ?string
    {
        if (strlen($raw) !== self::SIGNATURE_BYTES) {
            return null;
        }
        $integers = '';
        foreach (str_split($raw, self::SIGNATURE_HALF_BYTES) as $half) {
            $bytes = ltrim($half, "\x00");
            if ($bytes === '') {
                return null;
            }
            // A DER integer is signed: a set top bit would read as a negative number.
            if ((ord($bytes[0]) & 0x80) !== 0) {
                $bytes = "\x00".$bytes;
            }
            $integers .= self::DER_INTEGER.chr(strlen($bytes)).$bytes;
        }

        // At most 70 bytes, so every length fits the one-byte form.
        return self::DER_SEQUENCE.chr(strlen($integers)).$integers;
    }

    public static function decodeBody(string $body): ?array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return null;
        }
        $decoded = json_decode($body, true, self::JSON_DEPTH, JSON_BIGINT_AS_STRING);
        // An object without keys decodes to the empty list, so it is refused with the lists.
        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        return $decoded;
    }

    /**
     * Null when the request is accepted, else the first check that failed. $headers holds keyId,
     * signature, nonce and expires as the request sent them (null when absent); $purpose is the
     * route's own and $canonicalSiteUrl the site's own, neither read from the request. $recordNonce
     * (nonce, keepUntil) answers true only when it stored a nonce it had not seen: it runs last, so
     * only a request that verified uses a nonce up, and any other answer refuses the request.
     */
    public static function verify(array $headers, string $body, string $purpose, string $canonicalSiteUrl, int $now, callable $recordNonce, array $publicKeys = SmartcarsKeys::PUBLIC_KEYS): ?string
    {
        $keyId = $headers['keyId'] ?? null;
        $signature = $headers['signature'] ?? null;
        $nonce = $headers['nonce'] ?? null;
        $expiresText = $headers['expires'] ?? null;
        if (!is_string($keyId) || !is_string($signature) || !is_string($nonce) || !is_string($expiresText)) {
            return self::REASON_HEADERS;
        }
        if (
            strlen($keyId) > self::MAX_KEY_ID_LENGTH
            || preg_match(self::KEY_ID_PATTERN, $keyId) !== 1
            || preg_match(self::NONCE_PATTERN, $nonce) !== 1
            || preg_match(self::EXPIRES_PATTERN, $expiresText) !== 1
        ) {
            return self::REASON_HEADERS;
        }
        $der = self::signatureDer($signature);
        if ($der === null) {
            return self::REASON_HEADERS;
        }

        $key = self::publicKey($publicKeys[$keyId] ?? null);
        if ($key === null) {
            return self::REASON_KEY;
        }

        $expires = (int) $expiresText;
        if ($expires < $now - self::MAX_CLOCK_SKEW_SEC || $expires > $now + self::EXPIRY_WINDOW_SEC + self::MAX_CLOCK_SKEW_SEC) {
            return self::REASON_EXPIRED;
        }

        $text = self::signingText($canonicalSiteUrl, $purpose, $nonce, $expiresText, $body);
        if (openssl_verify($text, $der, $key, OPENSSL_ALGO_SHA256) !== 1) {
            return self::REASON_SIGNATURE;
        }

        // Kept until the last second this request could still be accepted.
        if ($recordNonce($nonce, $expires + self::MAX_CLOCK_SKEW_SEC) !== true) {
            return self::REASON_NONCE;
        }

        return null;
    }

    private static function signatureDer(string $signature): ?string
    {
        $raw = base64_decode($signature, true);
        // Even strict, base64_decode skips white space and takes missing padding and loose end bits:
        // only the one spelling base64_encode gives is a signature header.
        if ($raw === false || base64_encode($raw) !== $signature) {
            return null;
        }

        return self::p1363ToDer($raw);
    }

    private static function publicKey(mixed $pem): ?\OpenSSLAsymmetricKey
    {
        if (!is_string($pem)) {
            return null;
        }
        // @: Laravel turns the warning for an unparsable PEM into an exception; that key is no key instead.
        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            return null;
        }
        // EC P-256 only: a key of another kind listed by mistake must not verify anything.
        $details = openssl_pkey_get_details($key);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? null) !== self::CURVE) {
            return null;
        }

        return $key;
    }

    // strtolower follows the locale before PHP 8.2.
    public static function lowerAscii(string $text): string
    {
        return strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }
}

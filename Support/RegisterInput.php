<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

/**
 * The body of a signed register request: the email and the name of the smartCARS account, and
 * nothing else. Any other key refuses the whole body, so a request can never choose the airline,
 * the home airport, the rank or the state of the pilot it creates.
 */
class RegisterInput
{
    public const EMAIL_MAX_BYTES = 255;
    public const NAME_MAX_CODE_POINTS = 64;

    private const KEY_EMAIL = 'email';
    private const KEY_NAME = 'name';
    private const KEYS = [self::KEY_EMAIL, self::KEY_NAME];
    private const ENCODING = 'UTF-8';
    // Quoted names and address literals pass PHP's filter, and a quoted name may hold anything.
    private const EMAIL_REFUSED_PATTERN = '/[\p{Cc}"\[]/u';
    // Controls, line and paragraph separators, and every format character (the direction
    // overrides, the zero width space, the byte order mark) but the two joiners some scripts and
    // emoji need: they would hide or reorder a name where the VA shows it.
    private const NAME_REFUSED_PATTERN = '/[\p{Cc}\x{2028}\x{2029}]|(?![\x{200C}\x{200D}])\p{Cf}/u';
    // Marks alone, private use, unassigned and noncharacters show nothing either, and the Hangul
    // fillers and the braille blank are letters or symbols that draw as a blank.
    private const NAME_VISIBLE_PATTERN = '/[^\p{Z}\p{Cf}\p{M}\p{Co}\p{Cn}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}]/u';
    private const NAME_EDGE_SPACES_PATTERN = '/\A[\s\p{Zs}]+|[\s\p{Zs}]+\z/u';

    /**
     * @return array{email: string, name: string}|null
     */
    public static function parse(array $body): ?array
    {
        if (count($body) !== count(self::KEYS)) {
            return null;
        }
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $body) || !is_string($body[$key])) {
                return null;
            }
        }
        $email = self::email($body[self::KEY_EMAIL]);
        $name = self::name($body[self::KEY_NAME]);
        if ($email === null || $name === null) {
            return null;
        }

        return [self::KEY_EMAIL => $email, self::KEY_NAME => $name];
    }

    private static function email(string $value): ?string
    {
        $email = trim($value);
        // Without FILTER_FLAG_EMAIL_UNICODE only ASCII passes, so lowercasing it here and LOWER() in
        // the site's database agree on every address that gets through.
        if (strlen($email) > self::EMAIL_MAX_BYTES || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        if (preg_match(self::EMAIL_REFUSED_PATTERN, $email) !== 0) {
            return null;
        }

        return SignedRequestVerifier::lowerAscii($email);
    }

    private static function name(string $value): ?string
    {
        if (!mb_check_encoding($value, self::ENCODING)) {
            return null;
        }
        $name = (string) preg_replace(self::NAME_EDGE_SPACES_PATTERN, '', $value);
        $length = mb_strlen($name, self::ENCODING);
        if ($length < 1 || $length > self::NAME_MAX_CODE_POINTS) {
            return null;
        }
        if (preg_match(self::NAME_REFUSED_PATTERN, $name) !== 0 || preg_match(self::NAME_VISIBLE_PATTERN, $name) !== 1) {
            return null;
        }

        return $name;
    }
}

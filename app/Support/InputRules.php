<?php

namespace App\Support;

/**
 * Shared field-level validation rules reused across forms.
 */
final class InputRules
{
    /** Letters with single spaces between words — no digits or symbols. */
    public const NAME_REGEX = '/^\pL+(?:\s\pL+)*$/u';

    /** Requires a domain with a TLD (e.g. name@example.com / .net). */
    public const EMAIL_REGEX = '/^[^\s@]+@[^\s@]+\.[A-Za-z]{2,}$/';

    public const NAME_MESSAGE = 'The :attribute may only contain letters and spaces.';

    public const EMAIL_MESSAGE = 'The :attribute must be a valid address such as name@example.com.';

    /** @return array<int, string> */
    public static function name(): array
    {
        return ['string', 'max:255', 'regex:'.self::NAME_REGEX];
    }

    /** @return array<int, string> */
    public static function email(): array
    {
        return ['string', 'email', 'max:255', 'regex:'.self::EMAIL_REGEX];
    }

    /** Escaped, wrapped LIKE term for case-insensitive search (pair with whereLike). */
    public static function likeTerm(string $value): string
    {
        return '%'.addcslashes(trim($value), '%_\\').'%';
    }

    /** Image upload: any common raster/vector image, max 250 KB. @return array<int, string> */
    public static function image(): array
    {
        return ['file', 'mimetypes:image/png,image/jpeg,image/gif,image/webp,image/svg+xml', 'max:250'];
    }
}

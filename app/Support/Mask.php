<?php

namespace App\Support;

class Mask
{
    public static function email(?string $email): ?string
    {
        if ($email === null || $email === '') {
            return $email;
        }

        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        if ($domain === '') {
            return str_repeat('*', max(strlen($local) - 1, 1)).substr($local, -1);
        }

        $visible = substr($local, 0, min(2, strlen($local)));
        $maskedLocal = $visible.str_repeat('*', max(strlen($local) - strlen($visible), 1));

        return $maskedLocal.'@'.$domain;
    }

    public static function phone(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return $phone;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $len = strlen($digits);

        if ($len < 4) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', max($len - 4, 0)).substr($digits, -4);
    }

    public static function name(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return $name;
        }

        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $masked = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $masked[] = substr($part, 0, 1).str_repeat('*', max(strlen($part) - 1, 0));
        }

        return implode(' ', $masked) ?: null;
    }
}

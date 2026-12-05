<?php

namespace App\Support;

final class StaffName
{
    /**
     * Split a single full name into first/last for storage.
     *
     * @return array{first_name: string, last_name: string}
     */
    public static function split(string $fullName): array
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $fullName) ?? '');
        if ($normalized === '') {
            return ['first_name' => '', 'last_name' => ''];
        }

        $parts = explode(' ', $normalized, 2);

        return [
            'first_name' => $parts[0],
            'last_name' => $parts[1] ?? '',
        ];
    }
}

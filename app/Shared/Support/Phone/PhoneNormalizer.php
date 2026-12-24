<?php

declare(strict_types=1);

namespace App\Shared\Support\Phone;

final class PhoneNormalizer
{
    private const EGYPT_MOBILE = '/^\+201[0125]\d{8}$/';

    private const EGYPT_LANDLINE = '/^\+20[2-9]\d{7,8}$/';

    private const E164 = '/^\+[1-9]\d{7,14}$/';

    /** Arabic-Indic and Persian digits, as typed on Arabic keyboards or reported by Arabic-locale phones. */
    private const LOCALIZED_DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /**
     * Normalize to E.164, assuming Egypt for numbers without a country code.
     * 01xxxxxxxxx, 201xxxxxxxxx, 00201xxxxxxxxx, +201xxxxxxxxx and +2001xxxxxxxxx all become +201xxxxxxxxx;
     * local landlines such as 02xxxxxxxx become +202xxxxxxxx.
     *
     * Input with no digits is returned trimmed so validation can reject it.
     */
    public static function normalize(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $phone = strtr($phone, self::LOCALIZED_DIGITS);
        $cleaned = preg_replace('/[^0-9+]/', '', $phone) ?? '';
        $digits = preg_replace('/\D/', '', $cleaned) ?? '';

        if ($digits === '') {
            return trim($phone);
        }

        if (preg_match('/^(?:(?:0020|20)0?|0)?(1\d{9})$/', $digits, $m) === 1) {
            return '+20'.$m[1];
        }

        if (preg_match('/^(?:0020|20)0([2-9]\d{7,8})$/', $digits, $m) === 1) {
            return '+20'.$m[1];
        }

        if (str_starts_with($digits, '00')) {
            return '+'.substr($digits, 2);
        }

        if (str_starts_with($digits, '0')) {
            return '+20'.substr($digits, 1);
        }

        return '+'.$digits;
    }

    /**
     * Phones are stored as +20…; strip the local trunk "0" / country code so "0100…" still matches.
     */
    public static function searchFragment(string $input): string
    {
        $input = strtr($input, self::LOCALIZED_DIGITS);
        $digits = preg_replace('/\D/', '', $input) ?? '';

        if ($digits === '') {
            return $input;
        }

        $fragment = preg_replace('/^(?:0020|20|0)/', '', $digits) ?? $digits;

        return $fragment !== '' ? $fragment : $digits;
    }

    public static function isValid(?string $phone, bool $mobileOnly = false): bool
    {
        $normalized = self::normalize($phone);

        if ($normalized === null || preg_match(self::E164, $normalized) !== 1) {
            return false;
        }

        if (! str_starts_with($normalized, '+20')) {
            return ! $mobileOnly;
        }

        if (preg_match(self::EGYPT_MOBILE, $normalized) === 1) {
            return true;
        }

        return ! $mobileOnly && preg_match(self::EGYPT_LANDLINE, $normalized) === 1;
    }
}

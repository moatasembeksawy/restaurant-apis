<?php

declare(strict_types=1);

namespace App\Shared\Support\Authorization;

use Illuminate\Support\Str;

class PermissionLabels
{
    /** @var list<string> */
    public const LOCALES = ['ar', 'en'];

    public static function group(string $permission): string
    {
        return Str::before($permission, '.');
    }

    /** @return array{ar: string, en: string} */
    public static function name(string $permission): array
    {
        return self::translate('permissions.names.'.$permission, $permission);
    }

    /** @return array{ar: string, en: string} */
    public static function groupName(string $group): array
    {
        return self::translate('permissions.groups.'.$group, $group);
    }

    /** @return array{ar: string, en: string} */
    public static function pageGroupName(string $group): array
    {
        return self::translate('permissions.page_groups.'.$group, $group);
    }

    /** @return array{ar: string, en: string} */
    private static function translate(string $key, string $fallback): array
    {
        $labels = [];

        foreach (self::LOCALES as $locale) {
            $label = trans($key, [], $locale);
            $labels[$locale] = is_string($label) && $label !== $key ? $label : $fallback;
        }

        /** @var array{ar: string, en: string} $labels */
        return $labels;
    }
}
